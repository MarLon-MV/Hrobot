<?php
/**
 * Site Backup Sync Database Handler Class
 *
 * Handles database push/pull operations for sync, including
 * chunked export/import, temporary tables, and atomic swaps.
 *
 * @since 8.7.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Sync_DB
 */
class ASENHA_Site_Backup_Sync_DB {

	/**
	 * Temporary table prefix
	 *
	 * @var string
	 */
	const TEMP_PREFIX = '_sync_';

	/**
	 * Minimum table row count required to show incremental row progress.
	 *
	 * @var int
	 */
	const TABLE_INCREMENTAL_ROWS_THRESHOLD = 1000;

	/**
	 * Option/transient prefix used to persist chunked finalize state between
	 * HTTP requests. Each active finalize has its own transient keyed by
	 * a finalize-id (a short random identifier) so multiple syncs never
	 * collide, and rollback can reliably locate and purge leftover state.
	 *
	 * @var string
	 */
	const FINALIZE_STATE_TRANSIENT_PREFIX = 'asenha_sync_finalize_state_';

	/**
	 * Time-to-live for finalize-state transients.
	 *
	 * @var int
	 */
	const FINALIZE_STATE_TTL = HOUR_IN_SECONDS;

	/**
	 * Soft wall-clock budget (in seconds) for a single chunked-finalize
	 * execute window on the REST path. Chosen well under common web-server
	 * and edge timeouts (60-120s) and the frequently-seen shared-host PHP
	 * cap of 30s so each individual request returns cleanly.
	 *
	 * @var int
	 */
	const FINALIZE_WINDOW_BUDGET_SECONDS = 15;

	/**
	 * Maximum number of IDs in a prepared IN() clause when refreshing term counts.
	 * Matches ASENHA_Site_Backup_Sync_Scoped_Terms::IDS_CHUNK.
	 *
	 * @var int
	 */
	const TERM_COUNT_IDS_CHUNK = 500;

	/**
	 * Search/Replace engine instance
	 *
	 * @var ASENHA_Site_Backup_Search_Replace
	 */
	private $search_replace;

	/**
	 * Logger instance
	 *
	 * @var ASENHA_Site_Backup_Logger
	 */
	private $logger;

	/**
	 * Normalized ASE Custom Taxonomy Definitions scope to chain onto every
	 * apply_asenha_cpt_defs_scope() call during a single build_post_type_scope_sql()
	 * invocation. Populated at the top of that method and cleared again via its
	 * try/finally wrapper so the chaining does not leak across unrelated callers.
	 *
	 * @var array|null
	 */
	private $pending_asenha_ctax_defs_scope = null;

	/**
	 * Normalized ASE Custom Field Group Definitions scope to chain onto every
	 * apply_asenha_cpt_defs_scope() call during a single build_post_type_scope_sql()
	 * invocation. Populated at the top of that method and cleared again via its
	 * try/finally wrapper so the chaining does not leak across unrelated callers.
	 *
	 * @var array|null
	 */
	private $pending_asenha_cfgroup_defs_scope = null;

	/**
	 * Normalized provider-owned guided Posts scope chained onto post-table
	 * predicates during one build_post_type_scope_sql() invocation.
	 *
	 * @var array|null
	 */
	private $pending_provider_scope = null;

	/**
	 * Cached remote site info for the current sync run. Used to feed
	 * `determine_safe_db_batch_size()` so the chosen chunk size respects the
	 * remote's `post_max_size`. Set by the orchestrator before each phase
	 * and cleared at terminal cleanup.
	 *
	 * @var array
	 */
	private $remote_site_info = array();

	/**
	 * Whether taxonomy tables are intentionally scoped, including an empty
	 * resolved set. This distinguishes "no term resolver was requested" from
	 * "the selected Posts scope currently has no terms".
	 *
	 * @var bool
	 */
	private $scoped_terms_active = false;

	/**
	 * Guided Posts destination policy. `replace` deletes every destination
	 * row in the selected post-type scope. `keep` deletes a content post
	 * only when the source snapshot has that same ID.
	 *
	 * @var string
	 */
	private $posts_destination_mode = 'replace';

	/**
	 * User ID on the destination that should own synced content posts.
	 * Zero means the source author ID is left unchanged.
	 *
	 * @var int
	 */
	private $posts_destination_author_id = 0;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->search_replace = new ASENHA_Site_Backup_Search_Replace();
		$this->logger         = new ASENHA_Site_Backup_Logger();
	}

	/**
	 * Inject the remote site info captured at connect time so chunk sizing
	 * can take the remote's `post_max_size` into account.
	 *
	 * @param array $site_info Remote site info payload.
	 * @return void
	 */
	public function set_remote_site_info( $site_info ) {
		$this->remote_site_info = is_array( $site_info ) ? $site_info : array();
	}

	/**
	 * Mark taxonomy tables as part of an explicit scoped sync.
	 *
	 * @param bool $active Whether empty term scopes should remain empty.
	 * @return void
	 */
	public function set_scoped_terms_active( $active ) {
		$this->scoped_terms_active = (bool) $active;
	}

	/**
	 * Whether taxonomy tables are currently explicitly scoped.
	 *
	 * @return bool
	 */
	public function is_scoped_terms_active() {
		return $this->scoped_terms_active;
	}

	/**
	 * Set how guided Posts sync treats destination posts that are not on the source.
	 *
	 * @param string $mode `keep` leaves destination-only posts in place. Any other value mirrors the source.
	 * @return void
	 */
	public function set_posts_destination_mode( $mode ) {
		$mode = sanitize_key( (string) $mode );
		$this->posts_destination_mode = ( 'keep' === $mode ) ? 'keep' : 'replace';
	}

	/**
	 * Destination policy for the current guided Posts sync.
	 *
	 * @return string `keep` or `replace`.
	 */
	public function get_posts_destination_mode() {
		return $this->posts_destination_mode;
	}

	/**
	 * Set the destination user that should own synced content posts.
	 *
	 * @param int $author_id Destination user ID. Zero leaves source author IDs unchanged.
	 * @return void
	 */
	public function set_posts_destination_author_id( $author_id ) {
		$this->posts_destination_author_id = absint( $author_id );
	}

	/**
	 * Destination user ID assigned to synced content posts.
	 *
	 * @return int
	 */
	public function get_posts_destination_author_id() {
		return absint( $this->posts_destination_author_id );
	}

	/**
	 * Rewrite post_author on source content rows before they are inserted.
	 *
	 * Revisions, attachments, and definition rows keep the source author ID.
	 * A positive author ID that no longer exists on this site fails the step.
	 *
	 * @param string $posts_temp_name     Source posts temp table.
	 * @param array  $selected_post_types Selected slugs, including revisions and definitions.
	 * @param array  $provider_scope      Provider scope.
	 * @return true|WP_Error
	 */
	private function assign_posts_destination_author_on_temp_table( $posts_temp_name, array $selected_post_types, array $provider_scope ) {
		global $wpdb;

		$author_id = $this->get_posts_destination_author_id();
		if ( $author_id <= 0 ) {
			return true;
		}

		if ( ! get_userdata( $author_id ) ) {
			return new WP_Error( 'posts_destination_author_missing', __( 'The selected destination author no longer exists.', 'admin-site-enhancements' ) );
		}

		$content_types = $this->get_keep_destination_content_post_types( $selected_post_types, $provider_scope );
		if ( empty( $content_types ) ) {
			return true;
		}

		$posts_temp_name = sanitize_text_field( (string) $posts_temp_name );
		if ( '' === $posts_temp_name ) {
			return new WP_Error( 'posts_destination_author_missing_temp', __( 'Could not assign the destination author because the posts table is missing.', 'admin-site-enhancements' ) );
		}

		$safe_temp    = '`' . str_replace( '`', '``', $posts_temp_name ) . '`';
		$placeholders = implode( ', ', array_fill( 0, count( $content_types ), '%s' ) );
		$sql          = "UPDATE {$safe_temp} SET post_author = %d WHERE post_type IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$args         = array_merge( array( $author_id ), $content_types );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( false === $updated ) {
			return new WP_Error( 'posts_destination_author_update_failed', __( 'Could not assign the destination author to the synced posts.', 'admin-site-enhancements' ) );
		}

		return true;
	}

	/**
	 * Accessor for cached remote site info.
	 *
	 * @return array
	 */
	public function get_remote_site_info() {
		return $this->remote_site_info;
	}

	/**
	 * Get the CREATE TABLE schema for a given table
	 *
	 * @param string $table_name Full table name.
	 * @return string|WP_Error CREATE TABLE SQL or error.
	 */
	public function get_table_schema( $table_name ) {
		global $wpdb;

		$safe_table = '`' . str_replace( '`', '``', $table_name ) . '`';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$result = $wpdb->get_row( "SHOW CREATE TABLE {$safe_table}", ARRAY_N );

		if ( ! $result || ! isset( $result[1] ) ) {
			return new WP_Error(
				'schema_not_found',
				sprintf(
					/* translators: %s: table name */
					__( 'Could not get schema for table %s.', 'admin-site-enhancements' ),
					$table_name
				)
			);
		}

		return $result[1];
	}

	/**
	 * Probe a table's schema to decide whether keyset (seek) pagination
	 * is safe, or whether we must fall back to OFFSET pagination.
	 *
	 * Keyset pagination (`WHERE pk > :last_pk ORDER BY pk LIMIT N`) is
	 * O(log N) per chunk via the PK index, so chunk throughput stays
	 * flat as we walk a large table. OFFSET pagination is O(offset) per
	 * chunk, so per-chunk latency grows linearly with how far into the
	 * table we are - the cause of the progressive sync slowdown on
	 * tables with hundreds of thousands of rows.
	 *
	 * Returns `mode=keyset` only when the table has a single-column
	 * integer PRIMARY KEY (covers virtually every WP core table and
	 * typical plugin tables). Anything else (no PK, composite PK, or
	 * non-integer PK) returns `mode=offset` so the legacy path runs
	 * unchanged.
	 *
	 * @param string $table_name Full table name (already validated).
	 * @return array {
	 *     @type string $mode      Either 'keyset' or 'offset'.
	 *     @type string $pk_column Single-column integer PK name when keyset, else ''.
	 * }
	 */
	public function probe_chunking_strategy( $table_name ) {
		global $wpdb;

		// Reject anything that isn't a plain identifier, defence in
		// depth: callers already sanitise, but this method may be
		// called against discovered table names too.
		if ( '' === $table_name || preg_match( '/[^a-zA-Z0-9_]/', $table_name ) ) {
			return array( 'mode' => 'offset', 'pk_column' => '' );
		}

		// LIMIT 2 is a cheap "is it composite?" probe - if the PK is
		// composite the join returns more than one row and we bail to
		// the offset fallback.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT k.COLUMN_NAME, c.DATA_TYPE
				 FROM information_schema.KEY_COLUMN_USAGE k
				 JOIN information_schema.COLUMNS c
				   ON c.TABLE_SCHEMA = k.TABLE_SCHEMA
				  AND c.TABLE_NAME   = k.TABLE_NAME
				  AND c.COLUMN_NAME  = k.COLUMN_NAME
				 WHERE k.TABLE_SCHEMA = %s
				   AND k.TABLE_NAME   = %s
				   AND k.CONSTRAINT_NAME = 'PRIMARY'
				 ORDER BY k.ORDINAL_POSITION
				 LIMIT 2",
				DB_NAME,
				$table_name
			),
			ARRAY_A
		);

		// No PK at all, or a composite PK -> not safe for keyset.
		if ( empty( $rows ) || count( $rows ) > 1 ) {
			return array( 'mode' => 'offset', 'pk_column' => '' );
		}

		$pk_row    = $rows[0];
		$pk_column = isset( $pk_row['COLUMN_NAME'] ) ? (string) $pk_row['COLUMN_NAME'] : '';
		$data_type = isset( $pk_row['DATA_TYPE'] ) ? strtolower( (string) $pk_row['DATA_TYPE'] ) : '';

		// Restrict the keyset path to integer PKs so the WHERE pk > %d
		// comparison stays index-friendly and never has type-juggling
		// surprises. VARCHAR/CHAR/UUID PKs fall back to OFFSET.
		$integer_types = array( 'tinyint', 'smallint', 'mediumint', 'int', 'bigint' );
		if ( '' === $pk_column || ! in_array( $data_type, $integer_types, true ) ) {
			return array( 'mode' => 'offset', 'pk_column' => '' );
		}

		return array( 'mode' => 'keyset', 'pk_column' => $pk_column );
	}

	/**
	 * Remap table name from source prefix to destination prefix
	 *
	 * @param string $table_name    Original table name.
	 * @param string $source_prefix Source database prefix.
	 * @param string $dest_prefix   Destination database prefix.
	 * @return string Remapped table name.
	 */
	public function remap_table_prefix( $table_name, $source_prefix, $dest_prefix ) {
		if ( $source_prefix === $dest_prefix ) {
			return $table_name;
		}

		if ( ! empty( $source_prefix ) && 0 === strpos( $table_name, $source_prefix ) ) {
			return $dest_prefix . substr( $table_name, strlen( $source_prefix ) );
		}

		return $table_name;
	}

	/**
	 * Determine if row progress should be shown incrementally for a table.
	 *
	 * @param int $table_rows_total Total rows in table.
	 * @return bool
	 */
	private function should_show_incremental_table_row_progress( $table_rows_total ) {
		return ( absint( $table_rows_total ) > self::TABLE_INCREMENTAL_ROWS_THRESHOLD );
	}

	/**
	 * Build localized table sync progress message for push or pull.
	 *
	 * @param string $direction      Sync direction: push|pull.
	 * @param int    $table_index    Current table index.
	 * @param int    $total_tables   Total tables.
	 * @param string $table_name     Short table name.
	 * @param int    $rows_processed Processed rows in current table.
	 * @param int    $rows_total     Total rows in current table.
	 * @return string
	 */
	private function build_table_progress_message( $direction, $table_index, $total_tables, $table_name, $rows_processed, $rows_total ) {
		$table_index    = absint( $table_index );
		$total_tables   = absint( $total_tables );
		$rows_processed = absint( $rows_processed );
		$rows_total     = max( absint( $rows_total ), $rows_processed );
		$table_name     = sanitize_text_field( $table_name );
		$is_push        = ( 'push' === sanitize_key( $direction ) );

		if ( $this->should_show_incremental_table_row_progress( $rows_total ) ) {
			if ( $is_push ) {
				/* translators: %1$d: current table index, %2$d: total tables, %3$s: table name, %4$s: processed rows, %5$s: total rows */
				$template = __( 'Pushing table %1$d of %2$d: %3$s (%4$s / %5$s rows)', 'admin-site-enhancements' );
			} else {
				/* translators: %1$d: current table index, %2$d: total tables, %3$s: table name, %4$s: processed rows, %5$s: total rows */
				$template = __( 'Pulling table %1$d of %2$d: %3$s (%4$s / %5$s rows)', 'admin-site-enhancements' );
			}

			return sprintf(
				$template,
				$table_index,
				$total_tables,
				$table_name,
				number_format_i18n( $rows_processed ),
				number_format_i18n( $rows_total )
			);
		}

		if ( $is_push ) {
			/* translators: %1$d: current table index, %2$d: total tables, %3$s: table name, %4$s: total rows */
			$template = __( 'Pushing table %1$d of %2$d: %3$s (%4$s rows)', 'admin-site-enhancements' );
		} else {
			/* translators: %1$d: current table index, %2$d: total tables, %3$s: table name, %4$s: total rows */
			$template = __( 'Pulling table %1$d of %2$d: %3$s (%4$s rows)', 'admin-site-enhancements' );
		}

		return sprintf(
			$template,
			$table_index,
			$total_tables,
			$table_name,
			number_format_i18n( $rows_total )
		);
	}

	/**
	 * Compute the database component's progress percentage.
	 *
	 * When the preparing phase has populated a total-row count on the
	 * cursor we express progress as cumulative rows done / total rows
	 * (bytes-unified with the other phases). Otherwise we fall back to
	 * the legacy table-index formula so sessions resumed from cursors
	 * created before the weights subtree still render sensibly.
	 *
	 * @param int  $db_total_rows      Total rows across selected tables (from cursor weights). 0 to force fallback.
	 * @param int  $total_rows_done    Cumulative rows imported across all completed chunks (aka total_pushed / total_imported).
	 * @param int  $table_index        Current table index (1-based).
	 * @param int  $total_tables       Total table count being synced.
	 * @param bool $advance_past_table When true, treat the current table as complete (used by the zero-row fast path).
	 * @return int|float Percentage in [0,100], rounded to 2 decimals when weights-based.
	 */
	private function calculate_db_progress_pct( $db_total_rows, $total_rows_done, $table_index, $total_tables, $advance_past_table = false ) {
		if ( $db_total_rows > 0 ) {
			// total_rows_done already reflects every row imported up to and
			// including the latest chunk, so we do NOT add a partial term
			// here (that would double-count). See plan note "Double-count
			// guard". The $advance_past_table flag is for the zero-row fast
			// path: those tables contribute 0 rows and genuinely shouldn't
			// move the weighted bar, so we ignore the flag when weights
			// are active.
			$pct = ( (float) $total_rows_done / (float) $db_total_rows ) * 100;
			if ( $pct < 0 ) {
				$pct = 0;
			} elseif ( $pct > 100 ) {
				$pct = 100;
			}
			return round( $pct, 2 );
		}

		if ( $total_tables <= 0 ) {
			return 0;
		}

		// Legacy fallback. Zero-row fast path and table-boundary emissions
		// want "table_index / total_tables" (current table is complete);
		// mid-table emissions want "(table_index - 1) / total_tables".
		$numerator = $advance_past_table ? $table_index : max( 0, $table_index - 1 );
		return round( $numerator / $total_tables * 100 );
	}

	/**
	 * Get list of all tables with metadata (row counts, sizes)
	 *
	 * @return array Array of table info arrays.
	 */
	public function get_tables_with_info() {
		global $wpdb;

		$tables = array();

		$db_name_escaped = str_replace( '`', '``', DB_NAME );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results(
			"SHOW FULL TABLES FROM `{$db_name_escaped}`", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_N
		);

		if ( empty( $results ) ) {
			return $tables;
		}

		foreach ( $results as $row ) {
			$table_name = $row[0];
			$table_type = isset( $row[1] ) ? $row[1] : 'BASE TABLE';

			// Skip sync temp tables.
			if ( 0 === strpos( $table_name, $wpdb->prefix . self::TEMP_PREFIX ) ) {
				continue;
			}

			$row_count = 0;
			$data_size = 0;

			if ( 'BASE TABLE' === $table_type ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$count_result = $wpdb->get_var(
					$wpdb->prepare( 'SELECT COUNT(*) FROM `%1s`', $table_name ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder
				);
				$row_count = absint( $count_result );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$status = $wpdb->get_row(
					$wpdb->prepare(
						"SHOW TABLE STATUS FROM `{$db_name_escaped}` LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$table_name
					)
				);
				if ( $status ) {
					$data_size = isset( $status->Data_length ) ? (int) $status->Data_length : 0;
				}
			}

			$is_wp_table = ( 0 === strpos( $table_name, $wpdb->prefix ) );

			$tables[] = array(
				'name'       => $table_name,
				'short_name' => $is_wp_table ? substr( $table_name, strlen( $wpdb->prefix ) ) : $table_name,
				'type'       => $table_type,
				'row_count'  => $row_count,
				'data_size'  => $data_size,
				'is_wp'      => $is_wp_table,
			);
		}

		return $tables;
	}

	/**
	 * Export a chunk of rows from a table as SQL INSERT statements
	 *
	 * Used by the remote site during Pull operations: the initiator
	 * requests chunks from the source and inserts them locally.
	 *
	 * @param string $table_name    Full table name.
	 * @param int    $offset        Row offset.
	 * @param int    $batch_size    Number of rows per chunk.
	 * @param array  $replace_pairs Find/replace pairs to apply.
	 * @param string $post_types_filter_mode Post type filter mode: all|selected|except.
	 * @param array  $selected_post_types Selected post type slugs.
	 * @param int[]  $scoped_attachment_ids Optional attachment IDs to restrict the attachment branch to (used by "Only files used by selected posts" media sync mode).
	 * @param array  $asenha_cpt_defs_scope Optional ASE CPT definitions scope (mode + selected_slugs).
	 * @param int[]  $scoped_term_taxonomy_ids Optional term_taxonomy IDs to restrict the term_taxonomy table to.
	 * @param int[]  $scoped_term_ids       Optional term IDs to restrict the terms and termmeta tables to.
	 * @param array  $asenha_ctax_defs_scope Optional ASE Custom Taxonomy definitions scope (mode + selected_slugs).
	 * @param array  $asenha_cfgroup_defs_scope Optional ASE Custom Field Group definitions scope (mode + selected_slugs).
	 * @param string $pk_column     Optional. Single-column integer PK name. When non-empty,
	 *                              the chunk uses keyset pagination (`WHERE pk > :last_pk
	 *                              ORDER BY pk LIMIT N`) instead of `LIMIT N OFFSET M`.
	 *                              This keeps chunk throughput flat as the table is walked.
	 * @param int|null $last_pk     Optional. Last PK value successfully exported in the
	 *                              previous chunk; the next chunk fetches rows with
	 *                              `pk > $last_pk`. Use null on the first chunk.
	 * @param int|null $cached_total_rows Optional. Total row count for the (filtered) table,
	 *                              computed once on the first chunk and reused across all
	 *                              subsequent chunks of the same table. Avoids re-running
	 *                              `SELECT COUNT(*)` on every chunk.
	 * @return array|WP_Error Result with statements, has_more, next_offset, next_last_pk.
	 */
	public function export_table_chunk( $table_name, $offset, $batch_size, $replace_pairs = array(), $post_types_filter_mode = 'all', $selected_post_types = array(), $scoped_attachment_ids = array(), $asenha_cpt_defs_scope = array(), $scoped_term_taxonomy_ids = array(), $scoped_term_ids = array(), $asenha_ctax_defs_scope = array(), $asenha_cfgroup_defs_scope = array(), $pk_column = '', $last_pk = null, $cached_total_rows = null, $provider_scope = array() ) {
		global $wpdb;

		$table_name = sanitize_text_field( $table_name );

		// Reject table names containing characters that could be used for injection.
		if ( preg_match( '/[^a-zA-Z0-9_]/', $table_name ) ) {
			return new WP_Error( 'invalid_table_name', __( 'Invalid table name characters.', 'admin-site-enhancements' ) );
		}

		// Enforce reasonable batch size limits.
		$batch_size = max( 1, min( 5000, $batch_size ) );

		// Validate table exists.
		$db_name_escaped = str_replace( '`', '``', DB_NAME );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
				DB_NAME,
				$table_name
			)
		);

		if ( ! $exists ) {
			return new WP_Error( 'table_not_found', sprintf(
				/* translators: %s: table name */
				__( 'Table %s not found.', 'admin-site-enhancements' ),
				$table_name
			) );
		}

		$safe_table = '`' . str_replace( '`', '``', $table_name ) . '`';
		$filter_parts = $this->get_post_type_filter_sql_parts( $table_name, $post_types_filter_mode, $selected_post_types, $scoped_attachment_ids, $asenha_cpt_defs_scope, $scoped_term_taxonomy_ids, $scoped_term_ids, $asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope, $provider_scope );
		$where_sql    = $filter_parts['where_sql'];
		$where_args   = $filter_parts['where_args'];

		// Validate the supplied PK column name against an identifier
		// pattern. Anything fishy disables keyset and falls back to OFFSET
		// so we never inject an unsanitised column reference into SQL.
		//
		// Note: we explicitly do NOT use sanitize_key() here. sanitize_key()
		// lowercases its input, which breaks the PHP array lookup below
		// (`$rows[...][$pk_column]`): MySQL column comparisons are case-
		// insensitive but PHP array keys are case-sensitive, so a table
		// whose PK is defined in mixed/upper case (e.g. `ID`) would return
		// rows keyed `ID` while our $pk_column would be `id`, the lookup
		// would miss, and next_last_pk would never advance.
		$pk_column  = is_string( $pk_column ) ? trim( $pk_column ) : '';
		$use_keyset = ( '' !== $pk_column ) && (bool) preg_match( '/^[A-Za-z0-9_]+$/', $pk_column );
		$safe_pk    = $use_keyset ? '`' . str_replace( '`', '``', $pk_column ) . '`' : '';

		// First-chunk detection: in OFFSET mode it's `offset === 0`; in
		// keyset mode it's `last_pk === null`. Only on the first chunk do
		// we ship the CREATE TABLE statement so the target can build the
		// temp table.
		$is_first_chunk = $use_keyset ? ( null === $last_pk ) : ( 0 === $offset );

		$create_sql = '';
		if ( $is_first_chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$create_result = $wpdb->get_row( "SHOW CREATE TABLE {$safe_table}", ARRAY_N );
			if ( $create_result && isset( $create_result[1] ) ) {
				$create_sql = $create_result[1];
			}
		}

		if ( $use_keyset ) {
			// Keyset (seek) pagination: O(log N) per chunk via the PK
			// index, so per-chunk latency stays flat as we walk the table.
			$cursor_sql  = '';
			$cursor_args = array();
			if ( null !== $last_pk ) {
				$cursor_sql  = ( '' === $where_sql ? ' WHERE ' : ' AND ' ) . "{$safe_pk} > %d";
				$cursor_args = array( (int) $last_pk );
			}
			$select_sql  = "SELECT * FROM {$safe_table}{$where_sql}{$cursor_sql} ORDER BY {$safe_pk} ASC LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$select_args = array_merge( $where_args, $cursor_args, array( $batch_size ) );
		} else {
			// Legacy OFFSET pagination: only used when the table has no
			// usable single-column integer PK.
			$select_sql  = "SELECT * FROM {$safe_table}{$where_sql} LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$select_args = array_merge( $where_args, array( $batch_size, $offset ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare( $select_sql, $select_args ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		if ( null === $rows ) {
			return new WP_Error( 'query_failed', __( 'Database query failed.', 'admin-site-enhancements' ) );
		}

		// Stay well under common post_max_size (typically 8MB-64MB), and
		// well under typical reverse-proxy body caps on shared/managed hosts
		// (Cloudflare 100MB free, but many host stacks reject > 4MB requests
		// without warning). 2MB leaves comfortable headroom for the JSON
		// envelope, encoded values, and HTTP headers, and is filterable for
		// hosts that need to tune it.
		$max_payload_bytes = (int) apply_filters( 'asenha_sync_export_chunk_max_payload_bytes', 2 * 1024 * 1024 );
		$statements        = array();
		$payload_size      = 0;
		$rows_used         = 0;

		if ( ! empty( $create_sql ) ) {
			$stmt = array(
				'type' => 'create',
				'sql'  => $create_sql,
			);
			$statements[]  = $stmt;
			$payload_size += strlen( $create_sql ) + 32;
		}

		if ( ! empty( $rows ) ) {
			$columns     = array_keys( $rows[0] );
			$column_list = implode( ', ', array_map( function( $col ) {
				return '`' . str_replace( '`', '``', $col ) . '`';
			}, $columns ) );

			foreach ( $rows as $row ) {
				$values = array();
				foreach ( $row as $col_name => $value ) {
					if ( null === $value ) {
						$values[] = 'NULL';
					} else {
						if ( ! empty( $replace_pairs ) ) {
							foreach ( $replace_pairs as $pair ) {
								if ( isset( $pair['search'] ) && isset( $pair['replace'] ) ) {
									$value = $this->search_replace->replace_value( $value, $pair['search'], $pair['replace'] );
								}
							}
						}
						$values[] = "'" . $wpdb->_real_escape( $value ) . "'";
					}
				}

				$sql = "INSERT INTO {{TABLE}} ({$column_list}) VALUES (" . implode( ', ', $values ) . ')';
				$stmt_size = strlen( $sql ) + 32;

				// Stop adding rows if the payload would exceed the size cap.
				if ( $payload_size + $stmt_size > $max_payload_bytes && ! empty( $statements ) ) {
					break;
				}

				$statements[] = array(
					'type' => 'insert',
					'sql'  => $sql,
				);
				$payload_size += $stmt_size;
				$rows_used++;
			}
		}

		// Use actual rows consumed (may be fewer than fetched if payload cap hit).
		$next_offset = $offset + $rows_used;

		// Advance the keyset cursor to the PK of the LAST row we actually
		// used (not just fetched). If the payload cap truncated the batch,
		// the unsaved tail rows must be re-fetched on the next chunk, so
		// we resume from the last consumed PK.
		$next_last_pk = $last_pk;
		if ( $use_keyset && $rows_used > 0 ) {
			$last_used_row = $rows[ $rows_used - 1 ];
			if ( array_key_exists( $pk_column, $last_used_row ) ) {
				$next_last_pk = (int) $last_used_row[ $pk_column ];
			} else {
				// Defensive fallback: PHP array keys are case-sensitive
				// but MySQL column names are not. If the row's actual key
				// case differs from $pk_column (e.g. driver normalisation
				// or schema-definition case drift), scan the row once and
				// match case-insensitively before giving up - otherwise
				// next_last_pk would stay put and the chunk loop would
				// spin on the same batch forever.
				foreach ( $last_used_row as $col_name => $col_value ) {
					if ( 0 === strcasecmp( (string) $col_name, $pk_column ) ) {
						$next_last_pk = (int) $col_value;
						break;
					}
				}
			}
		}

		// One-shot row count: caller passes $cached_total_rows on every
		// chunk after the first to avoid the per-chunk full-PK-scan that
		// SELECT COUNT(*) costs on InnoDB. We only fall back to the live
		// count on the first chunk (or when the caller supplies null).
		if ( null !== $cached_total_rows ) {
			$total_rows = (int) $cached_total_rows;
		} else {
			$count_sql  = "SELECT COUNT(*) FROM {$safe_table}{$where_sql}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! empty( $where_args ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$total_rows = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $where_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$total_rows = (int) $wpdb->get_var( $count_sql );
			}
		}

		// has_more rules differ between paths:
		// - keyset: more iff we filled the batch OR the payload cap
		//   truncated this chunk (unsaved rows remain in the range).
		// - offset: legacy comparison against the total count.
		if ( $use_keyset ) {
			$rows_fetched_count = count( $rows );
			$has_more           = ( $rows_fetched_count >= $batch_size ) || ( $rows_used < $rows_fetched_count );
		} else {
			$has_more = ( $next_offset < (int) $total_rows );
		}

		return array(
			'statements'    => $statements,
			'has_more'      => $has_more,
			'next_offset'   => $next_offset,
			'next_last_pk'  => $next_last_pk,
			'pk_column'     => $use_keyset ? $pk_column : '',
			'rows_in_chunk' => $rows_used,
			'total_rows'    => (int) $total_rows,
		);
	}

	/**
	 * Import a chunk of SQL statements into temporary tables
	 *
	 * Used by the remote site during Push operations: the initiator
	 * sends SQL statements that get executed into temp tables here.
	 *
	 * When `$short_name` is provided (prefix-stripped source table name, e.g.
	 * `posts`, `postmeta`), the temp table is always created on the TARGET's
	 * `$wpdb->prefix` so the downstream finalize pipeline
	 * (get_existing_temp_tables / get_scoped_post_type_temp_tables /
	 * run_finalize_swap) can identify and swap it correctly regardless of the
	 * source site's prefix. Without this, a source-vs-target prefix mismatch
	 * (e.g. source `wp_`, target `iwp888c_`) makes temp tables fall back to a
	 * non-prefixed name encoded with the source's prefix, which breaks the
	 * scoped finalize branch and ends up renaming data into tables WordPress
	 * never reads from.
	 *
	 * @param string $table_name    Original table name as sent by the source (may carry source prefix).
	 * @param array  $statements    Array of statement arrays (type + sql).
	 * @param bool   $create_table  Whether this is the first chunk (create temp table).
	 * @param string $table_schema  CREATE TABLE SQL (if create_table is true).
	 * @param string $short_name    Optional. Prefix-stripped table name (e.g. "posts"). Recommended.
	 * @return array|WP_Error Result with rows_imported count.
	 */
	public function import_chunk_to_temp( $table_name, $statements, $create_table = false, $table_schema = '', $short_name = '' ) {
		global $wpdb;

		$short_name = sanitize_text_field( (string) $short_name );
		if ( '' === $short_name ) {
			// Legacy fallback: strip the target prefix if present, otherwise
			// leave $table_name as-is. Keeps old same-prefix behaviour stable.
			$short_name = ( 0 === strpos( $table_name, $wpdb->prefix ) )
				? substr( $table_name, strlen( $wpdb->prefix ) )
				: $table_name;
		}

		// Always construct temp + target-original names on the TARGET's prefix,
		// not the source's.
		$target_original = $wpdb->prefix . $short_name;
		$temp_table      = $wpdb->prefix . self::TEMP_PREFIX . $short_name;
		$safe_temp       = '`' . str_replace( '`', '``', $temp_table ) . '`';
		$rows_imported   = 0;

		foreach ( $statements as $statement_index => $stmt ) {
			if ( ! is_array( $stmt ) || empty( $stmt['type'] ) || empty( $stmt['sql'] ) ) {
				continue;
			}

			$sql = $stmt['sql'];

			if ( 'create' === $stmt['type'] ) {
				// Adapt CREATE TABLE to the target-prefixed temp table name.
				// The source's CREATE TABLE references its own full table name
				// (e.g. `wp_posts`); also handle the target-prefixed form in
				// case an adapter ever rewrites it first.
				$safe_source         = '`' . str_replace( '`', '``', $table_name ) . '`';
				$safe_target_original = '`' . str_replace( '`', '``', $target_original ) . '`';
				$create_sql = str_replace(
					'CREATE TABLE ' . $safe_source,
					'CREATE TABLE IF NOT EXISTS ' . $safe_temp,
					$sql
				);
				$create_sql = str_replace(
					'CREATE TABLE ' . $table_name,
					'CREATE TABLE IF NOT EXISTS ' . $safe_temp,
					$create_sql
				);
				$create_sql = str_replace(
					'CREATE TABLE ' . $safe_target_original,
					'CREATE TABLE IF NOT EXISTS ' . $safe_temp,
					$create_sql
				);
				$create_sql = str_replace(
					'CREATE TABLE ' . $target_original,
					'CREATE TABLE IF NOT EXISTS ' . $safe_temp,
					$create_sql
				);

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$result = $wpdb->query( $create_sql );
				if ( false === $result ) {
					$this->logger->log( 'sync', 'error', 'Temporary sync table creation failed', array(
						'mysql_error'     => sanitize_text_field( (string) $wpdb->last_error ),
						'table'           => sanitize_text_field( $temp_table ),
						'statement_index' => (int) $statement_index,
					) );
					return new WP_Error(
						'sync_temp_table_create_failed',
						__( 'Failed creating a temporary sync table.', 'admin-site-enhancements' ),
						array(
							'table'           => sanitize_text_field( $temp_table ),
							'statement_index' => (int) $statement_index,
						)
					);
				}
			} elseif ( 'insert' === $stmt['type'] ) {
				// Replace the {{TABLE}} placeholder with temp table name.
				$insert_sql = str_replace( '{{TABLE}}', $safe_temp, $sql );
				$insert_sql = $this->make_temp_insert_idempotent( $insert_sql );
				if ( is_wp_error( $insert_sql ) ) {
					$this->logger->log( 'sync', 'error', 'Temporary sync INSERT could not be made idempotent', array(
						'table'           => sanitize_text_field( $temp_table ),
						'statement_index' => (int) $statement_index,
					) );
					return $insert_sql;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$result = $wpdb->query( $insert_sql );
				if ( false === $result ) {
					$this->logger->log( 'sync', 'error', 'Temporary sync row import failed', array(
						'mysql_error'     => sanitize_text_field( (string) $wpdb->last_error ),
						'table'           => sanitize_text_field( $temp_table ),
						'statement_index' => (int) $statement_index,
					) );
					return new WP_Error(
						'sync_temp_row_import_failed',
						__( 'Failed importing rows into a temporary sync table.', 'admin-site-enhancements' ),
						array(
							'table'           => sanitize_text_field( $temp_table ),
							'statement_index' => (int) $statement_index,
						)
					);
				}
				$rows_imported += (int) $result;
			}
		}

		return array(
			'rows_imported' => $rows_imported,
		);
	}

	/**
	 * Make a generated temporary-table INSERT safe for at-least-once delivery.
	 *
	 * A worker can replay a chunk after the target committed it but before the
	 * source persisted the next cursor. MySQL uses a no-op duplicate-key update
	 * so only duplicate keys are absorbed. The WordPress SQLite driver
	 * translates this MySQL form to SQLite's ON CONFLICT syntax, which keeps
	 * other constraint and SQL failures visible instead of ignoring them.
	 *
	 * @param string $insert_sql INSERT statement targeting a temp table.
	 * @return string|WP_Error Idempotent INSERT or a structured error.
	 */
	private function make_temp_insert_idempotent( $insert_sql ) {
		$insert_sql = trim( (string) $insert_sql );
		if ( '' === $insert_sql ) {
			return new WP_Error( 'invalid_sync_temp_insert', __( 'The temporary sync INSERT statement is empty.', 'admin-site-enhancements' ) );
		}

		if ( ! preg_match( '/^\s*INSERT\s+INTO\s+.+?\(\s*((?:`[^`]+`)|(?:[A-Za-z0-9_]+))\s*(?:,|\))/is', $insert_sql, $matches ) ) {
			return new WP_Error( 'invalid_sync_temp_insert', __( 'The temporary sync INSERT statement has an unsupported format.', 'admin-site-enhancements' ) );
		}

		$has_semicolon = ';' === substr( $insert_sql, -1 );
		$insert_body   = $has_semicolon ? rtrim( substr( $insert_sql, 0, -1 ) ) : rtrim( $insert_sql );
		$column        = $matches[1];

		return $insert_body . ' ON DUPLICATE KEY UPDATE ' . $column . ' = ' . $column . ( $has_semicolon ? ';' : '' );
	}

	/**
	 * Finalize sync by doing atomic table swap
	 *
	 * Renames temp tables to their real names. Preserves specified options
	 * from the current database before the swap.
	 *
	 * @param array  $preserve_options      Option names to preserve.
	 * @param string $post_types_filter_mode Optional. Post type filter mode: all|selected|except.
	 * @param array  $selected_post_types    Optional. Selected post type slugs.
	 * @param int[]  $scoped_attachment_ids  Optional. Attachment IDs to restrict the attachment branch to.
	 * @param array  $asenha_cpt_defs_scope  Optional. ASE CPT definitions scope (mode + selected_slugs).
	 * @param int[]  $scoped_term_taxonomy_ids Optional. term_taxonomy IDs (ScopedTerms resolver output).
	 * @param int[]  $scoped_term_ids        Optional. term IDs (ScopedTerms resolver output).
	 * @param array  $asenha_ctax_defs_scope Optional. ASE Custom Taxonomy definitions scope (mode + selected_slugs).
	 * @return array|WP_Error Result with tables_swapped and finalize_stats.
	 */
	public function finalize_temp_tables( $preserve_options = array(), $post_types_filter_mode = 'all', $selected_post_types = array(), $scoped_attachment_ids = array(), $asenha_cpt_defs_scope = array(), $scoped_term_taxonomy_ids = array(), $scoped_term_ids = array(), $asenha_ctax_defs_scope = array(), $asenha_cfgroup_defs_scope = array(), $provider_scope = array() ) {
		global $wpdb;

		$temp_tables = $this->get_existing_temp_tables();
		if ( empty( $temp_tables ) ) {
			return new WP_Error( 'no_temp_tables', __( 'No temporary tables found to finalize.', 'admin-site-enhancements' ) );
		}

		$post_types_filter_mode = $this->normalize_post_types_filter_mode( $post_types_filter_mode );
		$selected_post_types    = $this->normalize_sync_post_type_slugs( $selected_post_types );

		// Read preserved options before swapping.
		$preserved_values = array();
		if ( ! empty( $preserve_options ) ) {
			$options_table = $wpdb->prefix . 'options';
			foreach ( $preserve_options as $option_name ) {
				$option_name = sanitize_text_field( $option_name );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$value = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT option_value FROM `%1s` WHERE option_name = %s", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder
						$options_table,
						$option_name
					)
				);
				if ( null !== $value ) {
					$preserved_values[ $option_name ] = $value;
				}
			}
		}

		// Capture Freemius license/activation options before the swap so
		// the destination site retains its own Pro license after finalization.
		$freemius_options = $this->get_freemius_options();

		$tables_swapped = 0;
		$handled_temp_tables = array();
		$scoped_finalize_stats = array();

		$scoped_tables = $this->get_scoped_post_type_temp_tables( $temp_tables );
		if ( 'selected' === $post_types_filter_mode && empty( $selected_post_types ) && ! empty( $scoped_tables['posts'] ) ) {
			return new WP_Error( 'invalid_post_type_scope', __( 'Selected post type scope requires at least one post type.', 'admin-site-enhancements' ) );
		}

		$scoped_term_taxonomy_ids = $this->normalize_positive_id_list( $scoped_term_taxonomy_ids );
		$scoped_term_ids          = $this->normalize_positive_id_list( $scoped_term_ids );

		$is_scoped_mode = $this->is_scoped_post_type_finalize_mode( $post_types_filter_mode, $selected_post_types );
		if ( $is_scoped_mode && $this->scoped_temp_tables_include_cfgroup_values( $scoped_tables ) ) {
			if ( ! $this->is_custom_content_types_module_enabled() ) {
				return $this->error_scoped_cfgroup_requires_custom_content_types_on_destination();
			}
		}
		if ( $is_scoped_mode ) {
			$has_scoped_dependents = ! empty( $scoped_tables['postmeta'] ) || ! empty( $scoped_tables['comments'] ) || ! empty( $scoped_tables['term_relationships'] );
			if ( $has_scoped_dependents && empty( $scoped_tables['posts'] ) ) {
				return new WP_Error( 'invalid_scoped_finalize_state', __( 'Scoped dependent-table sync requires the posts table to be included.', 'admin-site-enhancements' ) );
			}

			if ( ! empty( $scoped_tables['posts'] ) ) {
				$scoped_result = $this->apply_scoped_post_type_finalize(
					$scoped_tables['posts'],
					$scoped_tables['postmeta'],
					$scoped_tables['comments'],
					$scoped_tables['term_relationships'],
					$post_types_filter_mode,
					$selected_post_types,
					$scoped_attachment_ids,
					$asenha_cpt_defs_scope,
					$scoped_tables['terms'],
					$scoped_tables['termmeta'],
					$scoped_tables['term_taxonomy'],
					$scoped_term_taxonomy_ids,
					$scoped_term_ids,
					$asenha_ctax_defs_scope,
					$asenha_cfgroup_defs_scope,
					$scoped_tables['asenha_cfgroup_values'],
					$scoped_tables['asenha_cfgroup_values_for_terms'],
					$provider_scope
				);
				if ( is_wp_error( $scoped_result ) ) {
					return $scoped_result;
				}

				$handled_temp_tables = isset( $scoped_result['handled_temp_tables'] ) ? (array) $scoped_result['handled_temp_tables'] : array();
				$tables_swapped     += isset( $scoped_result['tables_finalized'] ) ? (int) $scoped_result['tables_finalized'] : 0;
				$scoped_finalize_stats = isset( $scoped_result['stats'] ) ? (array) $scoped_result['stats'] : array();
			}
		}

		foreach ( $temp_tables as $temp_info ) {
			$temp_name     = $temp_info['temp_name'];
			$original_name = $temp_info['original_name'];

			if ( in_array( $temp_name, $handled_temp_tables, true ) ) {
				continue;
			}

			$safe_temp     = '`' . str_replace( '`', '``', $temp_name ) . '`';
			$safe_original = '`' . str_replace( '`', '``', $original_name ) . '`';

			// Drop original if exists, then rename temp.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DROP TABLE IF EXISTS {$safe_original}" );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$result = $wpdb->query( "RENAME TABLE {$safe_temp} TO {$safe_original}" );

			if ( false !== $result ) {
				$tables_swapped++;
			}
		}

		// Restore preserved options.
		if ( ! empty( $preserved_values ) ) {
			$options_table      = $wpdb->prefix . 'options';
			$safe_options_table = '`' . str_replace( '`', '``', $options_table ) . '`';

			foreach ( $preserved_values as $option_name => $option_value ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$exists = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$safe_options_table} WHERE option_name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$option_name
					)
				);

				if ( $exists ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$options_table,
						array( 'option_value' => $option_value ),
						array( 'option_name' => $option_name ),
						array( '%s' ),
						array( '%s' )
					);
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->insert(
						$options_table,
						array(
							'option_name'  => $option_name,
							'option_value' => $option_value,
							'autoload'     => 'yes',
						),
						array( '%s', '%s', '%s' )
					);
				}
			}
		}

		// Restore Freemius license data so Pro features remain active.
		$this->restore_freemius_options( $freemius_options );

		// Flush caches.
		wp_cache_flush();

		$this->logger->log( 'sync', 'info', __( 'Database tables finalized', 'admin-site-enhancements' ), array(
			'tables_swapped'        => $tables_swapped,
			'options_preserved'     => array_keys( $preserved_values ),
			'freemius_preserved'    => count( $freemius_options ),
			'scoped_finalize_mode'  => $post_types_filter_mode,
			'scoped_finalize_stats' => $scoped_finalize_stats,
		) );

		return array(
			'tables_swapped' => $tables_swapped,
			'finalize_stats' => $scoped_finalize_stats,
		);
	}

	/**
	 * Build a chunked-finalize plan and persist it in a transient.
	 *
	 * This is the first call in the resumable finalize protocol. It does
	 * exactly the work that used to run synchronously at the top of
	 * {@see finalize_temp_tables()} — discover temp tables, validate the
	 * scoped state, capture the destination's preserved/freemius options,
	 * and precompute the scope-SQL pair used by every scoped stage — then
	 * persists an ordered queue of discrete steps that subsequent calls to
	 * {@see execute_finalize_step_window()} can resume from.
	 *
	 * Splitting the work across requests lets each step complete before any
	 * PHP / PHP-FPM / web-server / edge timeout can fire, which is the core
	 * fix for the InstaWP "finalize silently killed" failure mode.
	 *
	 * @since 8.7.0
	 *
	 * @param array  $args {
	 *     Plan inputs, matching {@see finalize_temp_tables()}'s parameter list.
	 *
	 *     @type array  $preserve_options          Option names to preserve.
	 *     @type string $post_types_filter_mode    all|selected|except.
	 *     @type array  $selected_post_types       Selected post type slugs.
	 *     @type int[]  $scoped_attachment_ids     Attachment IDs for attachment branch.
	 *     @type array  $asenha_cpt_defs_scope     ASE CPT defs scope.
	 *     @type int[]  $scoped_term_taxonomy_ids  term_taxonomy IDs.
	 *     @type int[]  $scoped_term_ids           term IDs.
	 *     @type array  $asenha_ctax_defs_scope    ASE Custom Taxonomy defs scope.
	 *     @type array  $asenha_cfgroup_defs_scope ASE Custom Field Group defs scope.
	 * }
	 * @return array|WP_Error { finalize_id: string, total_steps: int } or WP_Error.
	 */
	public function build_finalize_plan( $args ) {
		global $wpdb;

		$args = is_array( $args ) ? $args : array();

		$preserve_options          = isset( $args['preserve_options'] ) ? (array) $args['preserve_options'] : array();
		$post_types_filter_mode    = isset( $args['post_types_filter_mode'] ) ? $args['post_types_filter_mode'] : 'all';
		$selected_post_types       = isset( $args['selected_post_types'] ) ? (array) $args['selected_post_types'] : array();
		$scoped_attachment_ids     = isset( $args['scoped_attachment_ids'] ) ? (array) $args['scoped_attachment_ids'] : array();
		$asenha_cpt_defs_scope     = isset( $args['asenha_cpt_defs_scope'] ) ? (array) $args['asenha_cpt_defs_scope'] : array();
		$scoped_term_taxonomy_ids  = isset( $args['scoped_term_taxonomy_ids'] ) ? (array) $args['scoped_term_taxonomy_ids'] : array();
		$scoped_term_ids           = isset( $args['scoped_term_ids'] ) ? (array) $args['scoped_term_ids'] : array();
		$asenha_ctax_defs_scope    = isset( $args['asenha_ctax_defs_scope'] ) ? (array) $args['asenha_ctax_defs_scope'] : array();
		$asenha_cfgroup_defs_scope = isset( $args['asenha_cfgroup_defs_scope'] ) ? (array) $args['asenha_cfgroup_defs_scope'] : array();
		$provider_scope            = isset( $args['provider_scope'] ) ? (array) $args['provider_scope'] : array();

		$post_types_filter_mode   = $this->normalize_post_types_filter_mode( $post_types_filter_mode );
		$selected_post_types      = $this->normalize_sync_post_type_slugs( $selected_post_types );
		$scoped_term_taxonomy_ids = $this->normalize_positive_id_list( $scoped_term_taxonomy_ids );
		$scoped_term_ids          = $this->normalize_positive_id_list( $scoped_term_ids );

		$temp_tables = $this->get_existing_temp_tables();
		if ( empty( $temp_tables ) ) {
			return new WP_Error( 'no_temp_tables', __( 'No temporary tables found to finalize.', 'admin-site-enhancements' ) );
		}

		$scoped_tables = $this->get_scoped_post_type_temp_tables( $temp_tables );

		if ( 'selected' === $post_types_filter_mode && empty( $selected_post_types ) && ! empty( $scoped_tables['posts'] ) ) {
			return new WP_Error( 'invalid_post_type_scope', __( 'Selected post type scope requires at least one post type.', 'admin-site-enhancements' ) );
		}

		$is_scoped_mode = $this->is_scoped_post_type_finalize_mode( $post_types_filter_mode, $selected_post_types );
		if ( $is_scoped_mode ) {
			$has_scoped_dependents = ! empty( $scoped_tables['postmeta'] ) || ! empty( $scoped_tables['comments'] ) || ! empty( $scoped_tables['term_relationships'] );
			if ( $has_scoped_dependents && empty( $scoped_tables['posts'] ) ) {
				return new WP_Error( 'invalid_scoped_finalize_state', __( 'Scoped dependent-table sync requires the posts table to be included.', 'admin-site-enhancements' ) );
			}
		}
		if ( $is_scoped_mode && $this->scoped_temp_tables_include_cfgroup_values( $scoped_tables ) ) {
			if ( ! $this->is_custom_content_types_module_enabled() ) {
				return $this->error_scoped_cfgroup_requires_custom_content_types_on_destination();
			}
		}

		// Capture preserved option values (on the destination, before swap).
		$preserved_values = array();
		if ( ! empty( $preserve_options ) ) {
			$options_table = $wpdb->prefix . 'options';
			foreach ( $preserve_options as $option_name ) {
				$option_name = sanitize_text_field( $option_name );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$value = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT option_value FROM `%1s` WHERE option_name = %s", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder
						$options_table,
						$option_name
					)
				);
				if ( null !== $value ) {
					$preserved_values[ $option_name ] = $value;
				}
			}
		}

		// Capture destination's own Freemius options before the swap so Pro
		// license survives even though the source's wp_options will replace
		// the destination's during finalize.
		$freemius_options = $this->get_freemius_options();

		// Precompute scope SQL pair so each scoped step can reuse the same
		// condition without having to re-derive it (which would also require
		// re-passing all the definition-scope inputs in every step).
		$scope_sql             = '';
		$scope_args            = array();
		$scope_for_insert_sql  = '';
		$scope_for_insert_args = array();
		$posts_original_name   = '';
		$posts_temp_name       = '';
		$run_scoped_posts_path = ( $is_scoped_mode && ! empty( $scoped_tables['posts']['temp_name'] ) && ! empty( $scoped_tables['posts']['original_name'] ) );

		if ( $run_scoped_posts_path ) {
			$posts_temp_name     = sanitize_text_field( (string) $scoped_tables['posts']['temp_name'] );
			$posts_original_name = sanitize_text_field( (string) $scoped_tables['posts']['original_name'] );

			$scope = $this->build_post_type_scope_sql(
				$post_types_filter_mode,
				$selected_post_types,
				$posts_original_name,
				$scoped_attachment_ids,
				$asenha_cpt_defs_scope,
				$asenha_ctax_defs_scope,
				$asenha_cfgroup_defs_scope,
				$provider_scope
			);
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			if ( empty( $scope['condition_sql'] ) ) {
				return new WP_Error( 'invalid_scoped_condition', __( 'Scoped post type condition could not be built.', 'admin-site-enhancements' ) );
			}
			$scope_sql  = (string) $scope['condition_sql'];
			$scope_args = isset( $scope['args'] ) ? (array) $scope['args'] : array();

			// Relaxed scope (omits asenha_cpt defs restriction) used by
			// dependent-table INSERT joins — see the detailed rationale in
			// apply_scoped_post_type_finalize().
			$scope_for_insert = $this->build_post_type_scope_sql(
				$post_types_filter_mode,
				$selected_post_types,
				$posts_original_name,
				$scoped_attachment_ids,
				array(
					'mode'           => 'all',
					'selected_slugs' => array(),
				),
				array(),
				array(),
				$provider_scope
			);
			if ( is_wp_error( $scope_for_insert ) ) {
				return $scope_for_insert;
			}
			$scope_for_insert_sql  = isset( $scope_for_insert['condition_sql'] ) ? (string) $scope_for_insert['condition_sql'] : '';
			$scope_for_insert_args = isset( $scope_for_insert['args'] ) ? (array) $scope_for_insert['args'] : array();
			if ( '' === $scope_for_insert_sql ) {
				$scope_for_insert_sql  = $scope_sql;
				$scope_for_insert_args = $scope_args;
			}

			$delete_scope = $this->narrow_delete_scope_for_kept_destination_posts(
				$scope_sql,
				$scope_args,
				$posts_temp_name,
				$selected_post_types,
				is_array( $provider_scope ) ? $provider_scope : array()
			);
			if ( is_wp_error( $delete_scope ) ) {
				return $delete_scope;
			}
			$scope_sql  = (string) $delete_scope['condition_sql'];
			$scope_args = isset( $delete_scope['args'] ) ? (array) $delete_scope['args'] : array();
		}

		// Remap candidates are resolved in the posts_insert stage, after
		// posts_delete has freed in-scope IDs. Computing them here would keep
		// a collision against rows that the delete is about to remove, and the
		// replacement autoincrement ID can then occupy a source attachment ID.
		$scoped_remap_source_ids = array();

		// Build per-table name map so every step can look up its two table
		// names without carrying them in the step payload.
		$table_keys = array( 'posts', 'postmeta', 'comments', 'term_relationships', 'term_taxonomy', 'terms', 'termmeta', 'asenha_cfgroup_values', 'asenha_cfgroup_values_for_terms' );
		$tables_map = array();
		foreach ( $table_keys as $key ) {
			$info = isset( $scoped_tables[ $key ] ) ? (array) $scoped_tables[ $key ] : array();
			$tables_map[ $key ] = array(
				'temp_name'     => isset( $info['temp_name'] ) ? sanitize_text_field( (string) $info['temp_name'] ) : '',
				'original_name' => isset( $info['original_name'] ) ? sanitize_text_field( (string) $info['original_name'] ) : '',
			);
		}

		// Assemble the ordered step queue.
		$pending_steps       = array();
		$handled_temp_names  = array();

		if ( $run_scoped_posts_path ) {
			$handled_temp_names[] = $posts_temp_name;

			// Stage order mirrors apply_scoped_post_type_finalize(): postmeta
			// rows are deleted first (so the posts DELETE has no orphans), posts
			// are deleted, posts are re-inserted, then postmeta is re-inserted
			// using scope_for_insert. Dependent tables (comments,
			// term_relationships, term_taxonomy, terms, termmeta) follow with
			// the same delete-then-insert pattern.
			if ( '' !== $tables_map['postmeta']['temp_name'] ) {
				$pending_steps[]       = array( 'type' => 'scoped_op', 'key' => 'postmeta_delete' );
				$handled_temp_names[]  = $tables_map['postmeta']['temp_name'];
			}

			$pending_steps[] = array( 'type' => 'scoped_op', 'key' => 'posts_delete' );
			$pending_steps[] = array( 'type' => 'scoped_op', 'key' => 'posts_insert' );

			if ( '' !== $tables_map['postmeta']['temp_name'] ) {
				$pending_steps[] = array( 'type' => 'scoped_op', 'key' => 'postmeta_insert' );
			}

			if ( '' !== $tables_map['comments']['temp_name'] ) {
				$pending_steps[]       = array( 'type' => 'scoped_op', 'key' => 'comments_delete' );
				$pending_steps[]       = array( 'type' => 'scoped_op', 'key' => 'comments_insert' );
				$handled_temp_names[]  = $tables_map['comments']['temp_name'];
			}

			if ( '' !== $tables_map['term_relationships']['temp_name'] ) {
				$pending_steps[]       = array( 'type' => 'scoped_op', 'key' => 'tr_delete' );
				$pending_steps[]       = array( 'type' => 'scoped_op', 'key' => 'tr_insert' );
				$handled_temp_names[]  = $tables_map['term_relationships']['temp_name'];
			}

			if ( '' !== $tables_map['term_taxonomy']['temp_name'] && ( $this->is_scoped_terms_active() || ! empty( $scoped_term_taxonomy_ids ) ) ) {
				if ( empty( $scoped_term_taxonomy_ids ) ) {
					$handled_temp_names[] = $tables_map['term_taxonomy']['temp_name'];
				} else {
					$pending_steps[]      = array( 'type' => 'scoped_op', 'key' => 'tt_delete' );
					$pending_steps[]      = array( 'type' => 'scoped_op', 'key' => 'tt_insert' );
					$handled_temp_names[] = $tables_map['term_taxonomy']['temp_name'];
				}
			}

			if ( '' !== $tables_map['terms']['temp_name'] && ( $this->is_scoped_terms_active() || ! empty( $scoped_term_ids ) ) ) {
				if ( empty( $scoped_term_ids ) ) {
					$handled_temp_names[] = $tables_map['terms']['temp_name'];
				} else {
					$pending_steps[]      = array( 'type' => 'scoped_op', 'key' => 'terms_delete' );
					$pending_steps[]      = array( 'type' => 'scoped_op', 'key' => 'terms_insert' );
					$handled_temp_names[] = $tables_map['terms']['temp_name'];
				}
			}

			if ( '' !== $tables_map['termmeta']['temp_name'] && ( $this->is_scoped_terms_active() || ! empty( $scoped_term_ids ) ) ) {
				if ( empty( $scoped_term_ids ) ) {
					$handled_temp_names[] = $tables_map['termmeta']['temp_name'];
				} else {
					$pending_steps[]      = array( 'type' => 'scoped_op', 'key' => 'termmeta_delete' );
					$pending_steps[]      = array( 'type' => 'scoped_op', 'key' => 'termmeta_insert' );
					$handled_temp_names[] = $tables_map['termmeta']['temp_name'];
				}
			}

			// ASE Custom Field Groups value tables. `asenha_cfgroup_values` is
			// scoped by post_id via the posts scope (same pattern as postmeta).
			// `asenha_cfgroup_values_for_terms` is scoped by term_id. An
			// explicitly active but empty term scope is cleaned up without
			// swapping the whole table.
			if ( '' !== $tables_map['asenha_cfgroup_values']['temp_name'] ) {
				$pending_steps[]      = array( 'type' => 'scoped_op', 'key' => 'cfv_delete' );
				$pending_steps[]      = array( 'type' => 'scoped_op', 'key' => 'cfv_insert' );
				$handled_temp_names[] = $tables_map['asenha_cfgroup_values']['temp_name'];
			}

			if ( '' !== $tables_map['asenha_cfgroup_values_for_terms']['temp_name'] && ( $this->is_scoped_terms_active() || ! empty( $scoped_term_ids ) ) ) {
				if ( empty( $scoped_term_ids ) ) {
					$handled_temp_names[] = $tables_map['asenha_cfgroup_values_for_terms']['temp_name'];
				} else {
					$pending_steps[]      = array( 'type' => 'scoped_op', 'key' => 'cfvt_delete' );
					$pending_steps[]      = array( 'type' => 'scoped_op', 'key' => 'cfvt_insert' );
					$handled_temp_names[] = $tables_map['asenha_cfgroup_values_for_terms']['temp_name'];
				}
			}

			// Drop each scoped temp table (one step each) and bump
			// tables_swapped per successful drop, matching legacy semantics.
			$handled_temp_names = array_values( array_unique( $handled_temp_names ) );
			foreach ( $handled_temp_names as $temp_name ) {
				$pending_steps[] = array( 'type' => 'cleanup_temp', 'temp_name' => $temp_name );
			}
		}

		// Enqueue swap steps for every non-scoped temp table so each one is
		// handled in its own request window (RENAME TABLE is DDL and fast,
		// but we still isolate them to keep each step window well-bounded).
		foreach ( $temp_tables as $temp_info ) {
			if ( empty( $temp_info['temp_name'] ) || empty( $temp_info['original_name'] ) ) {
				continue;
			}
			if ( in_array( $temp_info['temp_name'], $handled_temp_names, true ) ) {
				continue;
			}
			$pending_steps[] = array(
				'type'          => 'swap',
				'temp_name'     => sanitize_text_field( (string) $temp_info['temp_name'] ),
				'original_name' => sanitize_text_field( (string) $temp_info['original_name'] ),
			);
		}

		// Recalculate destination term counts after scoped posts/term writes,
		// then restore preserved options and Freemius rows, flush caches,
		// emit the log entry, and delete the state transient.
		if ( $run_scoped_posts_path ) {
			$pending_steps[] = array( 'type' => 'recount_terms' );
		}
		$pending_steps[] = array( 'type' => 'restore' );

		$finalize_id = wp_generate_uuid4();

		$state = array(
			'version'                  => 1,
			'finalize_id'              => $finalize_id,
			'created_at'               => time(),
			'updated_at'               => time(),
			'preserve_options'         => array_values( array_map( 'sanitize_text_field', (array) $preserve_options ) ),
			'preserved_values'         => $preserved_values,
			'freemius_options'         => $freemius_options,
			'is_scoped_mode'           => $is_scoped_mode && $run_scoped_posts_path,
			'post_types_filter_mode'   => $post_types_filter_mode,
			'selected_post_types'      => $selected_post_types,
			'scope_sql'                => $scope_sql,
			'scope_args'               => $scope_args,
			'scope_for_insert_sql'     => $scope_for_insert_sql,
			'scope_for_insert_args'    => $scope_for_insert_args,
			'scoped_term_taxonomy_ids' => $scoped_term_taxonomy_ids,
			'scoped_term_ids'          => $scoped_term_ids,
			'scoped_attachment_ids'    => $this->normalize_positive_id_list( $scoped_attachment_ids ),
			'asenha_cpt_defs_scope'    => is_array( $asenha_cpt_defs_scope ) ? $asenha_cpt_defs_scope : array(),
			'asenha_ctax_defs_scope'   => is_array( $asenha_ctax_defs_scope ) ? $asenha_ctax_defs_scope : array(),
			'asenha_cfgroup_defs_scope' => is_array( $asenha_cfgroup_defs_scope ) ? $asenha_cfgroup_defs_scope : array(),
			'provider_scope'           => $this->normalize_provider_scope( $provider_scope ),
			'remap_after_delete'       => true,
			'scoped_terms_active'      => $this->is_scoped_terms_active(),
			'posts_destination_mode'      => $this->get_posts_destination_mode(),
			'posts_destination_author_id' => $this->get_posts_destination_author_id(),
			'tables'                   => $tables_map,
			'pending_steps'            => $pending_steps,
			'completed_steps'          => 0,
			'total_steps'              => count( $pending_steps ),
			'handled_temp_names'       => $handled_temp_names,
			'tables_swapped'           => 0,
			'scoped_finalize_stats'    => $this->default_scoped_finalize_stats( $post_types_filter_mode, $selected_post_types ),
			'scoped_remap_source_ids'  => $scoped_remap_source_ids,
			'scoped_post_id_remap'     => array(),
			'term_taxonomy_ids_to_recount' => array(),
			'done'                     => false,
		);

		$this->save_finalize_state( $finalize_id, $state );

		// One-line diagnostic so any future source/target prefix mismatch
		// surfaces immediately in the sync log (see plan for context):
		// - scoped_posts_matched should be true when scope covers posts.
		// - run_scoped_posts_path should match; if mismatched, the scoped
		//   branch is being skipped and data will land in the wrong tables.
		$step_type_counts = array();
		$step_keys        = array();
		foreach ( $pending_steps as $step ) {
			if ( ! is_array( $step ) ) {
				continue;
			}
			$step_type = isset( $step['type'] ) ? (string) $step['type'] : '';
			if ( '' !== $step_type ) {
				$step_type_counts[ $step_type ] = isset( $step_type_counts[ $step_type ] )
					? (int) $step_type_counts[ $step_type ] + 1
					: 1;
			}
			if ( ! empty( $step['key'] ) ) {
				$step_keys[] = (string) $step['key'];
			}
		}

		$temp_table_names = array();
		foreach ( (array) $temp_tables as $temp_info ) {
			if ( is_array( $temp_info ) && ! empty( $temp_info['temp_name'] ) ) {
				$temp_table_names[] = (string) $temp_info['temp_name'];
			}
		}

		$this->logger->log( 'sync', 'info', 'Finalize plan built', array(
			'finalize_id'           => $finalize_id,
			'target_prefix'         => $wpdb->prefix,
			'is_scoped_mode'        => (bool) $is_scoped_mode,
			'run_scoped_posts_path' => (bool) $run_scoped_posts_path,
			'scoped_posts_matched'  => ! empty( $scoped_tables['posts']['temp_name'] ),
			'temp_tables_found'     => $temp_table_names,
			'step_types'            => $step_type_counts,
			'step_keys'             => $step_keys,
			'total_steps'           => (int) $state['total_steps'],
		) );

		return array(
			'finalize_id' => $finalize_id,
			'total_steps' => $state['total_steps'],
		);
	}

	/**
	 * Execute as many queued finalize steps as possible within a wall-clock
	 * budget, persist updated state, and return progress info.
	 *
	 * Guarantees at least one step is attempted per call (so progress is
	 * always made even with a very tight budget). Subsequent calls resume
	 * exactly where the previous window stopped.
	 *
	 * @since 8.7.0
	 *
	 * @param string $finalize_id     Finalize id returned by build_finalize_plan().
	 * @param int    $budget_seconds  Soft wall-clock budget; 0 means run until queue is empty.
	 * @return array|WP_Error {
	 *     @type bool $done             True once the queue is empty and restore step has run.
	 *     @type int  $tables_swapped   Running total of tables finalized / swapped.
	 *     @type int  $completed_steps  Number of steps finished so far.
	 *     @type int  $total_steps      Total steps in the plan.
	 *     @type int  $remaining_steps  Steps still pending.
	 *     @type int  $next_cursor      Index of the next pending step (for progress UIs).
	 *     @type array $stats           Scoped finalize counters (deleted/inserted per table).
	 * } or WP_Error on failure.
	 */
	public function execute_finalize_step_window( $finalize_id, $budget_seconds = self::FINALIZE_WINDOW_BUDGET_SECONDS ) {
		$state = $this->load_finalize_state( $finalize_id );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$this->set_scoped_terms_active( ! empty( $state['scoped_terms_active'] ) );
		$this->set_posts_destination_mode( isset( $state['posts_destination_mode'] ) ? $state['posts_destination_mode'] : 'replace' );
		$this->set_posts_destination_author_id( isset( $state['posts_destination_author_id'] ) ? $state['posts_destination_author_id'] : 0 );

		$started_at = microtime( true );
		$did_any    = false;

		while ( ! empty( $state['pending_steps'] ) ) {
			// Always perform at least one step per call so that a too-tight
			// budget can never cause zero forward progress.
			if ( $did_any && $budget_seconds > 0 && ( microtime( true ) - $started_at ) >= (float) $budget_seconds ) {
				break;
			}

			$step = array_shift( $state['pending_steps'] );
			$did_any = true;

			$result = $this->run_finalize_step( $state, $step );
			if ( is_wp_error( $result ) ) {
				// Re-queue the failed step at the front so a future call or
				// debugging session can see it, then persist state and return
				// the error to the caller.
				array_unshift( $state['pending_steps'], $step );
				$state['updated_at'] = time();
				$this->save_finalize_state( $finalize_id, $state );
				return $result;
			}

			$state['completed_steps']++;
			$state['updated_at'] = time();

			// Persist state after every step so a mid-window crash cannot
			// lose progress beyond the single step currently executing.
			$this->save_finalize_state( $finalize_id, $state );
		}

		$done = empty( $state['pending_steps'] );
		if ( $done ) {
			$state['done'] = true;
			$this->save_finalize_state( $finalize_id, $state );
			// Restore step already deleted the transient, but guard against
			// double-delete races by ignoring any missing state silently.
			delete_transient( self::FINALIZE_STATE_TRANSIENT_PREFIX . $finalize_id );
		}

		return array(
			'done'            => $done,
			'tables_swapped'  => (int) $state['tables_swapped'],
			'completed_steps' => (int) $state['completed_steps'],
			'total_steps'     => (int) $state['total_steps'],
			'remaining_steps' => count( $state['pending_steps'] ),
			'next_cursor'     => (int) $state['completed_steps'],
			'stats'           => isset( $state['scoped_finalize_stats'] ) ? (array) $state['scoped_finalize_stats'] : array(),
		);
	}

	/**
	 * Dispatch a single finalize step to the appropriate runner.
	 *
	 * @param array $state Finalize state, passed by reference so runners can update counters.
	 * @param array $step  Step descriptor (type + type-specific keys).
	 * @return true|WP_Error
	 */
	private function run_finalize_step( &$state, $step ) {
		$type = isset( $step['type'] ) ? (string) $step['type'] : '';

		switch ( $type ) {
			case 'scoped_op':
				return $this->run_finalize_scoped_op( $state, isset( $step['key'] ) ? (string) $step['key'] : '' );

			case 'cleanup_temp':
				return $this->run_finalize_cleanup_temp( $state, isset( $step['temp_name'] ) ? (string) $step['temp_name'] : '' );

			case 'swap':
				return $this->run_finalize_swap(
					$state,
					isset( $step['temp_name'] ) ? (string) $step['temp_name'] : '',
					isset( $step['original_name'] ) ? (string) $step['original_name'] : ''
				);

			case 'recount_terms':
				return $this->run_finalize_recount_terms( $state );

			case 'restore':
				return $this->run_finalize_restore( $state );
		}

		return new WP_Error( 'unknown_finalize_step', __( 'Unknown finalize step type.', 'admin-site-enhancements' ) );
	}

	/**
	 * Run a single scoped stage. SQL matches apply_scoped_post_type_finalize()
	 * stage-for-stage; see that method for the design rationale behind each
	 * query (delete-before-insert ordering, scope_for_insert relaxation,
	 * common-column JOINs, duplicate-key pre-cleanup, etc.).
	 *
	 * @param array  $state      Finalize state (by reference for stat updates).
	 * @param string $stage_key  One of postmeta_delete|posts_delete|posts_insert|postmeta_insert|
	 *                           comments_delete|comments_insert|tr_delete|tr_insert|
	 *                           tt_delete|tt_insert|terms_delete|terms_insert|
	 *                           termmeta_delete|termmeta_insert|
	 *                           cfv_delete|cfv_insert|cfvt_delete|cfvt_insert.
	 * @return true|WP_Error
	 */
	private function run_finalize_scoped_op( &$state, $stage_key ) {
		global $wpdb;

		$tables                = isset( $state['tables'] ) ? (array) $state['tables'] : array();
		$scope_sql             = isset( $state['scope_sql'] ) ? (string) $state['scope_sql'] : '';
		$scope_args            = isset( $state['scope_args'] ) ? (array) $state['scope_args'] : array();
		$scope_for_insert_sql  = isset( $state['scope_for_insert_sql'] ) ? (string) $state['scope_for_insert_sql'] : '';
		$scope_for_insert_args = isset( $state['scope_for_insert_args'] ) ? (array) $state['scope_for_insert_args'] : array();

		$posts_temp     = isset( $tables['posts']['temp_name'] ) ? (string) $tables['posts']['temp_name'] : '';
		$posts_original = isset( $tables['posts']['original_name'] ) ? (string) $tables['posts']['original_name'] : '';

		if ( '' === $posts_original ) {
			return new WP_Error( 'scoped_finalize_missing_posts_table', __( 'Scoped finalize is missing the posts table.', 'admin-site-enhancements' ) );
		}

		$safe_posts_temp     = '`' . str_replace( '`', '``', $posts_temp ) . '`';
		$safe_posts_original = '`' . str_replace( '`', '``', $posts_original ) . '`';

		$stats = isset( $state['scoped_finalize_stats'] ) ? (array) $state['scoped_finalize_stats'] : array();

		switch ( $stage_key ) {
			case 'postmeta_delete': {
				$postmeta_original = (string) $tables['postmeta']['original_name'];
				if ( '' === $postmeta_original ) {
					return new WP_Error( 'scoped_postmeta_missing', __( 'Scoped postmeta finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				$safe_postmeta_original = '`' . str_replace( '`', '``', $postmeta_original ) . '`';

				$sql = "DELETE FROM {$safe_postmeta_original} WHERE post_id IN (SELECT ID FROM {$safe_posts_original} WHERE {$scope_sql})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! empty( $scope_args ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$affected = $wpdb->query( $wpdb->prepare( $sql, $scope_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$affected = $wpdb->query( $sql );
				}
				if ( false === $affected ) {
					return new WP_Error( 'scoped_postmeta_delete_failed', __( 'Failed deleting scoped postmeta rows.', 'admin-site-enhancements' ) );
				}
				$stats['postmeta_deleted']        = (int) $affected;
				$stats['postmeta_table_included'] = true;
				break;
			}

			case 'posts_delete': {
				$sql = "DELETE FROM {$safe_posts_original}
					WHERE ID IN (
						SELECT scoped_ids.ID FROM (
							SELECT scope_posts.ID
							FROM {$safe_posts_original} scope_posts
							WHERE {$scope_sql}
						) scoped_ids
					)"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! empty( $scope_args ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$affected = $wpdb->query( $wpdb->prepare( $sql, $scope_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$affected = $wpdb->query( $sql );
				}
				if ( false === $affected ) {
					return new WP_Error( 'scoped_posts_delete_failed', __( 'Failed deleting scoped posts rows.', 'admin-site-enhancements' ) );
				}
				$stats['posts_deleted'] = (int) $affected;
				break;
			}

			case 'posts_insert': {
				$author_result = $this->assign_posts_destination_author_on_temp_table(
					$posts_temp,
					isset( $state['selected_post_types'] ) ? (array) $state['selected_post_types'] : array(),
					isset( $state['provider_scope'] ) ? (array) $state['provider_scope'] : array()
				);
				if ( is_wp_error( $author_result ) ) {
					return $author_result;
				}

				$posts_common_cols = $this->get_common_columns_for_tables( $posts_original, $posts_temp );
				if ( empty( $posts_common_cols ) ) {
					$this->logger->log( 'sync', 'error', 'Scoped posts common columns empty', array(
						'original' => $posts_original,
						'temp'     => $posts_temp,
					) );
					return new WP_Error( 'scoped_posts_no_common_columns', __( 'No common columns between source and target for scoped posts insert.', 'admin-site-enhancements' ) );
				}

				$remap_map = array();
				if ( ! empty( $state['remap_after_delete'] ) ) {
					$remap_map = $this->build_scoped_post_id_remap_for_insert( $state, $posts_temp, $posts_original, $posts_common_cols );
					if ( is_wp_error( $remap_map ) ) {
						return $remap_map;
					}
				} else {
					$legacy_ids = isset( $state['scoped_remap_source_ids'] ) ? $this->normalize_positive_id_list( (array) $state['scoped_remap_source_ids'] ) : array();
					if ( ! empty( $legacy_ids ) ) {
						$remap_map = $this->insert_scoped_remapped_post_rows( $posts_temp, $posts_original, $legacy_ids, $posts_common_cols );
						if ( is_wp_error( $remap_map ) ) {
							return $remap_map;
						}
					}
				}

				$remap_map = $this->normalize_scoped_post_id_remap( $remap_map );
				$remap_ids = array_map( 'intval', array_keys( $remap_map ) );
				$state['scoped_post_id_remap']    = $remap_map;
				$state['scoped_remap_source_ids'] = $remap_ids;
				$stats['posts_remapped']          = count( $remap_map );

				$insert_cols = $this->quote_column_list( $posts_common_cols );
				$select_cols = $this->quote_column_list( $posts_common_cols, 'src' );
				$not_in_sql  = '';
				$not_in_args = array();
				if ( ! empty( $remap_ids ) ) {
					$ph          = implode( ', ', array_fill( 0, count( $remap_ids ), '%d' ) );
					$not_in_sql  = " AND src.ID NOT IN ({$ph})";
					$not_in_args = $remap_ids;
				}
				$sql = "INSERT INTO {$safe_posts_original} ({$insert_cols}) SELECT {$select_cols} FROM {$safe_posts_temp} src LEFT JOIN {$safe_posts_original} dest ON dest.ID = src.ID WHERE dest.ID IS NULL{$not_in_sql}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! empty( $not_in_args ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$affected = $wpdb->query( $wpdb->prepare( $sql, $not_in_args ) );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$affected = $wpdb->query( $sql );
				}
				if ( false === $affected ) {
					$this->logger->log( 'sync', 'error', 'Scoped posts INSERT failed', array(
						'mysql_error' => (string) $wpdb->last_error,
						'sql'         => $sql,
					) );
					return new WP_Error( 'scoped_posts_insert_failed', __( 'Failed inserting scoped posts rows.', 'admin-site-enhancements' ) );
				}
				$stats['posts_inserted'] = (int) $affected + (int) ( isset( $stats['posts_remapped'] ) ? $stats['posts_remapped'] : 0 );
				break;
			}

			case 'postmeta_insert': {
				$postmeta_temp     = (string) $tables['postmeta']['temp_name'];
				$postmeta_original = (string) $tables['postmeta']['original_name'];
				if ( '' === $postmeta_temp || '' === $postmeta_original ) {
					return new WP_Error( 'scoped_postmeta_missing', __( 'Scoped postmeta finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				$safe_postmeta_temp     = '`' . str_replace( '`', '``', $postmeta_temp ) . '`';
				$safe_postmeta_original = '`' . str_replace( '`', '``', $postmeta_original ) . '`';

				$common_cols = $this->get_common_metadata_columns_for_tables( $postmeta_original, $postmeta_temp );
				if ( empty( $common_cols ) ) {
					return new WP_Error( 'scoped_postmeta_no_common_columns', __( 'No common columns between source and target for scoped postmeta insert.', 'admin-site-enhancements' ) );
				}
				$insert_cols = $this->quote_column_list( $common_cols );
				$id_remap    = $this->normalize_scoped_post_id_remap( isset( $state['scoped_post_id_remap'] ) ? (array) $state['scoped_post_id_remap'] : array() );
				$select_cols = $this->build_scoped_select_expressions_for_id_remap( $common_cols, 'src', 'post_id', $id_remap );
				$re_fr       = $this->get_scoped_post_id_remap_left_join( $id_remap, 'src', 'post_id' );
				$re_join     = ( $re_fr && ! empty( $re_fr['sql'] ) ) ? ( $re_fr['sql'] . ' ' ) : '';
				$re_args     = ( $re_fr && isset( $re_fr['args'] ) ) ? (array) $re_fr['args'] : array();
				$fk_expr     = $this->get_scoped_fk_id_sql_expression( $id_remap, 'src', 'post_id' );
				$posts_in    = $this->get_scoped_posts_inner_join_on_remap( $safe_posts_original, $fk_expr, $scope_for_insert_sql );

				$sql = $this->build_scoped_metadata_insert_sql(
					$safe_postmeta_original,
					$safe_postmeta_temp,
					$insert_cols,
					$select_cols,
					$re_join . $posts_in
				);
				$prep_args = array_merge( $re_args, $scope_for_insert_args );
				if ( ! empty( $prep_args ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$affected = $wpdb->query( $wpdb->prepare( $sql, $prep_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$affected = $wpdb->query( $sql );
				}
				if ( false === $affected ) {
					$this->logger->log( 'sync', 'error', 'Scoped postmeta INSERT failed', array(
						'mysql_error' => (string) $wpdb->last_error,
						'sql'         => $sql,
					) );
					return new WP_Error( 'scoped_postmeta_insert_failed', __( 'Failed inserting scoped postmeta rows.', 'admin-site-enhancements' ) );
				}
				$stats['postmeta_inserted'] = (int) $affected;
				break;
			}

			case 'comments_delete': {
				$comments_original = (string) $tables['comments']['original_name'];
				if ( '' === $comments_original ) {
					return new WP_Error( 'scoped_comments_missing', __( 'Scoped comments finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				$safe_comments_original = '`' . str_replace( '`', '``', $comments_original ) . '`';

				$sql = "DELETE FROM {$safe_comments_original} WHERE comment_post_ID IN (SELECT ID FROM {$safe_posts_original} WHERE {$scope_sql})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! empty( $scope_args ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$affected = $wpdb->query( $wpdb->prepare( $sql, $scope_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$affected = $wpdb->query( $sql );
				}
				if ( false === $affected ) {
					return new WP_Error( 'scoped_comments_delete_failed', __( 'Failed deleting scoped comments rows.', 'admin-site-enhancements' ) );
				}
				$stats['comments_deleted']        = (int) $affected;
				$stats['comments_table_included'] = true;
				break;
			}

			case 'comments_insert': {
				$comments_temp     = (string) $tables['comments']['temp_name'];
				$comments_original = (string) $tables['comments']['original_name'];
				if ( '' === $comments_temp || '' === $comments_original ) {
					return new WP_Error( 'scoped_comments_missing', __( 'Scoped comments finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				$safe_comments_temp     = '`' . str_replace( '`', '``', $comments_temp ) . '`';
				$safe_comments_original = '`' . str_replace( '`', '``', $comments_original ) . '`';

				$common_cols = $this->get_common_columns_for_tables( $comments_original, $comments_temp );
				if ( empty( $common_cols ) ) {
					return new WP_Error( 'scoped_comments_no_common_columns', __( 'No common columns between source and target for scoped comments insert.', 'admin-site-enhancements' ) );
				}
				$insert_cols = $this->quote_column_list( $common_cols );
				$id_remap    = $this->normalize_scoped_post_id_remap( isset( $state['scoped_post_id_remap'] ) ? (array) $state['scoped_post_id_remap'] : array() );
				$select_cols = $this->build_scoped_select_expressions_for_id_remap( $common_cols, 'src', 'comment_post_ID', $id_remap );
				$re_fr       = $this->get_scoped_post_id_remap_left_join( $id_remap, 'src', 'comment_post_ID' );
				$re_join     = ( $re_fr && ! empty( $re_fr['sql'] ) ) ? ( $re_fr['sql'] . ' ' ) : '';
				$re_args     = ( $re_fr && isset( $re_fr['args'] ) ) ? (array) $re_fr['args'] : array();
				$fk_expr     = $this->get_scoped_fk_id_sql_expression( $id_remap, 'src', 'comment_post_ID' );
				$posts_in    = $this->get_scoped_posts_inner_join_on_remap( $safe_posts_original, $fk_expr, $scope_for_insert_sql );

				$sql = "INSERT INTO {$safe_comments_original} ({$insert_cols})
					SELECT {$select_cols} FROM {$safe_comments_temp} src
					{$re_join}{$posts_in}
					LEFT JOIN {$safe_comments_original} dest ON dest.comment_ID = src.comment_ID
					WHERE dest.comment_ID IS NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$prep_args = array_merge( $re_args, $scope_for_insert_args );
				if ( ! empty( $prep_args ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$affected = $wpdb->query( $wpdb->prepare( $sql, $prep_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$affected = $wpdb->query( $sql );
				}
				if ( false === $affected ) {
					return new WP_Error( 'scoped_comments_insert_failed', __( 'Failed inserting scoped comments rows.', 'admin-site-enhancements' ) );
				}
				$stats['comments_inserted'] = (int) $affected;
				break;
			}

			case 'tr_delete': {
				$tr_original = (string) $tables['term_relationships']['original_name'];
				if ( '' === $tr_original ) {
					return new WP_Error( 'scoped_tr_missing', __( 'Scoped term_relationships finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				$safe_tr_original = '`' . str_replace( '`', '``', $tr_original ) . '`';

				$state['term_taxonomy_ids_to_recount'] = $this->merge_term_taxonomy_ids_to_recount(
					isset( $state['term_taxonomy_ids_to_recount'] ) ? $state['term_taxonomy_ids_to_recount'] : array(),
					$this->get_term_taxonomy_ids_for_scoped_posts(
						$posts_original,
						$tr_original,
						$scope_sql,
						$scope_args
					)
				);

				$sql = "DELETE FROM {$safe_tr_original} WHERE object_id IN (SELECT ID FROM {$safe_posts_original} WHERE {$scope_sql})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! empty( $scope_args ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$affected = $wpdb->query( $wpdb->prepare( $sql, $scope_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$affected = $wpdb->query( $sql );
				}
				if ( false === $affected ) {
					return new WP_Error( 'scoped_term_relationships_delete_failed', __( 'Failed deleting scoped term relationship rows.', 'admin-site-enhancements' ) );
				}
				$stats['term_relationships_deleted']        = (int) $affected;
				$stats['term_relationships_table_included'] = true;
				break;
			}

			case 'tr_insert': {
				$tr_temp     = (string) $tables['term_relationships']['temp_name'];
				$tr_original = (string) $tables['term_relationships']['original_name'];
				if ( '' === $tr_temp || '' === $tr_original ) {
					return new WP_Error( 'scoped_tr_missing', __( 'Scoped term_relationships finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				$safe_tr_temp     = '`' . str_replace( '`', '``', $tr_temp ) . '`';
				$safe_tr_original = '`' . str_replace( '`', '``', $tr_original ) . '`';

				$common_cols = $this->get_common_columns_for_tables( $tr_original, $tr_temp );
				if ( empty( $common_cols ) ) {
					return new WP_Error( 'scoped_term_relationships_no_common_columns', __( 'No common columns between source and target for scoped term_relationships insert.', 'admin-site-enhancements' ) );
				}
				$insert_cols = $this->quote_column_list( $common_cols );
				$id_remap    = $this->normalize_scoped_post_id_remap( isset( $state['scoped_post_id_remap'] ) ? (array) $state['scoped_post_id_remap'] : array() );
				$select_cols = $this->build_scoped_select_expressions_for_id_remap( $common_cols, 'src', 'object_id', $id_remap );
				$re_fr       = $this->get_scoped_post_id_remap_left_join( $id_remap, 'src', 'object_id' );
				$re_join     = ( $re_fr && ! empty( $re_fr['sql'] ) ) ? ( $re_fr['sql'] . ' ' ) : '';
				$re_args     = ( $re_fr && isset( $re_fr['args'] ) ) ? (array) $re_fr['args'] : array();
				$fk_expr     = $this->get_scoped_fk_id_sql_expression( $id_remap, 'src', 'object_id' );
				$posts_in    = $this->get_scoped_posts_inner_join_on_remap( $safe_posts_original, $fk_expr, $scope_for_insert_sql );

				$sql = "INSERT INTO {$safe_tr_original} ({$insert_cols})
					SELECT {$select_cols} FROM {$safe_tr_temp} src
					{$re_join}{$posts_in}
					LEFT JOIN {$safe_tr_original} dest
						ON dest.object_id = {$fk_expr} AND dest.term_taxonomy_id = src.term_taxonomy_id
					WHERE dest.object_id IS NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$prep_args = array_merge( $re_args, $scope_for_insert_args );
				if ( ! empty( $prep_args ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$affected = $wpdb->query( $wpdb->prepare( $sql, $prep_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$affected = $wpdb->query( $sql );
				}
				if ( false === $affected ) {
					return new WP_Error( 'scoped_term_relationships_insert_failed', __( 'Failed inserting scoped term relationship rows.', 'admin-site-enhancements' ) );
				}
				$stats['term_relationships_inserted'] = (int) $affected;

				$state['term_taxonomy_ids_to_recount'] = $this->merge_term_taxonomy_ids_to_recount(
					isset( $state['term_taxonomy_ids_to_recount'] ) ? $state['term_taxonomy_ids_to_recount'] : array(),
					$this->get_term_taxonomy_ids_for_scoped_posts(
						$posts_original,
						$tr_original,
						$scope_sql,
						$scope_args
					)
				);
				break;
			}

			case 'tt_delete': {
				$tt_temp     = (string) $tables['term_taxonomy']['temp_name'];
				$tt_original = (string) $tables['term_taxonomy']['original_name'];
				$ids         = isset( $state['scoped_term_taxonomy_ids'] ) ? (array) $state['scoped_term_taxonomy_ids'] : array();
				if ( '' === $tt_temp || '' === $tt_original || empty( $ids ) ) {
					return new WP_Error( 'scoped_tt_missing', __( 'Scoped term_taxonomy finalize is missing inputs.', 'admin-site-enhancements' ) );
				}
				$safe_tt_temp     = '`' . str_replace( '`', '``', $tt_temp ) . '`';
				$safe_tt_original = '`' . str_replace( '`', '``', $tt_original ) . '`';

				$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
				$sql_by_id    = "DELETE FROM {$safe_tt_original} WHERE term_taxonomy_id IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$deleted_by_id = $wpdb->query( $wpdb->prepare( $sql_by_id, $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				if ( false === $deleted_by_id ) {
					return new WP_Error( 'scoped_term_taxonomy_delete_failed', __( 'Failed deleting scoped term_taxonomy rows.', 'admin-site-enhancements' ) );
				}

				$tr_original = isset( $tables['term_relationships']['original_name'] ) ? (string) $tables['term_relationships']['original_name'] : '';
				$deleted_by_key = $this->delete_conflicting_term_taxonomy_rows( $tt_original, $tt_temp, $tr_original );
				if ( is_wp_error( $deleted_by_key ) ) {
					return $deleted_by_key;
				}
				$stats['term_taxonomy_deleted']        = (int) $deleted_by_id + (int) $deleted_by_key;
				$stats['term_taxonomy_table_included'] = true;
				break;
			}

			case 'tt_insert': {
				$tt_temp     = (string) $tables['term_taxonomy']['temp_name'];
				$tt_original = (string) $tables['term_taxonomy']['original_name'];
				if ( '' === $tt_temp || '' === $tt_original ) {
					return new WP_Error( 'scoped_tt_missing', __( 'Scoped term_taxonomy finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				$safe_tt_temp     = '`' . str_replace( '`', '``', $tt_temp ) . '`';
				$safe_tt_original = '`' . str_replace( '`', '``', $tt_original ) . '`';

				$common_cols = $this->get_common_columns_for_tables( $tt_original, $tt_temp );
				if ( empty( $common_cols ) ) {
					return new WP_Error( 'scoped_term_taxonomy_no_common_columns', __( 'No common columns between source and target for scoped term_taxonomy insert.', 'admin-site-enhancements' ) );
				}
				$insert_cols = $this->quote_column_list( $common_cols );
				$select_cols = $this->quote_column_list( $common_cols, 'src' );

				$sql = "INSERT INTO {$safe_tt_original} ({$insert_cols})
					SELECT {$select_cols} FROM {$safe_tt_temp} src
					LEFT JOIN {$safe_tt_original} dest ON dest.term_taxonomy_id = src.term_taxonomy_id
					WHERE dest.term_taxonomy_id IS NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$affected = $wpdb->query( $sql );
				if ( false === $affected ) {
					return new WP_Error( 'scoped_term_taxonomy_insert_failed', __( 'Failed inserting scoped term_taxonomy rows.', 'admin-site-enhancements' ) );
				}
				$stats['term_taxonomy_inserted'] = (int) $affected;
				break;
			}

			case 'terms_delete': {
				$terms_temp     = (string) $tables['terms']['temp_name'];
				$terms_original = (string) $tables['terms']['original_name'];
				$ids            = isset( $state['scoped_term_ids'] ) ? (array) $state['scoped_term_ids'] : array();
				if ( '' === $terms_temp || '' === $terms_original || empty( $ids ) ) {
					return new WP_Error( 'scoped_terms_missing', __( 'Scoped terms finalize is missing inputs.', 'admin-site-enhancements' ) );
				}
				$safe_terms_temp     = '`' . str_replace( '`', '``', $terms_temp ) . '`';
				$safe_terms_original = '`' . str_replace( '`', '``', $terms_original ) . '`';

				$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
				$sql_by_id    = "DELETE FROM {$safe_terms_original} WHERE term_id IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$deleted_by_id = $wpdb->query( $wpdb->prepare( $sql_by_id, $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				if ( false === $deleted_by_id ) {
					return new WP_Error( 'scoped_terms_delete_failed', __( 'Failed deleting scoped terms rows.', 'admin-site-enhancements' ) );
				}

				$deleted_by_slug = $this->delete_conflicting_terms_rows_by_slug( $terms_original, $terms_temp );
				if ( is_wp_error( $deleted_by_slug ) ) {
					return $deleted_by_slug;
				}
				$stats['terms_deleted']        = (int) $deleted_by_id + (int) $deleted_by_slug;
				$stats['terms_table_included'] = true;
				break;
			}

			case 'terms_insert': {
				$terms_temp     = (string) $tables['terms']['temp_name'];
				$terms_original = (string) $tables['terms']['original_name'];
				if ( '' === $terms_temp || '' === $terms_original ) {
					return new WP_Error( 'scoped_terms_missing', __( 'Scoped terms finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				$safe_terms_temp     = '`' . str_replace( '`', '``', $terms_temp ) . '`';
				$safe_terms_original = '`' . str_replace( '`', '``', $terms_original ) . '`';

				$common_cols = $this->get_common_columns_for_tables( $terms_original, $terms_temp );
				if ( empty( $common_cols ) ) {
					return new WP_Error( 'scoped_terms_no_common_columns', __( 'No common columns between source and target for scoped terms insert.', 'admin-site-enhancements' ) );
				}
				$insert_cols = $this->quote_column_list( $common_cols );
				$select_cols = $this->quote_column_list( $common_cols, 'src' );

				$sql = "INSERT INTO {$safe_terms_original} ({$insert_cols})
					SELECT {$select_cols} FROM {$safe_terms_temp} src
					LEFT JOIN {$safe_terms_original} dest ON dest.term_id = src.term_id
					WHERE dest.term_id IS NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$affected = $wpdb->query( $sql );
				if ( false === $affected ) {
					return new WP_Error( 'scoped_terms_insert_failed', __( 'Failed inserting scoped terms rows.', 'admin-site-enhancements' ) );
				}
				$stats['terms_inserted'] = (int) $affected;
				break;
			}

			case 'termmeta_delete': {
				$termmeta_original = (string) $tables['termmeta']['original_name'];
				$ids               = isset( $state['scoped_term_ids'] ) ? (array) $state['scoped_term_ids'] : array();
				if ( '' === $termmeta_original || empty( $ids ) ) {
					return new WP_Error( 'scoped_termmeta_missing', __( 'Scoped termmeta finalize is missing inputs.', 'admin-site-enhancements' ) );
				}
				$safe_termmeta_original = '`' . str_replace( '`', '``', $termmeta_original ) . '`';

				$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
				$sql          = "DELETE FROM {$safe_termmeta_original} WHERE term_id IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$affected = $wpdb->query( $wpdb->prepare( $sql, $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				if ( false === $affected ) {
					return new WP_Error( 'scoped_termmeta_delete_failed', __( 'Failed deleting scoped termmeta rows.', 'admin-site-enhancements' ) );
				}
				$stats['termmeta_deleted']        = (int) $affected;
				$stats['termmeta_table_included'] = true;
				break;
			}

			case 'termmeta_insert': {
				$termmeta_temp     = (string) $tables['termmeta']['temp_name'];
				$termmeta_original = (string) $tables['termmeta']['original_name'];
				if ( '' === $termmeta_temp || '' === $termmeta_original ) {
					return new WP_Error( 'scoped_termmeta_missing', __( 'Scoped termmeta finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				$safe_termmeta_temp     = '`' . str_replace( '`', '``', $termmeta_temp ) . '`';
				$safe_termmeta_original = '`' . str_replace( '`', '``', $termmeta_original ) . '`';

				$common_cols = $this->get_common_metadata_columns_for_tables( $termmeta_original, $termmeta_temp );
				if ( empty( $common_cols ) ) {
					return new WP_Error( 'scoped_termmeta_no_common_columns', __( 'No common columns between source and target for scoped termmeta insert.', 'admin-site-enhancements' ) );
				}
				$insert_cols = $this->quote_column_list( $common_cols );
				$select_cols = $this->quote_column_list( $common_cols, 'src' );

				$sql = $this->build_scoped_metadata_insert_sql(
					$safe_termmeta_original,
					$safe_termmeta_temp,
					$insert_cols,
					$select_cols
				);
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$affected = $wpdb->query( $sql );
				if ( false === $affected ) {
					return new WP_Error( 'scoped_termmeta_insert_failed', __( 'Failed inserting scoped termmeta rows.', 'admin-site-enhancements' ) );
				}
				$stats['termmeta_inserted'] = (int) $affected;
				break;
			}

			case 'cfv_delete': {
				$cfv_original = isset( $tables['asenha_cfgroup_values']['original_name'] ) ? (string) $tables['asenha_cfgroup_values']['original_name'] : '';
				if ( '' === $cfv_original ) {
					return new WP_Error( 'scoped_cfgroup_values_missing', __( 'Scoped asenha_cfgroup_values finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				$safe_cfv_original = '`' . str_replace( '`', '``', $cfv_original ) . '`';

				$sql = "DELETE FROM {$safe_cfv_original} WHERE post_id IN (SELECT ID FROM {$safe_posts_original} WHERE {$scope_sql})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! empty( $scope_args ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$affected = $wpdb->query( $wpdb->prepare( $sql, $scope_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
					$affected = $wpdb->query( $sql );
				}
				if ( false === $affected ) {
					return new WP_Error( 'scoped_cfgroup_values_delete_failed', __( 'Failed deleting scoped asenha_cfgroup_values rows.', 'admin-site-enhancements' ) );
				}
				$stats['cfgroup_values_deleted']        = (int) $affected;
				$stats['cfgroup_values_table_included'] = true;
				break;
			}

			case 'cfv_insert': {
				$cfv_temp          = isset( $tables['asenha_cfgroup_values']['temp_name'] ) ? (string) $tables['asenha_cfgroup_values']['temp_name'] : '';
				$cfv_original      = isset( $tables['asenha_cfgroup_values']['original_name'] ) ? (string) $tables['asenha_cfgroup_values']['original_name'] : '';
				$postmeta_temp     = isset( $tables['postmeta']['temp_name'] ) ? (string) $tables['postmeta']['temp_name'] : '';
				$postmeta_original = isset( $tables['postmeta']['original_name'] ) ? (string) $tables['postmeta']['original_name'] : '';
				if ( '' === $cfv_temp || '' === $cfv_original ) {
					return new WP_Error( 'scoped_cfgroup_values_missing', __( 'Scoped asenha_cfgroup_values finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				if ( '' === $postmeta_temp || '' === $postmeta_original ) {
					return new WP_Error( 'scoped_cfgroup_values_missing_postmeta', __( 'Scoped asenha_cfgroup_values finalize is missing postmeta table info.', 'admin-site-enhancements' ) );
				}

				$id_remap = $this->normalize_scoped_post_id_remap( isset( $state['scoped_post_id_remap'] ) ? (array) $state['scoped_post_id_remap'] : array() );
				$fk_expr  = $this->get_scoped_fk_id_sql_expression( $id_remap, 'src', 'post_id' );

				// Keep the posts scope inside a single-table subquery so bare
				// `ID` predicates never collide with the cfgroup value `src.id`.
				$inserted = $this->insert_scoped_cfgroup_value_rows(
					array(
						'cfv_temp'      => $cfv_temp,
						'cfv_original'  => $cfv_original,
						'meta_temp'     => $postmeta_temp,
						'meta_original' => $postmeta_original,
						'object_id_col' => 'post_id',
						'id_remap'      => $id_remap,
						'where_sql'     => "{$fk_expr} IN (SELECT ID FROM {$safe_posts_original} WHERE {$scope_for_insert_sql})",
						'where_args'    => $scope_for_insert_args,
						'error_code'    => 'scoped_cfgroup_values_insert_failed',
						'error_message' => __( 'Failed inserting scoped asenha_cfgroup_values rows.', 'admin-site-enhancements' ),
						'log_label'     => 'Scoped cfgroup_values INSERT failed',
					)
				);
				if ( is_wp_error( $inserted ) ) {
					return $inserted;
				}
				$stats['cfgroup_values_inserted'] = (int) $inserted;
				break;
			}

			case 'cfvt_delete': {
				$cfvt_original = isset( $tables['asenha_cfgroup_values_for_terms']['original_name'] ) ? (string) $tables['asenha_cfgroup_values_for_terms']['original_name'] : '';
				$ids           = isset( $state['scoped_term_ids'] ) ? (array) $state['scoped_term_ids'] : array();
				if ( '' === $cfvt_original || empty( $ids ) ) {
					return new WP_Error( 'scoped_cfgroup_values_for_terms_missing', __( 'Scoped asenha_cfgroup_values_for_terms finalize is missing inputs.', 'admin-site-enhancements' ) );
				}
				$safe_cfvt_original = '`' . str_replace( '`', '``', $cfvt_original ) . '`';

				$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
				$sql          = "DELETE FROM {$safe_cfvt_original} WHERE term_id IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$affected = $wpdb->query( $wpdb->prepare( $sql, $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				if ( false === $affected ) {
					return new WP_Error( 'scoped_cfgroup_values_for_terms_delete_failed', __( 'Failed deleting scoped asenha_cfgroup_values_for_terms rows.', 'admin-site-enhancements' ) );
				}
				$stats['cfgroup_values_for_terms_deleted']        = (int) $affected;
				$stats['cfgroup_values_for_terms_table_included'] = true;
				break;
			}

			case 'cfvt_insert': {
				$cfvt_temp         = isset( $tables['asenha_cfgroup_values_for_terms']['temp_name'] ) ? (string) $tables['asenha_cfgroup_values_for_terms']['temp_name'] : '';
				$cfvt_original     = isset( $tables['asenha_cfgroup_values_for_terms']['original_name'] ) ? (string) $tables['asenha_cfgroup_values_for_terms']['original_name'] : '';
				$termmeta_temp     = isset( $tables['termmeta']['temp_name'] ) ? (string) $tables['termmeta']['temp_name'] : '';
				$termmeta_original = isset( $tables['termmeta']['original_name'] ) ? (string) $tables['termmeta']['original_name'] : '';
				if ( '' === $cfvt_temp || '' === $cfvt_original ) {
					return new WP_Error( 'scoped_cfgroup_values_for_terms_missing', __( 'Scoped asenha_cfgroup_values_for_terms finalize is missing table info.', 'admin-site-enhancements' ) );
				}
				if ( '' === $termmeta_temp || '' === $termmeta_original ) {
					return new WP_Error( 'scoped_cfgroup_values_for_terms_missing_termmeta', __( 'Scoped asenha_cfgroup_values_for_terms finalize is missing termmeta table info.', 'admin-site-enhancements' ) );
				}

				$inserted = $this->insert_scoped_cfgroup_value_rows(
					array(
						'cfv_temp'      => $cfvt_temp,
						'cfv_original'  => $cfvt_original,
						'meta_temp'     => $termmeta_temp,
						'meta_original' => $termmeta_original,
						'object_id_col' => 'term_id',
						'id_remap'      => array(),
						'where_sql'     => '',
						'where_args'    => array(),
						'error_code'    => 'scoped_cfgroup_values_for_terms_insert_failed',
						'error_message' => __( 'Failed inserting scoped asenha_cfgroup_values_for_terms rows.', 'admin-site-enhancements' ),
						'log_label'     => 'Scoped cfgroup_values_for_terms INSERT failed',
					)
				);
				if ( is_wp_error( $inserted ) ) {
					return $inserted;
				}
				$stats['cfgroup_values_for_terms_inserted'] = (int) $inserted;
				break;
			}

			default:
				return new WP_Error( 'scoped_unknown_stage', __( 'Unknown scoped finalize stage.', 'admin-site-enhancements' ) );
		}

		$state['scoped_finalize_stats'] = $stats;
		return true;
	}

	/**
	 * Run a cleanup_temp step: DROP a handled scoped temp table and bump
	 * the tables_swapped counter (matches legacy tables_finalized counting
	 * where each handled temp contributed 1 to the finalize count).
	 *
	 * @param array  $state     Finalize state (by ref).
	 * @param string $temp_name Temp table name.
	 * @return true|WP_Error
	 */
	private function run_finalize_cleanup_temp( &$state, $temp_name ) {
		global $wpdb;

		if ( '' === $temp_name ) {
			return new WP_Error( 'scoped_temp_drop_missing', __( 'Missing temp table name for scoped cleanup.', 'admin-site-enhancements' ) );
		}

		$safe_temp = '`' . str_replace( '`', '``', $temp_name ) . '`';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$dropped = $wpdb->query( "DROP TABLE IF EXISTS {$safe_temp}" );
		if ( false === $dropped ) {
			return new WP_Error( 'scoped_temp_drop_failed', __( 'Failed cleaning up scoped temporary tables.', 'admin-site-enhancements' ) );
		}

		$state['tables_swapped'] = (int) $state['tables_swapped'] + 1;
		return true;
	}

	/**
	 * Run a swap step: DROP original table if it exists, RENAME the temp
	 * table to its original name, and bump tables_swapped. Mirrors the
	 * unscoped branch of the legacy finalize_temp_tables().
	 *
	 * @param array  $state          Finalize state (by ref).
	 * @param string $temp_name      Temp table name.
	 * @param string $original_name  Original table name.
	 * @return true|WP_Error
	 */
	private function run_finalize_swap( &$state, $temp_name, $original_name ) {
		global $wpdb;

		if ( '' === $temp_name || '' === $original_name ) {
			return new WP_Error( 'swap_missing_table_names', __( 'Missing table names for swap step.', 'admin-site-enhancements' ) );
		}

		$safe_temp     = '`' . str_replace( '`', '``', $temp_name ) . '`';
		$safe_original = '`' . str_replace( '`', '``', $original_name ) . '`';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$safe_original}" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$result = $wpdb->query( "RENAME TABLE {$safe_temp} TO {$safe_original}" );

		if ( false === $result ) {
			return new WP_Error( 'swap_failed', __( 'Failed renaming temporary table to original name.', 'admin-site-enhancements' ) );
		}

		$state['tables_swapped'] = (int) $state['tables_swapped'] + 1;
		return true;
	}

	/**
	 * Recalculate destination term_taxonomy.count after scoped posts/term writes.
	 *
	 * Merges IDs collected around term_relationships rewrite with resolver
	 * term_taxonomy IDs and the destination default category, then calls
	 * WordPress recount APIs. Best-effort: never fails the finalize.
	 *
	 * @param array $state Finalize state (by ref).
	 * @return true
	 */
	private function run_finalize_recount_terms( &$state ) {
		$ids = isset( $state['term_taxonomy_ids_to_recount'] ) ? (array) $state['term_taxonomy_ids_to_recount'] : array();
		$ids = $this->merge_term_taxonomy_ids_to_recount(
			$ids,
			isset( $state['scoped_term_taxonomy_ids'] ) ? $state['scoped_term_taxonomy_ids'] : array()
		);

		$default_category_tt_id = $this->get_default_category_term_taxonomy_id();
		if ( $default_category_tt_id > 0 ) {
			$ids = $this->merge_term_taxonomy_ids_to_recount( $ids, array( $default_category_tt_id ) );
		}

		$refreshed = $this->refresh_scoped_term_counts( $ids );

		if ( ! isset( $state['scoped_finalize_stats'] ) || ! is_array( $state['scoped_finalize_stats'] ) ) {
			$state['scoped_finalize_stats'] = array();
		}
		$state['scoped_finalize_stats']['term_counts_refreshed'] = (int) $refreshed;
		$state['term_taxonomy_ids_to_recount']                   = $ids;

		return true;
	}

	/**
	 * Run the final restore step: write back preserved options, restore
	 * destination Freemius options, flush caches, log completion, and
	 * delete the finalize-state transient so the plan cannot be re-run.
	 *
	 * @param array $state Finalize state (by ref).
	 * @return true|WP_Error
	 */
	private function run_finalize_restore( &$state ) {
		global $wpdb;

		$preserved_values = isset( $state['preserved_values'] ) ? (array) $state['preserved_values'] : array();
		if ( ! empty( $preserved_values ) ) {
			$options_table      = $wpdb->prefix . 'options';
			$safe_options_table = '`' . str_replace( '`', '``', $options_table ) . '`';

			foreach ( $preserved_values as $option_name => $option_value ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$exists = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$safe_options_table} WHERE option_name = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$option_name
					)
				);

				if ( $exists ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$options_table,
						array( 'option_value' => $option_value ),
						array( 'option_name' => $option_name ),
						array( '%s' ),
						array( '%s' )
					);
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->insert(
						$options_table,
						array(
							'option_name'  => $option_name,
							'option_value' => $option_value,
							'autoload'     => 'yes',
						),
						array( '%s', '%s', '%s' )
					);
				}
			}
		}

		$freemius_options = isset( $state['freemius_options'] ) ? (array) $state['freemius_options'] : array();
		$this->restore_freemius_options( $freemius_options );

		wp_cache_flush();

		$this->logger->log( 'sync', 'info', __( 'Database tables finalized', 'admin-site-enhancements' ), array(
			'tables_swapped'        => (int) $state['tables_swapped'],
			'options_preserved'     => array_keys( $preserved_values ),
			'freemius_preserved'    => count( $freemius_options ),
			'scoped_finalize_mode'  => isset( $state['post_types_filter_mode'] ) ? (string) $state['post_types_filter_mode'] : 'all',
			'scoped_finalize_stats' => isset( $state['scoped_finalize_stats'] ) ? (array) $state['scoped_finalize_stats'] : array(),
			'finalize_id'           => isset( $state['finalize_id'] ) ? (string) $state['finalize_id'] : '',
			'finalize_mode'         => 'chunked',
		) );

		if ( isset( $state['finalize_id'] ) && '' !== $state['finalize_id'] ) {
			delete_transient( self::FINALIZE_STATE_TRANSIENT_PREFIX . $state['finalize_id'] );
		}

		return true;
	}

	/**
	 * Persist finalize state to a transient keyed by finalize_id.
	 *
	 * @param string $finalize_id Finalize id.
	 * @param array  $state       State payload.
	 * @return void
	 */
	private function save_finalize_state( $finalize_id, $state ) {
		$finalize_id = preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $finalize_id );
		if ( '' === $finalize_id ) {
			return;
		}
		set_transient( self::FINALIZE_STATE_TRANSIENT_PREFIX . $finalize_id, $state, self::FINALIZE_STATE_TTL );
	}

	/**
	 * Load finalize state from its transient.
	 *
	 * @param string $finalize_id Finalize id.
	 * @return array|WP_Error
	 */
	private function load_finalize_state( $finalize_id ) {
		$finalize_id = preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $finalize_id );
		if ( '' === $finalize_id ) {
			return new WP_Error( 'invalid_finalize_id', __( 'Invalid finalize id.', 'admin-site-enhancements' ) );
		}

		$state = get_transient( self::FINALIZE_STATE_TRANSIENT_PREFIX . $finalize_id );
		if ( ! is_array( $state ) ) {
			return new WP_Error( 'finalize_state_not_found', __( 'Finalize state not found or expired.', 'admin-site-enhancements' ) );
		}

		return $state;
	}

	/**
	 * Delete every active finalize-state transient. Called from the rollback
	 * paths so a cancelled/failed finalize does not leave stale state
	 * behind and confuse a subsequent sync attempt.
	 *
	 * @return int Number of state transients removed.
	 */
	public function purge_finalize_state_transients() {
		global $wpdb;

		$like_prefix = '_transient_' . self::FINALIZE_STATE_TRANSIENT_PREFIX;
		$timeout_like_prefix = '_transient_timeout_' . self::FINALIZE_STATE_TRANSIENT_PREFIX;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$option_rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( $like_prefix ) . '%',
				$wpdb->esc_like( $timeout_like_prefix ) . '%'
			)
		);

		$removed = 0;
		if ( is_array( $option_rows ) ) {
			foreach ( $option_rows as $option_name ) {
				$option_name = (string) $option_name;
				$transient_name = '';
				if ( 0 === strpos( $option_name, $timeout_like_prefix ) ) {
					$transient_name = substr( $option_name, strlen( $timeout_like_prefix ) );
				} elseif ( 0 === strpos( $option_name, $like_prefix ) ) {
					$transient_name = substr( $option_name, strlen( $like_prefix ) );
				}
				if ( '' === $transient_name ) {
					continue;
				}
				if ( delete_transient( self::FINALIZE_STATE_TRANSIENT_PREFIX . $transient_name ) ) {
					$removed++;
				}
			}
		}

		return $removed;
	}

	/**
	 * Build the default scoped-finalize stats array shape used by the plan.
	 *
	 * @param string $post_types_filter_mode Normalized filter mode.
	 * @param array  $selected_post_types    Normalized selected post type slugs.
	 * @return array
	 */
	private function default_scoped_finalize_stats( $post_types_filter_mode, $selected_post_types ) {
		return array(
			'posts_deleted'                           => 0,
			'posts_inserted'                          => 0,
			'postmeta_deleted'                        => 0,
			'postmeta_inserted'                       => 0,
			'postmeta_table_included'                 => false,
			'comments_deleted'                        => 0,
			'comments_inserted'                       => 0,
			'comments_table_included'                 => false,
			'term_relationships_deleted'              => 0,
			'term_relationships_inserted'             => 0,
			'term_relationships_table_included'       => false,
			'term_taxonomy_deleted'                   => 0,
			'term_taxonomy_inserted'                  => 0,
			'term_taxonomy_table_included'            => false,
			'terms_deleted'                           => 0,
			'terms_inserted'                          => 0,
			'terms_table_included'                    => false,
			'termmeta_deleted'                        => 0,
			'termmeta_inserted'                       => 0,
			'termmeta_table_included'                 => false,
			'cfgroup_values_deleted'                  => 0,
			'cfgroup_values_inserted'                 => 0,
			'cfgroup_values_table_included'           => false,
			'cfgroup_values_for_terms_deleted'        => 0,
			'cfgroup_values_for_terms_inserted'       => 0,
			'cfgroup_values_for_terms_table_included' => false,
			'post_type_filter_mode'                   => $post_types_filter_mode,
			'selected_post_types'                     => $selected_post_types,
			'posts_remapped'                          => 0,
			'term_counts_refreshed'                   => 0,
		);
	}

	/**
	 * Normalizes scoped post ID remap (old_id => new_id) for JSON state round-trips.
	 *
	 * @param array $remap Remap as stored in transient state.
	 * @return array<int,int>
	 */
	private function normalize_scoped_post_id_remap( $remap ) {
		$out = array();
		foreach ( (array) $remap as $o => $n ) {
			$oi = (int) $o;
			$ni = (int) $n;
			if ( $oi > 0 && $ni > 0 ) {
				$out[ $oi ] = $ni;
			}
		}
		return $out;
	}

	/**
	 * Find source (temp) post IDs whose target row reuses the same ID with a
	 * different post_type, so a straight INSERT would either skip the row
	 * (LEFT JOIN) or be impossible (PRIMARY KEY on ID). These must be
	 * inserted under new auto-increment IDs and dependent rows re-keyed.
	 *
	 * When the same `post_type`+`ID` already exists on the target, the legacy
	 * bulk INSERT still skips the row unless the row is an ASE definition whose
	 * stable identity differs. CCT and custom-taxonomy definitions use their
	 * postmeta keys, while CFG definitions use `post_name`; those collisions
	 * are remapped so an unrelated destination definition is not silently
	 * retained. GUID, post_name collisions outside CFG definitions, and
	 * hard-coded `?p=old` links in post content or serialized meta are not
	 * rewritten here; hierarchy via `post_parent` among remapped posts is
	 * adjusted after insert.
	 *
	 * @param string $posts_temp_name     Source posts temp table name.
	 * @param string $posts_original_name Target posts table name.
	 * @param string $post_types_filter_mode Post type filter mode.
	 * @param array  $selected_post_types Selected type slugs.
	 * @param int[]  $scoped_attachment_ids Optional attachment IDs.
	 * @param array  $asenha_cpt_defs_scope CPT definitions scope.
	 * @param array  $asenha_ctax_defs_scope Custom taxonomy definitions scope.
	 * @param array  $asenha_cfgroup_defs_scope CFGroup definitions scope.
	 * @return int[]|WP_Error
	 */
	private function get_scoped_post_type_mismatch_remap_source_ids( $posts_temp_name, $posts_original_name, $post_types_filter_mode, $selected_post_types, $scoped_attachment_ids, $asenha_cpt_defs_scope, $asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope, $provider_scope = array() ) {
		global $wpdb;

		$src_scope = $this->build_post_type_scope_sql(
			$post_types_filter_mode,
			$selected_post_types,
			$posts_temp_name,
			$scoped_attachment_ids,
			$asenha_cpt_defs_scope,
			$asenha_ctax_defs_scope,
				$asenha_cfgroup_defs_scope,
				$provider_scope
		);
		if ( is_wp_error( $src_scope ) ) {
			return $src_scope;
		}
		$cond  = isset( $src_scope['condition_sql'] ) ? (string) $src_scope['condition_sql'] : '';
		$args  = isset( $src_scope['args'] ) ? (array) $src_scope['args'] : array();
		if ( '' === $cond ) {
			return array();
		}

		$safe_temp     = '`' . str_replace( '`', '``', $posts_temp_name ) . '`';
		$safe_original = '`' . str_replace( '`', '``', $posts_original_name ) . '`';
		$src_post_type  = $this->get_collation_neutral_text_expression( 'src.post_type' );
		$dest_post_type = $this->get_collation_neutral_text_expression( 'dest.post_type' );

		// Source rows in scope: subquery is single-table so unqualified
		// `post_type` / `ID` in the scope clause bind to t.
		$inner_sub = "SELECT t.ID FROM {$safe_temp} t WHERE ({$cond})";
		$sql       = "SELECT src.ID
			FROM {$safe_temp} src
			INNER JOIN {$safe_original} dest ON dest.ID = src.ID
			WHERE src.ID IN ({$inner_sub})
			AND {$dest_post_type} <> {$src_post_type}";

		if ( ! empty( $args ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = $wpdb->get_col( $wpdb->prepare( $sql, $args ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$ids = $wpdb->get_col( $sql );
		}
		if ( '' !== (string) $wpdb->last_error ) {
			$this->logger->log( 'sync', 'error', 'Scoped post ID remap query failed', array(
				'mysql_error' => sanitize_text_field( (string) $wpdb->last_error ),
				'phase'       => 'post_type_mismatch',
			) );
			return new WP_Error(
				'scoped_remap_id_query_failed',
				__( 'Failed resolving scoped post ID remap candidates.', 'admin-site-enhancements' ),
				array( 'phase' => 'post_type_mismatch' )
			);
		}
		if ( ! is_array( $ids ) ) {
			return new WP_Error( 'scoped_remap_id_query_failed', __( 'Failed resolving scoped post ID remap candidates.', 'admin-site-enhancements' ) );
		}

		$ids = $this->normalize_positive_id_list( $ids );

		// Stable ASE definition identities must win over an unrelated
		// destination row that happens to reuse the same numeric post ID.
		// Without this second query, the normal LEFT JOIN in the posts INSERT
		// would skip the source definition because both rows have the same
		// post_type even though their CCT/CTAX/CFG identities differ.
		$src_post_name  = $this->get_collation_neutral_text_expression( "COALESCE(src.post_name, '')" );
		$dest_post_name = $this->get_collation_neutral_text_expression( "COALESCE(dest.post_name, '')" );
		$stable_identity_conditions = array(
			"({$src_post_type} = 'asenha_cfgroup' AND {$src_post_name} <> {$dest_post_name})",
		);
		$normalized_provider_scope = $this->normalize_provider_scope( $provider_scope );
		foreach ( array_keys( isset( $normalized_provider_scope['definition_post_types'] ) ? $normalized_provider_scope['definition_post_types'] : array() ) as $definition_type ) {
			$definition_type = sanitize_key( $definition_type );
			if ( '' === $definition_type ) {
				continue;
			}
			$stable_identity_conditions[] = "({$src_post_type} = '{$definition_type}' AND {$src_post_name} <> {$dest_post_name})";
		}
		$stable_joins               = '';
		$temp_postmeta_name         = $this->get_related_postmeta_table_name( $posts_temp_name );
		$original_postmeta_name     = $this->get_related_postmeta_table_name( $posts_original_name );
		$has_temp_postmeta = $this->table_exists( $temp_postmeta_name );
		if ( '' !== (string) $wpdb->last_error ) {
			$this->logger->log( 'sync', 'error', 'Scoped source postmeta table check failed', array(
				'mysql_error' => sanitize_text_field( (string) $wpdb->last_error ),
				'phase'       => 'postmeta_table_check',
				'table'       => sanitize_text_field( $temp_postmeta_name ),
			) );
			return new WP_Error(
				'scoped_remap_table_check_failed',
				__( 'Failed checking the scoped postmeta tables.', 'admin-site-enhancements' ),
				array( 'phase' => 'postmeta_table_check' )
			);
		}
		$has_original_postmeta = $this->table_exists( $original_postmeta_name );
		if ( '' !== (string) $wpdb->last_error ) {
			$this->logger->log( 'sync', 'error', 'Scoped destination postmeta table check failed', array(
				'mysql_error' => sanitize_text_field( (string) $wpdb->last_error ),
				'phase'       => 'postmeta_table_check',
				'table'       => sanitize_text_field( $original_postmeta_name ),
			) );
			return new WP_Error(
				'scoped_remap_table_check_failed',
				__( 'Failed checking the scoped postmeta tables.', 'admin-site-enhancements' ),
				array( 'phase' => 'postmeta_table_check' )
			);
		}
		if ( $has_temp_postmeta && $has_original_postmeta ) {
			$safe_temp_postmeta     = '`' . str_replace( '`', '``', $temp_postmeta_name ) . '`';
			$safe_original_postmeta = '`' . str_replace( '`', '``', $original_postmeta_name ) . '`';
			$src_cpt_meta_value   = $this->get_collation_neutral_text_expression( "COALESCE(src_cpt_meta.meta_value, '')" );
			$dest_cpt_meta_value  = $this->get_collation_neutral_text_expression( "COALESCE(dest_cpt_meta.meta_value, '')" );
			$src_ctax_meta_value  = $this->get_collation_neutral_text_expression( "COALESCE(src_ctax_meta.meta_value, '')" );
			$dest_ctax_meta_value = $this->get_collation_neutral_text_expression( "COALESCE(dest_ctax_meta.meta_value, '')" );
			$stable_identity_conditions[] = "({$src_post_type} = 'asenha_cpt' AND {$src_cpt_meta_value} <> {$dest_cpt_meta_value})";
			$stable_identity_conditions[] = "({$src_post_type} = 'asenha_ctax' AND {$src_ctax_meta_value} <> {$dest_ctax_meta_value})";
			$stable_joins = "LEFT JOIN {$safe_temp_postmeta} src_cpt_meta
				ON src_cpt_meta.post_id = src.ID AND src_cpt_meta.meta_key = 'cpt_key'
			LEFT JOIN {$safe_temp_postmeta} src_ctax_meta
				ON src_ctax_meta.post_id = src.ID AND src_ctax_meta.meta_key = 'ctax_key'
			LEFT JOIN {$safe_original_postmeta} dest_cpt_meta
				ON dest_cpt_meta.post_id = dest.ID AND dest_cpt_meta.meta_key = 'cpt_key'
			LEFT JOIN {$safe_original_postmeta} dest_ctax_meta
				ON dest_ctax_meta.post_id = dest.ID AND dest_ctax_meta.meta_key = 'ctax_key'";
		}

		$stable_sql = "SELECT src.ID
			FROM {$safe_temp} src
			INNER JOIN {$safe_original} dest ON dest.ID = src.ID
			{$stable_joins}
			WHERE src.ID IN ({$inner_sub})
			AND (" . implode( ' OR ', $stable_identity_conditions ) . ')';

		// The table names are interpolated only after being derived from
		// validated posts-table names; placeholders remain exclusively for
		// the source-scope predicate.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stable_ids = empty( $args )
			? $wpdb->get_col( $stable_sql )
			: $wpdb->get_col( $wpdb->prepare( $stable_sql, $args ) );
		if ( '' !== (string) $wpdb->last_error ) {
			$this->logger->log( 'sync', 'error', 'Scoped ASE definition identity query failed', array(
				'mysql_error' => sanitize_text_field( (string) $wpdb->last_error ),
				'phase'       => 'stable_identity',
			) );
			return new WP_Error(
				'scoped_stable_identity_query_failed',
				__( 'Failed resolving scoped ASE definition identity collisions.', 'admin-site-enhancements' ),
				array( 'phase' => 'stable_identity' )
			);
		}
		if ( ! is_array( $stable_ids ) ) {
			return new WP_Error( 'scoped_stable_identity_query_failed', __( 'Failed resolving scoped ASE definition identity collisions.', 'admin-site-enhancements' ) );
		}
		$ids = array_merge( $ids, $this->normalize_positive_id_list( $stable_ids ) );
		$ids = array_values( array_unique( $ids ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Source IDs that still exist on the destination after the delete stage.
	 *
	 * Keep mode uses this so a source revision whose ID is held by a kept
	 * destination revision is remapped instead of skipped. Matching content
	 * IDs are already deleted, so they are not returned.
	 *
	 * @param string $posts_temp_name             Source temp posts table.
	 * @param string $posts_original_name         Destination posts table.
	 * @param string $post_types_filter_mode      Post type filter mode.
	 * @param array  $selected_post_types         Selected post type slugs.
	 * @param int[]  $scoped_attachment_ids       Attachment IDs in scope.
	 * @param array  $asenha_cpt_defs_scope       ASE CPT definitions scope.
	 * @param array  $asenha_ctax_defs_scope      ASE taxonomy definitions scope.
	 * @param array  $asenha_cfgroup_defs_scope   ASE field group definitions scope.
	 * @param array  $provider_scope              Provider scope.
	 * @return int[]|WP_Error
	 */
	private function get_scoped_source_ids_still_on_destination( $posts_temp_name, $posts_original_name, $post_types_filter_mode, $selected_post_types, $scoped_attachment_ids, $asenha_cpt_defs_scope, $asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope, $provider_scope = array() ) {
		global $wpdb;

		$src_scope = $this->build_post_type_scope_sql(
			$post_types_filter_mode,
			$selected_post_types,
			$posts_temp_name,
			$scoped_attachment_ids,
			$asenha_cpt_defs_scope,
			$asenha_ctax_defs_scope,
			$asenha_cfgroup_defs_scope,
			$provider_scope
		);
		if ( is_wp_error( $src_scope ) ) {
			return $src_scope;
		}
		$cond = isset( $src_scope['condition_sql'] ) ? (string) $src_scope['condition_sql'] : '';
		$args = isset( $src_scope['args'] ) ? (array) $src_scope['args'] : array();
		if ( '' === $cond ) {
			return array();
		}

		$safe_temp     = '`' . str_replace( '`', '``', sanitize_text_field( (string) $posts_temp_name ) ) . '`';
		$safe_original = '`' . str_replace( '`', '``', sanitize_text_field( (string) $posts_original_name ) ) . '`';
		$inner_sub     = "SELECT t.ID FROM {$safe_temp} t WHERE ({$cond})";
		$sql           = "SELECT src.ID
			FROM {$safe_temp} src
			INNER JOIN {$safe_original} dest ON dest.ID = src.ID
			WHERE src.ID IN ({$inner_sub})
			ORDER BY src.ID ASC";

		if ( ! empty( $args ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = $wpdb->get_col( $wpdb->prepare( $sql, $args ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$ids = $wpdb->get_col( $sql );
		}
		if ( '' !== (string) $wpdb->last_error || ! is_array( $ids ) ) {
			$this->logger->log( 'sync', 'error', 'Scoped kept-destination ID collision query failed', array(
				'mysql_error' => sanitize_text_field( (string) $wpdb->last_error ),
			) );
			return new WP_Error(
				'scoped_kept_destination_collision_failed',
				__( 'Failed resolving source posts whose IDs are still used on the destination.', 'admin-site-enhancements' )
			);
		}

		$ids = $this->normalize_positive_id_list( $ids );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Add keep-mode ID collisions to the remap candidate list.
	 *
	 * @param int[]  $candidate_ids               IDs already selected for remap.
	 * @param string $posts_temp_name             Source temp posts table.
	 * @param string $posts_original_name         Destination posts table.
	 * @param string $post_types_filter_mode      Post type filter mode.
	 * @param array  $selected_post_types         Selected post type slugs.
	 * @param int[]  $scoped_attachment_ids       Attachment IDs in scope.
	 * @param array  $asenha_cpt_defs_scope       ASE CPT definitions scope.
	 * @param array  $asenha_ctax_defs_scope      ASE taxonomy definitions scope.
	 * @param array  $asenha_cfgroup_defs_scope   ASE field group definitions scope.
	 * @param array  $provider_scope              Provider scope.
	 * @return int[]|WP_Error
	 */
	private function append_kept_destination_remap_ids( array $candidate_ids, $posts_temp_name, $posts_original_name, $post_types_filter_mode, $selected_post_types, $scoped_attachment_ids, $asenha_cpt_defs_scope, $asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope, $provider_scope = array() ) {
		if ( 'keep' !== $this->get_posts_destination_mode() ) {
			return $candidate_ids;
		}

		$occupied_ids = $this->get_scoped_source_ids_still_on_destination(
			$posts_temp_name,
			$posts_original_name,
			$post_types_filter_mode,
			$selected_post_types,
			$scoped_attachment_ids,
			$asenha_cpt_defs_scope,
			$asenha_ctax_defs_scope,
			$asenha_cfgroup_defs_scope,
			$provider_scope
		);
		if ( is_wp_error( $occupied_ids ) ) {
			return $occupied_ids;
		}

		$merged = $this->normalize_positive_id_list( array_merge( $candidate_ids, (array) $occupied_ids ) );
		sort( $merged, SORT_NUMERIC );
		return $merged;
	}

	/**
	 * Insert remapped posts (omit ID; fix post_parent after) and return old=>new.
	 *
	 * @param string   $posts_temp_name     Source temp table.
	 * @param string   $posts_original_name Target posts table.
	 * @param int[]    $old_ids            IDs requiring remap.
	 * @param string[] $posts_common_cols  Common column names (from get_common_columns_for_tables), includes ID.
	 * @return array<int,int>|WP_Error
	 */
	private function insert_scoped_remapped_post_rows( $posts_temp_name, $posts_original_name, array $old_ids, array $posts_common_cols ) {
		global $wpdb;

		if ( empty( $old_ids ) ) {
			return array();
		}

		$insert_cols = array();
		foreach ( (array) $posts_common_cols as $col ) {
			if ( 'ID' !== $col ) {
				$insert_cols[] = $col;
			}
		}
		if ( empty( $insert_cols ) ) {
			return new WP_Error( 'scoped_remap_no_insert_cols', __( 'No columns to insert for scoped remapped posts.', 'admin-site-enhancements' ) );
		}

		$safe_temp     = '`' . str_replace( '`', '``', $posts_temp_name ) . '`';
		$safe_original = '`' . str_replace( '`', '``', $posts_original_name ) . '`';
		$insert_list   = $this->quote_column_list( $insert_cols );
		$remap         = array();

		foreach ( $old_ids as $old_id ) {
			$old_id = (int) $old_id;
			if ( $old_id < 1 ) {
				continue;
			}
			$sel_parts = array();
			foreach ( $insert_cols as $col ) {
				if ( 'post_parent' === $col ) {
					$sel_parts[] = '0';
					continue;
				}
				$safe_c    = str_replace( '`', '``', $col );
				$sel_parts[] = 'src.`' . $safe_c . '`';
			}
			$sel_list = implode( ', ', $sel_parts );
			$sql      = "INSERT INTO {$safe_original} ({$insert_list}) SELECT {$sel_list} FROM {$safe_temp} src WHERE src.ID = %d";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ok = $wpdb->query( $wpdb->prepare( $sql, $old_id ) );
			if ( false === $ok ) {
				$this->logger->log( 'sync', 'error', 'Scoped remapped post INSERT failed', array(
					'mysql_error' => (string) $wpdb->last_error,
					'old_id'      => $old_id,
				) );
				return new WP_Error( 'scoped_remap_post_insert_failed', __( 'Failed inserting a scoped remapped post row.', 'admin-site-enhancements' ) );
			}
			$new_id = (int) $wpdb->insert_id;
			if ( $new_id < 1 ) {
				return new WP_Error( 'scoped_remap_no_insert_id', __( 'Remapped post insert did not return a new post ID.', 'admin-site-enhancements' ) );
			}
			$remap[ $old_id ] = $new_id;
		}

		$parent_result = $this->refresh_remapped_post_parents( $posts_temp_name, $posts_original_name, $remap );
		if ( is_wp_error( $parent_result ) ) {
			return $parent_result;
		}

		$this->logger->log( 'sync', 'info', 'Scoped post ID remap applied', array( 'remap' => $remap ) );
		return $remap;
	}

	/**
	 * Insert colliding source posts under new IDs, then repeat for any
	 * in-scope source row whose ID was taken by one of those new IDs.
	 *
	 * A remapped field group can land on the source ID of an attachment that
	 * was not in the original collision set. The bulk insert skips that
	 * attachment (`dest.ID IS NULL`), so it has to be remapped before then.
	 *
	 * @param string   $posts_temp_name     Source temp posts table.
	 * @param string   $posts_original_name Target posts table.
	 * @param int[]    $initial_old_ids     Source IDs that already collide.
	 * @param string[] $posts_common_cols   Common posts columns, including ID.
	 * @param string   $scope_condition_sql Scope predicate for unqualified columns on alias `t`.
	 * @param array    $scope_args          Placeholder values for $scope_condition_sql.
	 * @return array<int,int>|WP_Error Old source ID to new destination ID.
	 */
	private function insert_scoped_remapped_posts_with_cascade( $posts_temp_name, $posts_original_name, array $initial_old_ids, array $posts_common_cols, $scope_condition_sql, array $scope_args ) {
		$remap   = array();
		$pending = $this->normalize_positive_id_list( $initial_old_ids );
		$passes  = 0;

		while ( ! empty( $pending ) ) {
			$passes++;
			if ( $passes > 25 ) {
				return new WP_Error(
					'scoped_remap_cascade_limit',
					__( 'Scoped post ID remapping did not settle before the safety limit.', 'admin-site-enhancements' )
				);
			}

			$batch = $this->insert_scoped_remapped_post_rows( $posts_temp_name, $posts_original_name, $pending, $posts_common_cols );
			if ( is_wp_error( $batch ) ) {
				return $batch;
			}

			$batch = $this->normalize_scoped_post_id_remap( $batch );
			foreach ( $batch as $old_id => $new_id ) {
				$remap[ $old_id ] = $new_id;
			}

			$pending = $this->get_scoped_source_ids_stolen_by_new_ids(
				$posts_temp_name,
				$scope_condition_sql,
				$scope_args,
				array_values( $batch ),
				array_keys( $remap )
			);
			if ( is_wp_error( $pending ) ) {
				return $pending;
			}
		}

		if ( ! empty( $remap ) ) {
			$parent_result = $this->refresh_remapped_post_parents( $posts_temp_name, $posts_original_name, $remap );
			if ( is_wp_error( $parent_result ) ) {
				return $parent_result;
			}
		}

		return $remap;
	}

	/**
	 * Resolve post ID collisions after scoped posts have been deleted, then
	 * cascade when a new autoincrement ID matches a source row still waiting
	 * to be inserted.
	 *
	 * @param array    $state              Finalize state. Filter inputs must already reflect the post-delete destination.
	 * @param string   $posts_temp         Source temp posts table.
	 * @param string   $posts_original     Target posts table.
	 * @param string[] $posts_common_cols  Common posts columns.
	 * @return array<int,int>|WP_Error
	 */
	private function build_scoped_post_id_remap_for_insert( array $state, $posts_temp, $posts_original, array $posts_common_cols ) {
		if ( isset( $state['posts_destination_mode'] ) ) {
			$this->set_posts_destination_mode( $state['posts_destination_mode'] );
		}
		if ( isset( $state['posts_destination_author_id'] ) ) {
			$this->set_posts_destination_author_id( $state['posts_destination_author_id'] );
		}
		$filter_mode     = isset( $state['post_types_filter_mode'] ) ? $state['post_types_filter_mode'] : 'selected';
		$selected        = isset( $state['selected_post_types'] ) ? (array) $state['selected_post_types'] : array();
		$attachment_ids  = isset( $state['scoped_attachment_ids'] ) ? (array) $state['scoped_attachment_ids'] : array();
		$cpt_defs        = isset( $state['asenha_cpt_defs_scope'] ) ? (array) $state['asenha_cpt_defs_scope'] : array();
		$ctax_defs       = isset( $state['asenha_ctax_defs_scope'] ) ? (array) $state['asenha_ctax_defs_scope'] : array();
		$cfgroup_defs    = isset( $state['asenha_cfgroup_defs_scope'] ) ? (array) $state['asenha_cfgroup_defs_scope'] : array();
		$provider_scope  = isset( $state['provider_scope'] ) ? (array) $state['provider_scope'] : array();

		$candidates = $this->get_scoped_post_type_mismatch_remap_source_ids(
			$posts_temp,
			$posts_original,
			$filter_mode,
			$selected,
			$attachment_ids,
			$cpt_defs,
			$ctax_defs,
			$cfgroup_defs,
			$provider_scope
		);
		if ( is_wp_error( $candidates ) ) {
			return $candidates;
		}
		$candidates = $this->append_kept_destination_remap_ids(
			(array) $candidates,
			$posts_temp,
			$posts_original,
			$filter_mode,
			$selected,
			$attachment_ids,
			$cpt_defs,
			$ctax_defs,
			$cfgroup_defs,
			$provider_scope
		);
		if ( is_wp_error( $candidates ) ) {
			return $candidates;
		}

		$temp_scope = $this->build_post_type_scope_sql(
			$filter_mode,
			$selected,
			$posts_temp,
			$attachment_ids,
			$cpt_defs,
			$ctax_defs,
			$cfgroup_defs,
			$provider_scope
		);
		if ( is_wp_error( $temp_scope ) ) {
			return $temp_scope;
		}

		return $this->insert_scoped_remapped_posts_with_cascade(
			$posts_temp,
			$posts_original,
			(array) $candidates,
			$posts_common_cols,
			isset( $temp_scope['condition_sql'] ) ? (string) $temp_scope['condition_sql'] : '',
			isset( $temp_scope['args'] ) ? (array) $temp_scope['args'] : array()
		);
	}

	/**
	 * Find in-scope source IDs that match IDs just allocated to remapped rows.
	 *
	 * @param string $posts_temp_name     Source temp posts table.
	 * @param string $scope_condition_sql Scope predicate for alias `t`, or empty for every temp row.
	 * @param array  $scope_args          Placeholder values for the scope predicate.
	 * @param int[]  $new_ids             Destination IDs allocated by the latest remap batch.
	 * @param int[]  $exclude_source_ids  Source IDs already remapped.
	 * @return int[]|WP_Error
	 */
	private function get_scoped_source_ids_stolen_by_new_ids( $posts_temp_name, $scope_condition_sql, array $scope_args, array $new_ids, array $exclude_source_ids ) {
		global $wpdb;

		$new_ids            = $this->normalize_positive_id_list( $new_ids );
		$exclude_source_ids = $this->normalize_positive_id_list( $exclude_source_ids );
		if ( empty( $new_ids ) ) {
			return array();
		}

		$safe_temp = '`' . str_replace( '`', '``', sanitize_text_field( (string) $posts_temp_name ) ) . '`';
		$new_ph    = implode( ', ', array_fill( 0, count( $new_ids ), '%d' ) );
		$args      = $new_ids;
		$exclude_sql = '';
		if ( ! empty( $exclude_source_ids ) ) {
			$exclude_ph  = implode( ', ', array_fill( 0, count( $exclude_source_ids ), '%d' ) );
			$exclude_sql = " AND src.ID NOT IN ({$exclude_ph})";
			$args        = array_merge( $args, $exclude_source_ids );
		}

		$scope_sql           = '';
		$scope_condition_sql = (string) $scope_condition_sql;
		if ( '' !== $scope_condition_sql ) {
			$scope_sql = " AND src.ID IN (SELECT t.ID FROM {$safe_temp} t WHERE ({$scope_condition_sql}))";
			$args      = array_merge( $args, $scope_args );
		}

		$sql = "SELECT src.ID FROM {$safe_temp} src WHERE src.ID IN ({$new_ph}){$exclude_sql}{$scope_sql} ORDER BY src.ID ASC";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $args ) );
		if ( '' !== (string) $wpdb->last_error ) {
			$this->logger->log( 'sync', 'error', 'Scoped stolen post ID query failed', array(
				'mysql_error' => sanitize_text_field( (string) $wpdb->last_error ),
			) );
			return new WP_Error(
				'scoped_stolen_id_query_failed',
				__( 'Failed resolving source posts whose IDs were taken by remapped rows.', 'admin-site-enhancements' )
			);
		}
		if ( ! is_array( $ids ) ) {
			return new WP_Error(
				'scoped_stolen_id_query_failed',
				__( 'Failed resolving source posts whose IDs were taken by remapped rows.', 'admin-site-enhancements' )
			);
		}

		$ids = $this->normalize_positive_id_list( $ids );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Point remapped posts at the remapped parent when that parent moved too.
	 *
	 * @param string         $posts_temp_name     Source temp posts table.
	 * @param string         $posts_original_name Target posts table.
	 * @param array<int,int> $remap               Old source ID to new destination ID.
	 * @return true|WP_Error
	 */
	private function refresh_remapped_post_parents( $posts_temp_name, $posts_original_name, array $remap ) {
		global $wpdb;

		$remap = $this->normalize_scoped_post_id_remap( $remap );
		if ( empty( $remap ) ) {
			return true;
		}

		$safe_temp = '`' . str_replace( '`', '``', sanitize_text_field( (string) $posts_temp_name ) ) . '`';
		foreach ( $remap as $old_id => $new_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$parent = $wpdb->get_var( $wpdb->prepare( "SELECT `post_parent` FROM {$safe_temp} WHERE ID = %d", (int) $old_id ) );
			if ( '' !== (string) $wpdb->last_error ) {
				$this->logger->log( 'sync', 'error', 'Scoped remapped post parent lookup failed', array(
					'mysql_error' => sanitize_text_field( (string) $wpdb->last_error ),
					'old_id'      => (int) $old_id,
				) );
				return new WP_Error(
					'scoped_remap_parent_lookup_failed',
					__( 'Failed reading the source parent of a remapped post.', 'admin-site-enhancements' )
				);
			}

			$parent     = (int) $parent;
			$new_parent = 0;
			if ( $parent > 0 ) {
				$new_parent = isset( $remap[ $parent ] ) ? (int) $remap[ $parent ] : $parent;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->update(
				$posts_original_name,
				array( 'post_parent' => $new_parent ),
				array( 'ID' => (int) $new_id ),
				array( '%d' ),
				array( '%d' )
			);
			if ( false === $updated ) {
				$this->logger->log( 'sync', 'error', 'Scoped remapped post parent update failed', array(
					'mysql_error' => sanitize_text_field( (string) $wpdb->last_error ),
					'new_id'      => (int) $new_id,
				) );
				return new WP_Error(
					'scoped_remap_parent_update_failed',
					__( 'Failed updating the parent of a remapped post.', 'admin-site-enhancements' )
				);
			}
		}

		return true;
	}

	/**
	 * LEFT JOIN of old_id => new_id pairs for use in dependent-table INSERTs.
	 *
	 * @param array<int,int> $remap old_id => new_id.
	 * @param string         $src_alias Source table alias.
	 * @param string         $id_column Column on source holding the old post ID.
	 * @return array{sql:string,args:array<int,mixed>}|null Null when $remap is empty.
	 */
	private function get_scoped_post_id_remap_left_join( array $remap, $src_alias, $id_column ) {
		$remap = $this->normalize_scoped_post_id_remap( $remap );
		if ( empty( $remap ) ) {
			return null;
		}
		$id_column = (string) $id_column;
		$src_alias = (string) $src_alias;
		$sel_parts = array();
		$args      = array();
		$is_first  = true;
		foreach ( $remap as $o => $n ) {
			if ( $is_first ) {
				$sel_parts[] = 'SELECT %d AS old_id, %d AS new_id';
				$is_first    = false;
			} else {
				$sel_parts[] = 'UNION ALL SELECT %d, %d';
			}
			$args[] = (int) $o;
			$args[] = (int) $n;
		}
		$re_alias  = 'ase_remap_id';
		$safe_c    = str_replace( '`', '``', $id_column );
		$sub       = '( ' . implode( ' ', $sel_parts ) . ' )';
		$join      = "LEFT JOIN {$sub} AS `{$re_alias}` ON `{$re_alias}`.old_id = {$src_alias}.`{$safe_c}`";
		return array(
			'sql'  => $join,
			'args' => $args,
		);
	}

	/**
	 * SELECT expressions matching common column order, with optional post/object ID remapping.
	 *
	 * @param string[]         $common_cols  Column list.
	 * @param string           $table_alias  Source alias, e.g. "src".
	 * @param string           $id_col       Column to rewrite (post_id, object_id, comment_post_ID, ...).
	 * @param array<int,int>   $remap        Remap; empty = plain src col refs.
	 * @return string
	 */
	private function build_scoped_select_expressions_for_id_remap( array $common_cols, $table_alias, $id_col, array $remap ) {
		$table_alias = (string) $table_alias;
		$id_col      = (string) $id_col;
		$re_alias    = 'ase_remap_id';
		$parts       = array();
		foreach ( $common_cols as $col ) {
			$safe_c = str_replace( '`', '``', (string) $col );
			if ( ! empty( $remap ) && (string) $col === $id_col ) {
				$parts[] = "IFNULL( `{$re_alias}`.new_id, {$table_alias}.`{$safe_c}` ) AS `{$safe_c}`";
			} else {
				$parts[] = "{$table_alias}.`{$safe_c}`";
			}
		}
		return implode( ', ', $parts );
	}

	/**
	 * Build INNER JOIN to scoped target posts, with optional id remap.
	 *
	 * @param string $safe_posts_original Backtick-quoted target posts table.
	 * @param string $id_expr            Join key expression (e.g. src.post_id or IFNULL(ase_remap_id.new_id, ...)).
	 * @param string $scope_for_insert_sql Unqualified column condition (matches legacy scoped join).
	 * @return string
	 */
	private function get_scoped_posts_inner_join_on_remap( $safe_posts_original, $id_expr, $scope_for_insert_sql ) {
		return "INNER JOIN {$safe_posts_original} scoped_posts ON scoped_posts.ID = {$id_expr} AND {$scope_for_insert_sql}";
	}

	/**
	 * SQL expression for joining to wp_posts: temp FK column, optionally via remap.
	 *
	 * @param array<int,int> $remap     Post ID remap; empty = no remap.
	 * @param string         $src_alias e.g. "src".
	 * @param string         $id_col    FK column (post_id, object_id, comment_post_ID, ...).
	 * @return string
	 */
	private function get_scoped_fk_id_sql_expression( array $remap, $src_alias, $id_col ) {
		$src_alias = (string) $src_alias;
		$safe      = str_replace( '`', '``', (string) $id_col );
		if ( empty( $remap ) ) {
			return "{$src_alias}.`{$safe}`";
		}
		return "IFNULL( `ase_remap_id`.new_id, {$src_alias}.`{$safe}` )";
	}

	/**
	 * Determine whether scoped post-type finalization should be applied.
	 *
	 * @param string $post_types_filter_mode Post type filter mode.
	 * @param array  $selected_post_types Selected post type slugs.
	 * @return bool
	 */
	private function is_scoped_post_type_finalize_mode( $post_types_filter_mode, $selected_post_types ) {
		$post_types_filter_mode = $this->normalize_post_types_filter_mode( $post_types_filter_mode );
		$selected_post_types    = $this->normalize_sync_post_type_slugs( $selected_post_types );

		if ( 'all' === $post_types_filter_mode ) {
			return false;
		}

		if ( 'except' === $post_types_filter_mode && empty( $selected_post_types ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether the main ASE options have Custom Content Types enabled on this site.
	 *
	 * @return bool
	 */
	private function is_custom_content_types_module_enabled() {
		$options = get_option( ASENHA_SLUG_U, array() );
		return is_array( $options ) && ! empty( $options['custom_content_types'] );
	}

	/**
	 * Check whether a validated table exists.
	 *
	 * @param string $table Table name.
	 * @return bool True when the table exists.
	 */
	private function table_exists( $table ) {
		global $wpdb;

		$table = sanitize_text_field( (string) $table );
		if ( '' === $table || ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			return false;
		}

		$like_table = $wpdb->esc_like( $table );
		$found = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $like_table )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return (string) $found === $table;
	}

	/**
	 * Build a text expression that avoids cross-table collation conflicts.
	 *
	 * MySQL uses a binary cast so source and destination columns do not
	 * participate in incompatible collation coercion. SQLite-backed WordPress
	 * installations do not support MySQL's BINARY cast, and do not raise the
	 * MySQL collation error in the first place, so the trusted expression is
	 * left unchanged there.
	 *
	 * @param string $expression SQL expression made from trusted identifiers.
	 * @return string
	 */
	private function get_collation_neutral_text_expression( $expression ) {
		if ( ! $this->is_mysql_database() ) {
			return $expression;
		}

		return 'CAST(' . $expression . ' AS BINARY)';
	}

	/**
	 * Whether the active WordPress database driver is MySQL-compatible.
	 *
	 * Core's wpdb does not expose this property on all versions, so the
	 * absence of it is treated as the normal MySQL case. The SQLite
	 * integration exposes `is_mysql` as false/null.
	 *
	 * @return bool
	 */
	private function is_mysql_database() {
		global $wpdb;

		return ! property_exists( $wpdb, 'is_mysql' ) || true === $wpdb->is_mysql;
	}

	/**
	 * Whether a table inventory list includes cfgroup value tables slated for sync.
	 *
	 * @param array $table_infos Rows from get_tables_with_info() or remote list_tables.
	 * @return bool
	 */
	private function table_infos_include_cfgroup_value_tables( $table_infos ) {
		foreach ( (array) $table_infos as $t ) {
			if ( ! is_array( $t ) ) {
				continue;
			}
			$short_name = isset( $t['short_name'] ) ? (string) $t['short_name'] : '';
			if ( '' === $short_name ) {
				continue;
			}
			if ( $this->sync_table_matches_short_name( $short_name, 'asenha_cfgroup_values_for_terms' )
				|| $this->sync_table_matches_short_name( $short_name, 'asenha_cfgroup_values' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether scoped temp-table descriptors include cfgroup value tables.
	 *
	 * @param array $scoped_tables Output shape of get_scoped_post_type_temp_tables().
	 * @return bool
	 */
	private function scoped_temp_tables_include_cfgroup_values( $scoped_tables ) {
		if ( ! is_array( $scoped_tables ) ) {
			return false;
		}
		return ! empty( $scoped_tables['asenha_cfgroup_values'] )
			|| ! empty( $scoped_tables['asenha_cfgroup_values_for_terms'] );
	}

	/**
	 * WP_Error when scoped cfgroup value sync requires CCT on the destination but it is off.
	 *
	 * @return WP_Error
	 */
	private function error_scoped_cfgroup_requires_custom_content_types_on_destination() {
		return new WP_Error(
			'scoped_cfgroup_requires_custom_content_types',
			__( 'This scoped sync includes ASE custom field group value tables, but the destination site does not have the Custom Content Types module enabled. On the destination site, open Tools → Enhancements, enable Custom Content Types under Content Management (so the required database tables exist), then run the sync again.', 'admin-site-enhancements' )
		);
	}

	/**
	 * Validate destination CCT for scoped sync when cfgroup value tables are in the table set.
	 *
	 * @param string $post_types_filter_mode Post type filter mode.
	 * @param array  $selected_post_types    Selected post type slugs.
	 * @param array  $table_infos            Table rows (short_name, ...).
	 * @param bool   $destination_cct_enabled Whether CCT is enabled on the sync destination.
	 * @return null|WP_Error Null if no gate applies or validation passes.
	 */
	private function validate_destination_cct_for_scoped_cfgroup_table_list( $post_types_filter_mode, $selected_post_types, $table_infos, $destination_cct_enabled ) {
		if ( ! $this->is_scoped_post_type_finalize_mode( $post_types_filter_mode, $selected_post_types ) ) {
			return null;
		}
		if ( ! $this->table_infos_include_cfgroup_value_tables( $table_infos ) ) {
			return null;
		}
		if ( $destination_cct_enabled ) {
			return null;
		}
		return $this->error_scoped_cfgroup_requires_custom_content_types_on_destination();
	}

	/**
	 * True when the DB phase cursor is at the first table, first offset, iterating (not finalize resume).
	 *
	 * @param array $db_cursor Cursor db sub-array.
	 * @return bool
	 */
	private function is_database_sync_cursor_at_fresh_table_iteration_start( $db_cursor ) {
		$db_cursor          = is_array( $db_cursor ) ? $db_cursor : array();
		$resume_sub_phase   = isset( $db_cursor['sub_phase'] ) ? (string) $db_cursor['sub_phase'] : 'iterating_tables';
		$resume_table_index = isset( $db_cursor['table_index'] ) ? max( 1, (int) $db_cursor['table_index'] ) : 1;
		$resume_offset      = isset( $db_cursor['offset'] ) ? max( 0, (int) $db_cursor['offset'] ) : 0;
		$resume_is_first    = isset( $db_cursor['is_first'] ) ? (bool) $db_cursor['is_first'] : true;
		$has_keyset_state   = ! empty( $db_cursor['pk_column'] )
			|| ( isset( $db_cursor['last_pk'] ) && null !== $db_cursor['last_pk'] && '' !== $db_cursor['last_pk'] )
			|| ( isset( $db_cursor['cached_total_rows'] ) && null !== $db_cursor['cached_total_rows'] && '' !== $db_cursor['cached_total_rows'] );

		return (
			'iterating_tables' === $resume_sub_phase
			&& 1 === $resume_table_index
			&& 0 === $resume_offset
			&& $resume_is_first
			&& ! $has_keyset_state
		);
	}

	/**
	 * Get scoped posts-related temp table descriptors.
	 *
	 * @param array $temp_tables Temp table descriptors.
	 * @return array{posts:array,postmeta:array,comments:array,term_relationships:array,terms:array,termmeta:array,term_taxonomy:array,asenha_cfgroup_values:array,asenha_cfgroup_values_for_terms:array}
	 */
	private function get_scoped_post_type_temp_tables( $temp_tables ) {
		$scoped_tables = array(
			'posts'                           => array(),
			'postmeta'                        => array(),
			'comments'                        => array(),
			'term_relationships'              => array(),
			'terms'                           => array(),
			'termmeta'                        => array(),
			'term_taxonomy'                   => array(),
			// ASE Custom Field Groups value tables. See cfgroup/includes/upgrade.php.
			'asenha_cfgroup_values'           => array(),
			'asenha_cfgroup_values_for_terms' => array(),
		);

		foreach ( (array) $temp_tables as $temp_info ) {
			if ( ! is_array( $temp_info ) || empty( $temp_info['original_name'] ) ) {
				continue;
			}

			$original_name = sanitize_text_field( (string) $temp_info['original_name'] );
			$short_name    = $this->get_sync_short_table_name( $original_name );
			if ( $this->sync_table_matches_short_name( $short_name, 'posts' ) ) {
				$scoped_tables['posts'] = $temp_info;
			}
			if ( $this->sync_table_matches_short_name( $short_name, 'postmeta' ) ) {
				$scoped_tables['postmeta'] = $temp_info;
			}
			if ( $this->sync_table_matches_short_name( $short_name, 'comments' ) ) {
				$scoped_tables['comments'] = $temp_info;
			}
			if ( $this->sync_table_matches_short_name( $short_name, 'term_relationships' ) ) {
				$scoped_tables['term_relationships'] = $temp_info;
			}
			// Order matters: match term_taxonomy before terms to avoid the
			// `termmeta`/`terms` substring ambiguity (handled by the matcher,
			// but explicit ordering keeps intent obvious).
			if ( $this->sync_table_matches_short_name( $short_name, 'term_taxonomy' ) ) {
				$scoped_tables['term_taxonomy'] = $temp_info;
			}
			if ( $this->sync_table_matches_short_name( $short_name, 'termmeta' ) ) {
				$scoped_tables['termmeta'] = $temp_info;
			}
			if ( $this->sync_table_matches_short_name( $short_name, 'terms' ) ) {
				$scoped_tables['terms'] = $temp_info;
			}
			// ASE Custom Field Groups values tables. The `_for_terms` variant
			// is matched first so its longer short name wins before the
			// `asenha_cfgroup_values` prefix check.
			if ( $this->sync_table_matches_short_name( $short_name, 'asenha_cfgroup_values_for_terms' ) ) {
				$scoped_tables['asenha_cfgroup_values_for_terms'] = $temp_info;
			} elseif ( $this->sync_table_matches_short_name( $short_name, 'asenha_cfgroup_values' ) ) {
				$scoped_tables['asenha_cfgroup_values'] = $temp_info;
			}
		}

		return $scoped_tables;
	}

	/**
	 * Apply scoped replacement for posts-related temp tables.
	 *
	 * @param array  $posts_temp_info Posts temp table descriptor.
	 * @param array  $postmeta_temp_info Postmeta temp table descriptor (optional).
	 * @param array  $comments_temp_info Comments temp table descriptor (optional).
	 * @param array  $term_relationships_temp_info Term relationships temp table descriptor (optional).
	 * @param string $post_types_filter_mode Post type filter mode.
	 * @param array  $selected_post_types Selected post type slugs.
	 * @param int[]  $scoped_attachment_ids Optional attachment IDs to restrict the attachment branch to.
	 * @param array  $asenha_cpt_defs_scope Optional ASE CPT definitions scope (mode + selected_slugs).
	 * @param array  $terms_temp_info         Terms temp table descriptor (optional).
	 * @param array  $termmeta_temp_info      Termmeta temp table descriptor (optional).
	 * @param array  $term_taxonomy_temp_info Term taxonomy temp table descriptor (optional).
	 * @param int[]  $scoped_term_taxonomy_ids Term taxonomy IDs in scope (from resolver).
	 * @param int[]  $scoped_term_ids         Term IDs in scope (from resolver).
	 * @param array  $asenha_ctax_defs_scope  Optional ASE Custom Taxonomy definitions scope (mode + selected_slugs).
	 * @param array  $asenha_cfgroup_defs_scope Optional ASE Custom Field Group definitions scope (mode + selected_slugs).
	 * @param array  $cfgroup_values_temp_info           asenha_cfgroup_values temp table descriptor (optional).
	 * @param array  $cfgroup_values_for_terms_temp_info asenha_cfgroup_values_for_terms temp table descriptor (optional).
	 * @return array|WP_Error
	 */
	private function apply_scoped_post_type_finalize( $posts_temp_info, $postmeta_temp_info, $comments_temp_info, $term_relationships_temp_info, $post_types_filter_mode, $selected_post_types, $scoped_attachment_ids = array(), $asenha_cpt_defs_scope = array(), $terms_temp_info = array(), $termmeta_temp_info = array(), $term_taxonomy_temp_info = array(), $scoped_term_taxonomy_ids = array(), $scoped_term_ids = array(), $asenha_ctax_defs_scope = array(), $asenha_cfgroup_defs_scope = array(), $cfgroup_values_temp_info = array(), $cfgroup_values_for_terms_temp_info = array(), $provider_scope = array() ) {
		global $wpdb;

		if ( empty( $posts_temp_info['temp_name'] ) || empty( $posts_temp_info['original_name'] ) ) {
			return new WP_Error( 'invalid_scoped_posts_temp', __( 'Scoped posts table information is invalid.', 'admin-site-enhancements' ) );
		}

		$posts_temp_name      = sanitize_text_field( (string) $posts_temp_info['temp_name'] );
		$posts_original_name  = sanitize_text_field( (string) $posts_temp_info['original_name'] );
		$scope                = $this->build_post_type_scope_sql( $post_types_filter_mode, $selected_post_types, $posts_original_name, $scoped_attachment_ids, $asenha_cpt_defs_scope, $asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope, $provider_scope );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}
		if ( empty( $scope['condition_sql'] ) ) {
			return new WP_Error( 'invalid_scoped_condition', __( 'Scoped post type condition could not be built.', 'admin-site-enhancements' ) );
		}

		$safe_posts_temp      = '`' . str_replace( '`', '``', $posts_temp_name ) . '`';
		$safe_posts_original  = '`' . str_replace( '`', '``', $posts_original_name ) . '`';
		$scope_sql            = (string) $scope['condition_sql'];
		$scope_args           = isset( $scope['args'] ) ? (array) $scope['args'] : array();

		// Build a secondary scope that omits the asenha_cpt definitions
		// restriction. The definitions restriction uses a subquery against the
		// postmeta table (cpt_key IN (...)), which self-references the very
		// table being populated during the postmeta INSERT step. At that point
		// the target's postmeta has been DELETEd (step 1) but not yet
		// re-inserted, so the subquery returns an empty set and filters out
		// every asenha_cpt meta row. The temp tables are already filtered on
		// the source using the full scope during export_table_chunk(), so a
		// relaxed scope that just gates the JOIN by post_type is sufficient
		// for the related-table INSERT queries.
		$scope_for_insert = $this->build_post_type_scope_sql(
			$post_types_filter_mode,
			$selected_post_types,
			$posts_original_name,
			$scoped_attachment_ids,
			array(
				'mode'           => 'all',
				'selected_slugs' => array(),
			),
			array(),
			array(),
			$provider_scope
		);
		if ( is_wp_error( $scope_for_insert ) ) {
			return $scope_for_insert;
		}
		$scope_for_insert_sql  = isset( $scope_for_insert['condition_sql'] ) ? (string) $scope_for_insert['condition_sql'] : '';
		$scope_for_insert_args = isset( $scope_for_insert['args'] ) ? (array) $scope_for_insert['args'] : array();
		if ( '' === $scope_for_insert_sql ) {
			// Should not happen in scoped finalize, but fall back to the full scope.
			$scope_for_insert_sql  = $scope_sql;
			$scope_for_insert_args = $scope_args;
		}

		$delete_scope = $this->narrow_delete_scope_for_kept_destination_posts(
			$scope_sql,
			$scope_args,
			$posts_temp_name,
			$selected_post_types,
			is_array( $provider_scope ) ? $provider_scope : array()
		);
		if ( is_wp_error( $delete_scope ) ) {
			return $delete_scope;
		}
		$scope_sql  = (string) $delete_scope['condition_sql'];
		$scope_args = isset( $delete_scope['args'] ) ? (array) $delete_scope['args'] : array();

		$handled_temp_tables  = array( $posts_temp_name );
		$stats                = array(
			'posts_deleted'                                 => 0,
			'posts_inserted'                                => 0,
			'posts_remapped'                                => 0,
			'postmeta_deleted'                              => 0,
			'postmeta_inserted'                             => 0,
			'comments_deleted'                              => 0,
			'comments_inserted'                             => 0,
			'term_relationships_deleted'                    => 0,
			'term_relationships_inserted'                   => 0,
			'postmeta_table_included'                       => false,
			'comments_table_included'                       => false,
			'term_relationships_table_included'             => false,
			'cfgroup_values_deleted'                        => 0,
			'cfgroup_values_inserted'                       => 0,
			'cfgroup_values_table_included'                 => false,
			'cfgroup_values_for_terms_deleted'              => 0,
			'cfgroup_values_for_terms_inserted'             => 0,
			'cfgroup_values_for_terms_table_included'       => false,
			'post_type_filter_mode'                         => $post_types_filter_mode,
			'selected_post_types'                           => $selected_post_types,
			'term_counts_refreshed'                         => 0,
		);

		$term_taxonomy_ids_to_recount = array();

		if ( ! empty( $postmeta_temp_info['temp_name'] ) && ! empty( $postmeta_temp_info['original_name'] ) ) {
			$postmeta_temp_name     = sanitize_text_field( (string) $postmeta_temp_info['temp_name'] );
			$postmeta_original_name = sanitize_text_field( (string) $postmeta_temp_info['original_name'] );
			$safe_postmeta_original = '`' . str_replace( '`', '``', $postmeta_original_name ) . '`';

			$delete_postmeta_sql = "DELETE FROM {$safe_postmeta_original} WHERE post_id IN (SELECT ID FROM {$safe_posts_original} WHERE {$scope_sql})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! empty( $scope_args ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$deleted_postmeta = $wpdb->query( $wpdb->prepare( $delete_postmeta_sql, $scope_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$deleted_postmeta = $wpdb->query( $delete_postmeta_sql );
			}
			if ( false === $deleted_postmeta ) {
				return new WP_Error( 'scoped_postmeta_delete_failed', __( 'Failed deleting scoped postmeta rows.', 'admin-site-enhancements' ) );
			}

			$stats['postmeta_deleted'] = (int) $deleted_postmeta;
			$stats['postmeta_table_included'] = true;
			$handled_temp_tables[] = $postmeta_temp_name;
		}

		$delete_posts_sql = "DELETE FROM {$safe_posts_original}
			WHERE ID IN (
				SELECT scoped_ids.ID FROM (
					SELECT scope_posts.ID
					FROM {$safe_posts_original} scope_posts
					WHERE {$scope_sql}
				) scoped_ids
			)"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! empty( $scope_args ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$deleted_posts = $wpdb->query( $wpdb->prepare( $delete_posts_sql, $scope_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$deleted_posts = $wpdb->query( $delete_posts_sql );
		}
		if ( false === $deleted_posts ) {
			return new WP_Error( 'scoped_posts_delete_failed', __( 'Failed deleting scoped posts rows.', 'admin-site-enhancements' ) );
		}
		$stats['posts_deleted'] = (int) $deleted_posts;

		// Build INSERT using the intersection of columns between source (temp)
		// and target (original) tables. Using SELECT src.* fails with
		// "Column count doesn't match value count" whenever the two schemas
		// differ (different WP versions, plugin-added columns, etc.).
		$posts_common_cols = $this->get_common_columns_for_tables( $posts_original_name, $posts_temp_name );
		if ( empty( $posts_common_cols ) ) {
			$this->logger->log( 'sync', 'error', 'Scoped posts common columns empty', array(
				'original' => $posts_original_name,
				'temp'     => $posts_temp_name,
			) );
			return new WP_Error( 'scoped_posts_no_common_columns', __( 'No common columns between source and target for scoped posts insert.', 'admin-site-enhancements' ) );
		}
		$author_result = $this->assign_posts_destination_author_on_temp_table( $posts_temp_name, (array) $selected_post_types, (array) $provider_scope );
		if ( is_wp_error( $author_result ) ) {
			return $author_result;
		}

		$remap_source_res = $this->get_scoped_post_type_mismatch_remap_source_ids(
			$posts_temp_name,
			$posts_original_name,
			$post_types_filter_mode,
			$selected_post_types,
			$scoped_attachment_ids,
			$asenha_cpt_defs_scope,
			$asenha_ctax_defs_scope,
			$asenha_cfgroup_defs_scope,
			$provider_scope
		);
		if ( is_wp_error( $remap_source_res ) ) {
			return $remap_source_res;
		}
		$remap_source_res = $this->append_kept_destination_remap_ids(
			(array) $remap_source_res,
			$posts_temp_name,
			$posts_original_name,
			$post_types_filter_mode,
			$selected_post_types,
			$scoped_attachment_ids,
			$asenha_cpt_defs_scope,
			$asenha_ctax_defs_scope,
			$asenha_cfgroup_defs_scope,
			$provider_scope
		);
		if ( is_wp_error( $remap_source_res ) ) {
			return $remap_source_res;
		}
		$temp_scope = $this->build_post_type_scope_sql(
			$post_types_filter_mode,
			$selected_post_types,
			$posts_temp_name,
			$scoped_attachment_ids,
			$asenha_cpt_defs_scope,
			$asenha_ctax_defs_scope,
			$asenha_cfgroup_defs_scope,
			$provider_scope
		);
		if ( is_wp_error( $temp_scope ) ) {
			return $temp_scope;
		}
		$scoped_id_remap = $this->insert_scoped_remapped_posts_with_cascade(
			$posts_temp_name,
			$posts_original_name,
			(array) $remap_source_res,
			$posts_common_cols,
			isset( $temp_scope['condition_sql'] ) ? (string) $temp_scope['condition_sql'] : '',
			isset( $temp_scope['args'] ) ? (array) $temp_scope['args'] : array()
		);
		if ( is_wp_error( $scoped_id_remap ) ) {
			return $scoped_id_remap;
		}
		$scoped_id_remap         = $this->normalize_scoped_post_id_remap( $scoped_id_remap );
		$remap_source_ids        = array_map( 'intval', array_keys( $scoped_id_remap ) );
		$remap_n                 = count( $scoped_id_remap );
		$stats['posts_remapped'] = (int) $remap_n;
		$posts_insert_cols = $this->quote_column_list( $posts_common_cols );
		$posts_select_cols = $this->quote_column_list( $posts_common_cols, 'src' );
		$not_in_sql   = '';
		$not_in_args  = array();
		if ( ! empty( $remap_source_ids ) ) {
			$ph          = implode( ', ', array_fill( 0, count( $remap_source_ids ), '%d' ) );
			$not_in_sql  = " AND src.ID NOT IN ({$ph})";
			$not_in_args = $remap_source_ids;
		}
		$insert_posts_sql = "INSERT INTO {$safe_posts_original} ({$posts_insert_cols}) SELECT {$posts_select_cols} FROM {$safe_posts_temp} src LEFT JOIN {$safe_posts_original} dest ON dest.ID = src.ID WHERE dest.ID IS NULL{$not_in_sql}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! empty( $not_in_args ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$inserted_posts = $wpdb->query( $wpdb->prepare( $insert_posts_sql, $not_in_args ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$inserted_posts = $wpdb->query( $insert_posts_sql );
		}
		if ( false === $inserted_posts ) {
			$this->logger->log( 'sync', 'error', 'Scoped posts INSERT failed', array(
				'mysql_error' => (string) $wpdb->last_error,
				'sql'         => $insert_posts_sql,
			) );
			return new WP_Error( 'scoped_posts_insert_failed', __( 'Failed inserting scoped posts rows.', 'admin-site-enhancements' ) );
		}
		$stats['posts_inserted'] = (int) $inserted_posts + (int) $remap_n;

		if ( ! empty( $postmeta_temp_info['temp_name'] ) && ! empty( $postmeta_temp_info['original_name'] ) ) {
			$postmeta_temp_name     = sanitize_text_field( (string) $postmeta_temp_info['temp_name'] );
			$postmeta_original_name = sanitize_text_field( (string) $postmeta_temp_info['original_name'] );
			$safe_postmeta_temp     = '`' . str_replace( '`', '``', $postmeta_temp_name ) . '`';
			$safe_postmeta_original = '`' . str_replace( '`', '``', $postmeta_original_name ) . '`';

			$postmeta_common_cols = $this->get_common_metadata_columns_for_tables( $postmeta_original_name, $postmeta_temp_name );
			if ( empty( $postmeta_common_cols ) ) {
				$this->logger->log( 'sync', 'error', 'Scoped postmeta common columns empty', array(
					'original' => $postmeta_original_name,
					'temp'     => $postmeta_temp_name,
				) );
				return new WP_Error( 'scoped_postmeta_no_common_columns', __( 'No common columns between source and target for scoped postmeta insert.', 'admin-site-enhancements' ) );
			}
			$postmeta_insert_cols = $this->quote_column_list( $postmeta_common_cols );
			$remap_p              = $this->normalize_scoped_post_id_remap( $scoped_id_remap );
			$postmeta_select_cols = $this->build_scoped_select_expressions_for_id_remap( $postmeta_common_cols, 'src', 'post_id', $remap_p );
			$re_fr                = $this->get_scoped_post_id_remap_left_join( $remap_p, 'src', 'post_id' );
			$re_join              = ( $re_fr && ! empty( $re_fr['sql'] ) ) ? ( $re_fr['sql'] . ' ' ) : '';
			$re_args              = ( $re_fr && isset( $re_fr['args'] ) ) ? (array) $re_fr['args'] : array();
			$fk_expr              = $this->get_scoped_fk_id_sql_expression( $remap_p, 'src', 'post_id' );
			$posts_in             = $this->get_scoped_posts_inner_join_on_remap( $safe_posts_original, $fk_expr, $scope_for_insert_sql );

			$insert_postmeta_sql = $this->build_scoped_metadata_insert_sql(
				$safe_postmeta_original,
				$safe_postmeta_temp,
				$postmeta_insert_cols,
				$postmeta_select_cols,
				$re_join . $posts_in
			);
			$pm_prep = array_merge( $re_args, $scope_for_insert_args );
			if ( ! empty( $pm_prep ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$inserted_postmeta = $wpdb->query( $wpdb->prepare( $insert_postmeta_sql, $pm_prep ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$inserted_postmeta = $wpdb->query( $insert_postmeta_sql );
			}
			if ( false === $inserted_postmeta ) {
				$this->logger->log( 'sync', 'error', 'Scoped postmeta INSERT failed', array(
					'mysql_error' => (string) $wpdb->last_error,
					'sql'         => $insert_postmeta_sql,
				) );
				return new WP_Error( 'scoped_postmeta_insert_failed', __( 'Failed inserting scoped postmeta rows.', 'admin-site-enhancements' ) );
			}
			$stats['postmeta_inserted'] = (int) $inserted_postmeta;
		}

		if ( ! empty( $comments_temp_info['temp_name'] ) && ! empty( $comments_temp_info['original_name'] ) ) {
			$comments_temp_name     = sanitize_text_field( (string) $comments_temp_info['temp_name'] );
			$comments_original_name = sanitize_text_field( (string) $comments_temp_info['original_name'] );
			$safe_comments_temp     = '`' . str_replace( '`', '``', $comments_temp_name ) . '`';
			$safe_comments_original = '`' . str_replace( '`', '``', $comments_original_name ) . '`';

			$delete_comments_sql = "DELETE FROM {$safe_comments_original} WHERE comment_post_ID IN (SELECT ID FROM {$safe_posts_original} WHERE {$scope_sql})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! empty( $scope_args ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$deleted_comments = $wpdb->query( $wpdb->prepare( $delete_comments_sql, $scope_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$deleted_comments = $wpdb->query( $delete_comments_sql );
			}
			if ( false === $deleted_comments ) {
				return new WP_Error( 'scoped_comments_delete_failed', __( 'Failed deleting scoped comments rows.', 'admin-site-enhancements' ) );
			}
			$stats['comments_deleted'] = (int) $deleted_comments;

			$comments_common_cols = $this->get_common_columns_for_tables( $comments_original_name, $comments_temp_name );
			if ( empty( $comments_common_cols ) ) {
				$this->logger->log( 'sync', 'error', 'Scoped comments common columns empty', array(
					'original' => $comments_original_name,
					'temp'     => $comments_temp_name,
				) );
				return new WP_Error( 'scoped_comments_no_common_columns', __( 'No common columns between source and target for scoped comments insert.', 'admin-site-enhancements' ) );
			}
			$comments_insert_cols = $this->quote_column_list( $comments_common_cols );
			$remap_c                = $this->normalize_scoped_post_id_remap( $scoped_id_remap );
			$comments_select_cols  = $this->build_scoped_select_expressions_for_id_remap( $comments_common_cols, 'src', 'comment_post_ID', $remap_c );
			$re_fr                 = $this->get_scoped_post_id_remap_left_join( $remap_c, 'src', 'comment_post_ID' );
			$re_join               = ( $re_fr && ! empty( $re_fr['sql'] ) ) ? ( $re_fr['sql'] . ' ' ) : '';
			$re_args               = ( $re_fr && isset( $re_fr['args'] ) ) ? (array) $re_fr['args'] : array();
			$fk_expr               = $this->get_scoped_fk_id_sql_expression( $remap_c, 'src', 'comment_post_ID' );
			$posts_in              = $this->get_scoped_posts_inner_join_on_remap( $safe_posts_original, $fk_expr, $scope_for_insert_sql );

			$insert_comments_sql = "INSERT INTO {$safe_comments_original} ({$comments_insert_cols})
				SELECT {$comments_select_cols} FROM {$safe_comments_temp} src
				{$re_join}{$posts_in}
				LEFT JOIN {$safe_comments_original} dest ON dest.comment_ID = src.comment_ID
				WHERE dest.comment_ID IS NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$cm_prep = array_merge( $re_args, $scope_for_insert_args );
			if ( ! empty( $cm_prep ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$inserted_comments = $wpdb->query( $wpdb->prepare( $insert_comments_sql, $cm_prep ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$inserted_comments = $wpdb->query( $insert_comments_sql );
			}
			if ( false === $inserted_comments ) {
				$this->logger->log( 'sync', 'error', 'Scoped comments INSERT failed', array(
					'mysql_error' => (string) $wpdb->last_error,
					'sql'         => $insert_comments_sql,
				) );
				return new WP_Error( 'scoped_comments_insert_failed', __( 'Failed inserting scoped comments rows.', 'admin-site-enhancements' ) );
			}
			$stats['comments_inserted'] = (int) $inserted_comments;
			$stats['comments_table_included'] = true;
			$handled_temp_tables[] = $comments_temp_name;
		}

		if ( ! empty( $term_relationships_temp_info['temp_name'] ) && ! empty( $term_relationships_temp_info['original_name'] ) ) {
			$term_relationships_temp_name     = sanitize_text_field( (string) $term_relationships_temp_info['temp_name'] );
			$term_relationships_original_name = sanitize_text_field( (string) $term_relationships_temp_info['original_name'] );
			$safe_term_relationships_temp     = '`' . str_replace( '`', '``', $term_relationships_temp_name ) . '`';
			$safe_term_relationships_original = '`' . str_replace( '`', '``', $term_relationships_original_name ) . '`';

			$term_taxonomy_ids_to_recount = $this->merge_term_taxonomy_ids_to_recount(
				$term_taxonomy_ids_to_recount,
				$this->get_term_taxonomy_ids_for_scoped_posts(
					$posts_original_name,
					$term_relationships_original_name,
					$scope_sql,
					$scope_args
				)
			);

			$delete_term_relationships_sql = "DELETE FROM {$safe_term_relationships_original} WHERE object_id IN (SELECT ID FROM {$safe_posts_original} WHERE {$scope_sql})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! empty( $scope_args ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$deleted_term_relationships = $wpdb->query( $wpdb->prepare( $delete_term_relationships_sql, $scope_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$deleted_term_relationships = $wpdb->query( $delete_term_relationships_sql );
			}
			if ( false === $deleted_term_relationships ) {
				return new WP_Error( 'scoped_term_relationships_delete_failed', __( 'Failed deleting scoped term relationship rows.', 'admin-site-enhancements' ) );
			}
			$stats['term_relationships_deleted'] = (int) $deleted_term_relationships;

			$term_relationships_common_cols = $this->get_common_columns_for_tables( $term_relationships_original_name, $term_relationships_temp_name );
			if ( empty( $term_relationships_common_cols ) ) {
				$this->logger->log( 'sync', 'error', 'Scoped term_relationships common columns empty', array(
					'original' => $term_relationships_original_name,
					'temp'     => $term_relationships_temp_name,
				) );
				return new WP_Error( 'scoped_term_relationships_no_common_columns', __( 'No common columns between source and target for scoped term_relationships insert.', 'admin-site-enhancements' ) );
			}
			$term_relationships_insert_cols = $this->quote_column_list( $term_relationships_common_cols );
			$remap_tr                        = $this->normalize_scoped_post_id_remap( $scoped_id_remap );
			$term_relationships_select_cols  = $this->build_scoped_select_expressions_for_id_remap( $term_relationships_common_cols, 'src', 'object_id', $remap_tr );
			$re_fr                            = $this->get_scoped_post_id_remap_left_join( $remap_tr, 'src', 'object_id' );
			$re_join                          = ( $re_fr && ! empty( $re_fr['sql'] ) ) ? ( $re_fr['sql'] . ' ' ) : '';
			$re_args                          = ( $re_fr && isset( $re_fr['args'] ) ) ? (array) $re_fr['args'] : array();
			$fk_expr                          = $this->get_scoped_fk_id_sql_expression( $remap_tr, 'src', 'object_id' );
			$posts_in                         = $this->get_scoped_posts_inner_join_on_remap( $safe_posts_original, $fk_expr, $scope_for_insert_sql );

			$insert_term_relationships_sql = "INSERT INTO {$safe_term_relationships_original} ({$term_relationships_insert_cols})
				SELECT {$term_relationships_select_cols} FROM {$safe_term_relationships_temp} src
				{$re_join}{$posts_in}
				LEFT JOIN {$safe_term_relationships_original} dest
					ON dest.object_id = {$fk_expr} AND dest.term_taxonomy_id = src.term_taxonomy_id
				WHERE dest.object_id IS NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$tr_prep = array_merge( $re_args, $scope_for_insert_args );
			if ( ! empty( $tr_prep ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$inserted_term_relationships = $wpdb->query( $wpdb->prepare( $insert_term_relationships_sql, $tr_prep ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$inserted_term_relationships = $wpdb->query( $insert_term_relationships_sql );
			}
			if ( false === $inserted_term_relationships ) {
				$this->logger->log( 'sync', 'error', 'Scoped term_relationships INSERT failed', array(
					'mysql_error' => (string) $wpdb->last_error,
					'sql'         => $insert_term_relationships_sql,
				) );
				return new WP_Error( 'scoped_term_relationships_insert_failed', __( 'Failed inserting scoped term relationship rows.', 'admin-site-enhancements' ) );
			}
			$stats['term_relationships_inserted'] = (int) $inserted_term_relationships;
			$stats['term_relationships_table_included'] = true;
			$handled_temp_tables[] = $term_relationships_temp_name;

			$term_taxonomy_ids_to_recount = $this->merge_term_taxonomy_ids_to_recount(
				$term_taxonomy_ids_to_recount,
				$this->get_term_taxonomy_ids_for_scoped_posts(
					$posts_original_name,
					$term_relationships_original_name,
					$scope_sql,
					$scope_args
				)
			);
		}

		// ----- Scoped term tables (terms, termmeta, term_taxonomy) ---------
		//
		// These three tables are scoped by the ScopedTerms resolver output
		// (term_taxonomy_ids + term_ids), not by the posts filter. When an
		// explicit scoped-term mode has no IDs, the temp tables are discarded
		// without swapping the destination tables wholesale.
		$scoped_term_taxonomy_ids = $this->normalize_positive_id_list( $scoped_term_taxonomy_ids );
		$scoped_term_ids          = $this->normalize_positive_id_list( $scoped_term_ids );

		$stats['terms_deleted']                 = 0;
		$stats['terms_inserted']                = 0;
		$stats['terms_table_included']          = false;
		$stats['termmeta_deleted']              = 0;
		$stats['termmeta_inserted']             = 0;
		$stats['termmeta_table_included']       = false;
		$stats['term_taxonomy_deleted']         = 0;
		$stats['term_taxonomy_inserted']        = 0;
		$stats['term_taxonomy_table_included']  = false;

		if ( ! empty( $term_taxonomy_temp_info['temp_name'] ) && ! empty( $term_taxonomy_temp_info['original_name'] ) && ! empty( $scoped_term_taxonomy_ids ) ) {
			$tt_temp_name     = sanitize_text_field( (string) $term_taxonomy_temp_info['temp_name'] );
			$tt_original_name = sanitize_text_field( (string) $term_taxonomy_temp_info['original_name'] );
			$safe_tt_temp     = '`' . str_replace( '`', '``', $tt_temp_name ) . '`';
			$safe_tt_original = '`' . str_replace( '`', '``', $tt_original_name ) . '`';

			$placeholders = implode( ', ', array_fill( 0, count( $scoped_term_taxonomy_ids ), '%d' ) );

			$delete_tt_sql = "DELETE FROM {$safe_tt_original} WHERE term_taxonomy_id IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$deleted_tt = $wpdb->query( $wpdb->prepare( $delete_tt_sql, $scoped_term_taxonomy_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( false === $deleted_tt ) {
				return new WP_Error( 'scoped_term_taxonomy_delete_failed', __( 'Failed deleting scoped term_taxonomy rows.', 'admin-site-enhancements' ) );
			}
			$stats['term_taxonomy_deleted'] = (int) $deleted_tt;

			$tr_for_conflict = ! empty( $term_relationships_temp_info['original_name'] )
				? sanitize_text_field( (string) $term_relationships_temp_info['original_name'] )
				: '';
			$deleted_tt_by_key = $this->delete_conflicting_term_taxonomy_rows( $tt_original_name, $tt_temp_name, $tr_for_conflict );
			if ( is_wp_error( $deleted_tt_by_key ) ) {
				return $deleted_tt_by_key;
			}
			$stats['term_taxonomy_deleted'] += (int) $deleted_tt_by_key;

			$tt_common_cols = $this->get_common_columns_for_tables( $tt_original_name, $tt_temp_name );
			if ( empty( $tt_common_cols ) ) {
				$this->logger->log( 'sync', 'error', 'Scoped term_taxonomy common columns empty', array(
					'original' => $tt_original_name,
					'temp'     => $tt_temp_name,
				) );
				return new WP_Error( 'scoped_term_taxonomy_no_common_columns', __( 'No common columns between source and target for scoped term_taxonomy insert.', 'admin-site-enhancements' ) );
			}
			$tt_insert_cols = $this->quote_column_list( $tt_common_cols );
			$tt_select_cols = $this->quote_column_list( $tt_common_cols, 'src' );

			$insert_tt_sql = "INSERT INTO {$safe_tt_original} ({$tt_insert_cols})
				SELECT {$tt_select_cols} FROM {$safe_tt_temp} src
				LEFT JOIN {$safe_tt_original} dest ON dest.term_taxonomy_id = src.term_taxonomy_id
				WHERE dest.term_taxonomy_id IS NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$inserted_tt = $wpdb->query( $insert_tt_sql );
			if ( false === $inserted_tt ) {
				$this->logger->log( 'sync', 'error', 'Scoped term_taxonomy INSERT failed', array(
					'mysql_error' => (string) $wpdb->last_error,
					'sql'         => $insert_tt_sql,
				) );
				return new WP_Error( 'scoped_term_taxonomy_insert_failed', __( 'Failed inserting scoped term_taxonomy rows.', 'admin-site-enhancements' ) );
			}
			$stats['term_taxonomy_inserted'] = (int) $inserted_tt;
			$stats['term_taxonomy_table_included'] = true;
			$handled_temp_tables[] = $tt_temp_name;
		}

		if ( ! empty( $terms_temp_info['temp_name'] ) && ! empty( $terms_temp_info['original_name'] ) && ! empty( $scoped_term_ids ) ) {
			$terms_temp_name     = sanitize_text_field( (string) $terms_temp_info['temp_name'] );
			$terms_original_name = sanitize_text_field( (string) $terms_temp_info['original_name'] );
			$safe_terms_temp     = '`' . str_replace( '`', '``', $terms_temp_name ) . '`';
			$safe_terms_original = '`' . str_replace( '`', '``', $terms_original_name ) . '`';

			$placeholders = implode( ', ', array_fill( 0, count( $scoped_term_ids ), '%d' ) );

			$delete_terms_sql = "DELETE FROM {$safe_terms_original} WHERE term_id IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$deleted_terms = $wpdb->query( $wpdb->prepare( $delete_terms_sql, $scoped_term_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( false === $deleted_terms ) {
				return new WP_Error( 'scoped_terms_delete_failed', __( 'Failed deleting scoped terms rows.', 'admin-site-enhancements' ) );
			}
			$stats['terms_deleted'] = (int) $deleted_terms;

			$deleted_terms_by_slug = $this->delete_conflicting_terms_rows_by_slug( $terms_original_name, $terms_temp_name );
			if ( is_wp_error( $deleted_terms_by_slug ) ) {
				return $deleted_terms_by_slug;
			}
			$stats['terms_deleted'] += (int) $deleted_terms_by_slug;

			$terms_common_cols = $this->get_common_columns_for_tables( $terms_original_name, $terms_temp_name );
			if ( empty( $terms_common_cols ) ) {
				$this->logger->log( 'sync', 'error', 'Scoped terms common columns empty', array(
					'original' => $terms_original_name,
					'temp'     => $terms_temp_name,
				) );
				return new WP_Error( 'scoped_terms_no_common_columns', __( 'No common columns between source and target for scoped terms insert.', 'admin-site-enhancements' ) );
			}
			$terms_insert_cols = $this->quote_column_list( $terms_common_cols );
			$terms_select_cols = $this->quote_column_list( $terms_common_cols, 'src' );

			$insert_terms_sql = "INSERT INTO {$safe_terms_original} ({$terms_insert_cols})
				SELECT {$terms_select_cols} FROM {$safe_terms_temp} src
				LEFT JOIN {$safe_terms_original} dest ON dest.term_id = src.term_id
				WHERE dest.term_id IS NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$inserted_terms = $wpdb->query( $insert_terms_sql );
			if ( false === $inserted_terms ) {
				$this->logger->log( 'sync', 'error', 'Scoped terms INSERT failed', array(
					'mysql_error' => (string) $wpdb->last_error,
					'sql'         => $insert_terms_sql,
				) );
				return new WP_Error( 'scoped_terms_insert_failed', __( 'Failed inserting scoped terms rows.', 'admin-site-enhancements' ) );
			}
			$stats['terms_inserted'] = (int) $inserted_terms;
			$stats['terms_table_included'] = true;
			$handled_temp_tables[] = $terms_temp_name;
		}

		if ( ! empty( $termmeta_temp_info['temp_name'] ) && ! empty( $termmeta_temp_info['original_name'] ) && ! empty( $scoped_term_ids ) ) {
			$termmeta_temp_name     = sanitize_text_field( (string) $termmeta_temp_info['temp_name'] );
			$termmeta_original_name = sanitize_text_field( (string) $termmeta_temp_info['original_name'] );
			$safe_termmeta_temp     = '`' . str_replace( '`', '``', $termmeta_temp_name ) . '`';
			$safe_termmeta_original = '`' . str_replace( '`', '``', $termmeta_original_name ) . '`';

			$placeholders = implode( ', ', array_fill( 0, count( $scoped_term_ids ), '%d' ) );

			$delete_termmeta_sql = "DELETE FROM {$safe_termmeta_original} WHERE term_id IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$deleted_termmeta = $wpdb->query( $wpdb->prepare( $delete_termmeta_sql, $scoped_term_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( false === $deleted_termmeta ) {
				return new WP_Error( 'scoped_termmeta_delete_failed', __( 'Failed deleting scoped termmeta rows.', 'admin-site-enhancements' ) );
			}
			$stats['termmeta_deleted'] = (int) $deleted_termmeta;

			$termmeta_common_cols = $this->get_common_metadata_columns_for_tables( $termmeta_original_name, $termmeta_temp_name );
			if ( empty( $termmeta_common_cols ) ) {
				$this->logger->log( 'sync', 'error', 'Scoped termmeta common columns empty', array(
					'original' => $termmeta_original_name,
					'temp'     => $termmeta_temp_name,
				) );
				return new WP_Error( 'scoped_termmeta_no_common_columns', __( 'No common columns between source and target for scoped termmeta insert.', 'admin-site-enhancements' ) );
			}
			$termmeta_insert_cols = $this->quote_column_list( $termmeta_common_cols );
			$termmeta_select_cols = $this->quote_column_list( $termmeta_common_cols, 'src' );

			$insert_termmeta_sql = $this->build_scoped_metadata_insert_sql(
				$safe_termmeta_original,
				$safe_termmeta_temp,
				$termmeta_insert_cols,
				$termmeta_select_cols
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$inserted_termmeta = $wpdb->query( $insert_termmeta_sql );
			if ( false === $inserted_termmeta ) {
				$this->logger->log( 'sync', 'error', 'Scoped termmeta INSERT failed', array(
					'mysql_error' => (string) $wpdb->last_error,
					'sql'         => $insert_termmeta_sql,
				) );
				return new WP_Error( 'scoped_termmeta_insert_failed', __( 'Failed inserting scoped termmeta rows.', 'admin-site-enhancements' ) );
			}
			$stats['termmeta_inserted'] = (int) $inserted_termmeta;
			$stats['termmeta_table_included'] = true;
			$handled_temp_tables[] = $termmeta_temp_name;
		}

		// ----- Scoped ASE Custom Field Group value tables -------------------
		//
		// `asenha_cfgroup_values` mirrors the `postmeta` pattern: scope rows
		// via `post_id` joined against the scoped posts set, so target rows
		// for non-selected post types remain untouched (additive upsert).
		//
		// `asenha_cfgroup_values_for_terms` mirrors the `termmeta` pattern:
		// scope rows by `term_id IN (scoped_term_ids)`. When no scoped term
		// IDs are present (e.g. taxonomies filter not enabled) we skip the
		// scoped branch entirely and let the outer swap loop wholesale-swap
		// the temp table — matching termmeta's semantics.

		if ( ! empty( $cfgroup_values_temp_info['temp_name'] ) && ! empty( $cfgroup_values_temp_info['original_name'] ) ) {
			$cfv_temp_name     = sanitize_text_field( (string) $cfgroup_values_temp_info['temp_name'] );
			$cfv_original_name = sanitize_text_field( (string) $cfgroup_values_temp_info['original_name'] );
			$safe_cfv_original = '`' . str_replace( '`', '``', $cfv_original_name ) . '`';

			$delete_cfv_sql = "DELETE FROM {$safe_cfv_original} WHERE post_id IN (SELECT ID FROM {$safe_posts_original} WHERE {$scope_sql})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! empty( $scope_args ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$deleted_cfv = $wpdb->query( $wpdb->prepare( $delete_cfv_sql, $scope_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$deleted_cfv = $wpdb->query( $delete_cfv_sql );
			}
			if ( false === $deleted_cfv ) {
				return new WP_Error( 'scoped_cfgroup_values_delete_failed', __( 'Failed deleting scoped asenha_cfgroup_values rows.', 'admin-site-enhancements' ) );
			}
			$stats['cfgroup_values_deleted'] = (int) $deleted_cfv;

			$postmeta_temp_name     = isset( $postmeta_temp_info['temp_name'] ) ? sanitize_text_field( (string) $postmeta_temp_info['temp_name'] ) : '';
			$postmeta_original_name = isset( $postmeta_temp_info['original_name'] ) ? sanitize_text_field( (string) $postmeta_temp_info['original_name'] ) : '';
			if ( '' === $postmeta_temp_name || '' === $postmeta_original_name ) {
				return new WP_Error( 'scoped_cfgroup_values_missing_postmeta', __( 'Scoped asenha_cfgroup_values finalize is missing postmeta table info.', 'admin-site-enhancements' ) );
			}

			$remap_cfv = $this->normalize_scoped_post_id_remap( $scoped_id_remap );
			$fk_expr   = $this->get_scoped_fk_id_sql_expression( $remap_cfv, 'src', 'post_id' );

			// Keep the posts scope inside a single-table subquery so bare
			// `ID` predicates never collide with the cfgroup value `src.id`.
			$inserted_cfv = $this->insert_scoped_cfgroup_value_rows(
				array(
					'cfv_temp'      => $cfv_temp_name,
					'cfv_original'  => $cfv_original_name,
					'meta_temp'     => $postmeta_temp_name,
					'meta_original' => $postmeta_original_name,
					'object_id_col' => 'post_id',
					'id_remap'      => $remap_cfv,
					'where_sql'     => "{$fk_expr} IN (SELECT ID FROM {$safe_posts_original} WHERE {$scope_for_insert_sql})",
					'where_args'    => $scope_for_insert_args,
					'error_code'    => 'scoped_cfgroup_values_insert_failed',
					'error_message' => __( 'Failed inserting scoped asenha_cfgroup_values rows.', 'admin-site-enhancements' ),
					'log_label'     => 'Scoped cfgroup_values INSERT failed',
				)
			);
			if ( is_wp_error( $inserted_cfv ) ) {
				return $inserted_cfv;
			}
			$stats['cfgroup_values_inserted']       = (int) $inserted_cfv;
			$stats['cfgroup_values_table_included'] = true;
			$handled_temp_tables[]                  = $cfv_temp_name;
		}

		if ( ! empty( $cfgroup_values_for_terms_temp_info['temp_name'] ) && ! empty( $cfgroup_values_for_terms_temp_info['original_name'] ) && ! empty( $scoped_term_ids ) ) {
			$cfvt_temp_name     = sanitize_text_field( (string) $cfgroup_values_for_terms_temp_info['temp_name'] );
			$cfvt_original_name = sanitize_text_field( (string) $cfgroup_values_for_terms_temp_info['original_name'] );
			$safe_cfvt_original = '`' . str_replace( '`', '``', $cfvt_original_name ) . '`';

			$placeholders = implode( ', ', array_fill( 0, count( $scoped_term_ids ), '%d' ) );

			$delete_cfvt_sql = "DELETE FROM {$safe_cfvt_original} WHERE term_id IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$deleted_cfvt = $wpdb->query( $wpdb->prepare( $delete_cfvt_sql, $scoped_term_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( false === $deleted_cfvt ) {
				return new WP_Error( 'scoped_cfgroup_values_for_terms_delete_failed', __( 'Failed deleting scoped asenha_cfgroup_values_for_terms rows.', 'admin-site-enhancements' ) );
			}
			$stats['cfgroup_values_for_terms_deleted'] = (int) $deleted_cfvt;

			$termmeta_temp_name     = isset( $termmeta_temp_info['temp_name'] ) ? sanitize_text_field( (string) $termmeta_temp_info['temp_name'] ) : '';
			$termmeta_original_name = isset( $termmeta_temp_info['original_name'] ) ? sanitize_text_field( (string) $termmeta_temp_info['original_name'] ) : '';
			if ( '' === $termmeta_temp_name || '' === $termmeta_original_name ) {
				return new WP_Error( 'scoped_cfgroup_values_for_terms_missing_termmeta', __( 'Scoped asenha_cfgroup_values_for_terms finalize is missing termmeta table info.', 'admin-site-enhancements' ) );
			}

			$inserted_cfvt = $this->insert_scoped_cfgroup_value_rows(
				array(
					'cfv_temp'      => $cfvt_temp_name,
					'cfv_original'  => $cfvt_original_name,
					'meta_temp'     => $termmeta_temp_name,
					'meta_original' => $termmeta_original_name,
					'object_id_col' => 'term_id',
					'id_remap'      => array(),
					'where_sql'     => '',
					'where_args'    => array(),
					'error_code'    => 'scoped_cfgroup_values_for_terms_insert_failed',
					'error_message' => __( 'Failed inserting scoped asenha_cfgroup_values_for_terms rows.', 'admin-site-enhancements' ),
					'log_label'     => 'Scoped cfgroup_values_for_terms INSERT failed',
				)
			);
			if ( is_wp_error( $inserted_cfvt ) ) {
				return $inserted_cfvt;
			}
			$stats['cfgroup_values_for_terms_inserted']       = (int) $inserted_cfvt;
			$stats['cfgroup_values_for_terms_table_included'] = true;
			$handled_temp_tables[]                            = $cfvt_temp_name;
		}

		if ( $this->is_scoped_terms_active() ) {
			if ( empty( $scoped_term_taxonomy_ids ) && ! empty( $term_taxonomy_temp_info['temp_name'] ) ) {
				$handled_temp_tables[] = sanitize_text_field( (string) $term_taxonomy_temp_info['temp_name'] );
			}
			if ( empty( $scoped_term_ids ) && ! empty( $terms_temp_info['temp_name'] ) ) {
				$handled_temp_tables[] = sanitize_text_field( (string) $terms_temp_info['temp_name'] );
			}
			if ( empty( $scoped_term_ids ) && ! empty( $termmeta_temp_info['temp_name'] ) ) {
				$handled_temp_tables[] = sanitize_text_field( (string) $termmeta_temp_info['temp_name'] );
			}
			if ( empty( $scoped_term_ids ) && ! empty( $cfgroup_values_for_terms_temp_info['temp_name'] ) ) {
				$handled_temp_tables[] = sanitize_text_field( (string) $cfgroup_values_for_terms_temp_info['temp_name'] );
			}
		}

		$term_taxonomy_ids_to_recount = $this->merge_term_taxonomy_ids_to_recount(
			$term_taxonomy_ids_to_recount,
			$scoped_term_taxonomy_ids
		);
		$default_category_tt_id = $this->get_default_category_term_taxonomy_id();
		if ( $default_category_tt_id > 0 ) {
			$term_taxonomy_ids_to_recount = $this->merge_term_taxonomy_ids_to_recount(
				$term_taxonomy_ids_to_recount,
				array( $default_category_tt_id )
			);
		}
		$stats['term_counts_refreshed'] = $this->refresh_scoped_term_counts( $term_taxonomy_ids_to_recount );

		foreach ( array_unique( $handled_temp_tables ) as $temp_name ) {
			$safe_temp = '`' . str_replace( '`', '``', $temp_name ) . '`';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$dropped = $wpdb->query( "DROP TABLE IF EXISTS {$safe_temp}" );
			if ( false === $dropped ) {
				return new WP_Error( 'scoped_temp_drop_failed', __( 'Failed cleaning up scoped temporary tables.', 'admin-site-enhancements' ) );
			}
		}

		return array(
			'handled_temp_tables' => array_unique( $handled_temp_tables ),
			'tables_finalized'    => count( array_unique( $handled_temp_tables ) ),
			'stats'               => $stats,
		);
	}

	/**
	 * Normalize the ASE Custom Post Type Definitions scope payload.
	 *
	 * Returns an array with `mode` in (`all`, `selected`, `except`) and
	 * `selected_slugs` as an array of sanitized, non-empty cpt_key values.
	 * An empty selection under `selected` or `except` collapses to `all`,
	 * matching server-side enforcement.
	 *
	 * @param array $asenha_cpt_defs_scope Raw scope payload.
	 * @return array{mode:string,selected_slugs:array<int,string>}
	 */
	private function normalize_asenha_cpt_defs_scope( $asenha_cpt_defs_scope ) {
		$mode = 'all';
		$slugs = array();

		if ( is_array( $asenha_cpt_defs_scope ) ) {
			if ( isset( $asenha_cpt_defs_scope['mode'] ) && is_string( $asenha_cpt_defs_scope['mode'] ) ) {
				$raw_mode = sanitize_key( $asenha_cpt_defs_scope['mode'] );
				if ( in_array( $raw_mode, array( 'all', 'selected', 'except' ), true ) ) {
					$mode = $raw_mode;
				}
			}

			if ( isset( $asenha_cpt_defs_scope['selected_slugs'] ) && is_array( $asenha_cpt_defs_scope['selected_slugs'] ) ) {
				foreach ( $asenha_cpt_defs_scope['selected_slugs'] as $slug ) {
					$clean = sanitize_key( (string) $slug );
					if ( '' !== $clean ) {
						$slugs[] = $clean;
					}
				}
				$slugs = array_values( array_unique( $slugs ) );
			}
		}

		if ( 'all' !== $mode && empty( $slugs ) ) {
			$mode = 'all';
		}

		return array(
			'mode'           => $mode,
			'selected_slugs' => $slugs,
		);
	}

	/**
	 * Normalize the ASE Custom Taxonomy Definitions scope payload.
	 *
	 * Structurally identical to normalize_asenha_cpt_defs_scope(), but kept as
	 * a separate helper for clarity (and to allow future divergence such as
	 * per-taxonomy sanitization). Returns { mode, selected_slugs } where slugs
	 * are ctax_key values.
	 *
	 * @param array $asenha_ctax_defs_scope Raw scope payload.
	 * @return array{mode:string,selected_slugs:array<int,string>}
	 */
	private function normalize_asenha_ctax_defs_scope( $asenha_ctax_defs_scope ) {
		$mode  = 'all';
		$slugs = array();

		if ( is_array( $asenha_ctax_defs_scope ) ) {
			if ( isset( $asenha_ctax_defs_scope['mode'] ) && is_string( $asenha_ctax_defs_scope['mode'] ) ) {
				$raw_mode = sanitize_key( $asenha_ctax_defs_scope['mode'] );
				if ( in_array( $raw_mode, array( 'all', 'selected', 'except' ), true ) ) {
					$mode = $raw_mode;
				}
			}

			if ( isset( $asenha_ctax_defs_scope['selected_slugs'] ) && is_array( $asenha_ctax_defs_scope['selected_slugs'] ) ) {
				foreach ( $asenha_ctax_defs_scope['selected_slugs'] as $slug ) {
					$clean = sanitize_key( (string) $slug );
					if ( '' !== $clean ) {
						$slugs[] = $clean;
					}
				}
				$slugs = array_values( array_unique( $slugs ) );
			}
		}

		if ( 'all' !== $mode && empty( $slugs ) ) {
			$mode = 'all';
		}

		return array(
			'mode'           => $mode,
			'selected_slugs' => $slugs,
		);
	}

	/**
	 * Normalize the ASE Custom Field Group Definitions scope payload.
	 *
	 * Structurally identical to normalize_asenha_ctax_defs_scope(), but kept as
	 * a separate helper for clarity. Returns { mode, selected_slugs } where
	 * slugs are asenha_cfgroup `post_name` values (not postmeta-derived keys).
	 *
	 * @param array $asenha_cfgroup_defs_scope Raw scope payload.
	 * @return array{mode:string,selected_slugs:array<int,string>}
	 */
	private function normalize_asenha_cfgroup_defs_scope( $asenha_cfgroup_defs_scope ) {
		$mode  = 'all';
		$slugs = array();

		if ( is_array( $asenha_cfgroup_defs_scope ) ) {
			if ( isset( $asenha_cfgroup_defs_scope['mode'] ) && is_string( $asenha_cfgroup_defs_scope['mode'] ) ) {
				$raw_mode = sanitize_key( $asenha_cfgroup_defs_scope['mode'] );
				if ( in_array( $raw_mode, array( 'all', 'selected', 'except' ), true ) ) {
					$mode = $raw_mode;
				}
			}

			if ( isset( $asenha_cfgroup_defs_scope['selected_slugs'] ) && is_array( $asenha_cfgroup_defs_scope['selected_slugs'] ) ) {
				foreach ( $asenha_cfgroup_defs_scope['selected_slugs'] as $slug ) {
					$clean = sanitize_key( (string) $slug );
					if ( '' !== $clean ) {
						$slugs[] = $clean;
					}
				}
				$slugs = array_values( array_unique( $slugs ) );
			}
		}

		if ( 'all' !== $mode && empty( $slugs ) ) {
			$mode = 'all';
		}

		return array(
			'mode'           => $mode,
			'selected_slugs' => $slugs,
		);
	}

	/**
	 * Derive the postmeta table name that pairs with a given posts table.
	 *
	 * Preserves multisite prefixes (e.g. `wp_2_posts` -> `wp_2_postmeta`).
	 * Falls back to `$wpdb->postmeta` when the input cannot be normalized.
	 *
	 * @param string $posts_table_name Safe posts table name.
	 * @return string
	 */
	private function get_related_postmeta_table_name( $posts_table_name ) {
		global $wpdb;

		$posts_table_name = sanitize_text_field( (string) $posts_table_name );
		if ( '' === $posts_table_name ) {
			return $wpdb->postmeta;
		}

		$candidate = preg_replace( '/posts$/', 'postmeta', $posts_table_name );
		if ( is_string( $candidate ) && '' !== $candidate && $candidate !== $posts_table_name ) {
			return $candidate;
		}

		return $wpdb->postmeta;
	}

	/**
	 * Append an ASE Custom Post Type Definitions restriction to a scope result.
	 *
	 * When the definitions filter mode is `selected` or `except`, this
	 * injects an AND-clause that limits `post_type='asenha_cpt'` rows to
	 * those whose `cpt_key` postmeta value is (or is not) in the selected
	 * slug list. Non-`asenha_cpt` rows are left untouched.
	 *
	 * @param array  $scope                 Scope payload from build_post_type_scope_sql().
	 * @param array  $asenha_cpt_defs_scope Normalized definitions scope.
	 * @param string $posts_table_name      Posts table name (used to derive postmeta).
	 * @return array
	 */
	private function apply_asenha_cpt_defs_scope( $scope, $asenha_cpt_defs_scope, $posts_table_name ) {
		$result = $this->apply_asenha_cpt_defs_scope_raw( $scope, $asenha_cpt_defs_scope, $posts_table_name );

		// Automatically chain the ASE Custom Taxonomy Definitions restriction
		// whenever build_post_type_scope_sql() has stashed a pending scope. This
		// lets every existing `return apply_asenha_cpt_defs_scope(...)` call
		// site pick up the ctax restriction without changing its arguments.
		if ( isset( $this->pending_asenha_ctax_defs_scope ) && is_array( $this->pending_asenha_ctax_defs_scope ) ) {
			$result = $this->apply_asenha_ctax_defs_scope( $result, $this->pending_asenha_ctax_defs_scope, $posts_table_name );
		}

		// Additionally chain the ASE Custom Field Group Definitions restriction
		// whenever build_post_type_scope_sql() has stashed a pending scope, so
		// every internal `return apply_asenha_cpt_defs_scope(...)` call site
		// picks up the cfgroup restriction as well.
		if ( isset( $this->pending_asenha_cfgroup_defs_scope ) && is_array( $this->pending_asenha_cfgroup_defs_scope ) ) {
			$result = $this->apply_asenha_cfgroup_defs_scope( $result, $this->pending_asenha_cfgroup_defs_scope, $posts_table_name );
		}

		return $result;
	}

	/**
	 * Core implementation of the ASE CPT definitions restriction, without the
	 * ctax-defs chaining. Kept as a separate helper so apply_asenha_cpt_defs_scope()
	 * can post-process its result and chain the ctax restriction exactly once.
	 *
	 * @param array  $scope                 Scope payload from build_post_type_scope_sql().
	 * @param array  $asenha_cpt_defs_scope Normalized definitions scope.
	 * @param string $posts_table_name      Posts table name (used to derive postmeta).
	 * @return array
	 */
	private function apply_asenha_cpt_defs_scope_raw( $scope, $asenha_cpt_defs_scope, $posts_table_name ) {
		if ( ! is_array( $scope ) ) {
			return $scope;
		}

		$defs_mode  = isset( $asenha_cpt_defs_scope['mode'] ) ? (string) $asenha_cpt_defs_scope['mode'] : 'all';
		$defs_slugs = isset( $asenha_cpt_defs_scope['selected_slugs'] ) ? (array) $asenha_cpt_defs_scope['selected_slugs'] : array();
		if ( 'all' === $defs_mode || empty( $defs_slugs ) ) {
			return $scope;
		}

		$postmeta_table = $this->get_related_postmeta_table_name( $posts_table_name );
		$safe_postmeta  = '`' . str_replace( '`', '``', $postmeta_table ) . '`';
		$placeholders   = implode( ', ', array_fill( 0, count( $defs_slugs ), '%s' ) );
		$in_or_not_in   = 'selected' === $defs_mode ? 'IN' : 'NOT IN';

		$restriction = "(post_type <> %s OR ID {$in_or_not_in} (SELECT pm.post_id FROM {$safe_postmeta} pm WHERE pm.meta_key = %s AND pm.meta_value IN ({$placeholders})))";
		$restriction_args = array_merge( array( 'asenha_cpt', 'cpt_key' ), $defs_slugs );

		$existing_sql  = isset( $scope['condition_sql'] ) ? (string) $scope['condition_sql'] : '';
		$existing_args = isset( $scope['args'] ) ? (array) $scope['args'] : array();

		if ( '' === $existing_sql ) {
			return array(
				'condition_sql' => $restriction,
				'args'          => $restriction_args,
			);
		}

		return array(
			'condition_sql' => '(' . $existing_sql . ' AND ' . $restriction . ')',
			'args'          => array_merge( $existing_args, $restriction_args ),
		);
	}

	/**
	 * Append an ASE Custom Taxonomy Definitions restriction to a scope result.
	 *
	 * When the definitions filter mode is `selected` or `except`, this
	 * injects an AND-clause that limits `post_type='asenha_ctax'` rows to
	 * those whose `ctax_key` postmeta value is (or is not) in the selected
	 * slug list. Non-`asenha_ctax` rows are left untouched.
	 *
	 * @param array  $scope                  Scope payload from build_post_type_scope_sql().
	 * @param array  $asenha_ctax_defs_scope Normalized definitions scope.
	 * @param string $posts_table_name       Posts table name (used to derive postmeta).
	 * @return array
	 */
	private function apply_asenha_ctax_defs_scope( $scope, $asenha_ctax_defs_scope, $posts_table_name ) {
		if ( ! is_array( $scope ) ) {
			return $scope;
		}

		$defs_mode  = isset( $asenha_ctax_defs_scope['mode'] ) ? (string) $asenha_ctax_defs_scope['mode'] : 'all';
		$defs_slugs = isset( $asenha_ctax_defs_scope['selected_slugs'] ) ? (array) $asenha_ctax_defs_scope['selected_slugs'] : array();
		if ( 'all' === $defs_mode || empty( $defs_slugs ) ) {
			return $scope;
		}

		$postmeta_table = $this->get_related_postmeta_table_name( $posts_table_name );
		$safe_postmeta  = '`' . str_replace( '`', '``', $postmeta_table ) . '`';
		$placeholders   = implode( ', ', array_fill( 0, count( $defs_slugs ), '%s' ) );
		$in_or_not_in   = 'selected' === $defs_mode ? 'IN' : 'NOT IN';

		$restriction      = "(post_type <> %s OR ID {$in_or_not_in} (SELECT pm.post_id FROM {$safe_postmeta} pm WHERE pm.meta_key = %s AND pm.meta_value IN ({$placeholders})))";
		$restriction_args = array_merge( array( 'asenha_ctax', 'ctax_key' ), $defs_slugs );

		$existing_sql  = isset( $scope['condition_sql'] ) ? (string) $scope['condition_sql'] : '';
		$existing_args = isset( $scope['args'] ) ? (array) $scope['args'] : array();

		if ( '' === $existing_sql ) {
			return array(
				'condition_sql' => $restriction,
				'args'          => $restriction_args,
			);
		}

		return array(
			'condition_sql' => '(' . $existing_sql . ' AND ' . $restriction . ')',
			'args'          => array_merge( $existing_args, $restriction_args ),
		);
	}

	/**
	 * Append an ASE Custom Field Group Definitions restriction to a scope result.
	 *
	 * When the definitions filter mode is `selected` or `except`, this
	 * injects an AND-clause that limits `post_type='asenha_cfgroup'` rows
	 * directly on `post_name` (not a postmeta subquery like CPT/CTAX), since
	 * cfgroup group identity lives entirely in the posts table. Non-
	 * `asenha_cfgroup` rows are left untouched.
	 *
	 * @param array  $scope                     Scope payload from build_post_type_scope_sql().
	 * @param array  $asenha_cfgroup_defs_scope Normalized definitions scope.
	 * @param string $posts_table_name          Posts table name (kept for signature symmetry).
	 * @return array
	 */
	private function apply_asenha_cfgroup_defs_scope( $scope, $asenha_cfgroup_defs_scope, $posts_table_name ) {
		unset( $posts_table_name );

		if ( ! is_array( $scope ) ) {
			return $scope;
		}

		$defs_mode  = isset( $asenha_cfgroup_defs_scope['mode'] ) ? (string) $asenha_cfgroup_defs_scope['mode'] : 'all';
		$defs_slugs = isset( $asenha_cfgroup_defs_scope['selected_slugs'] ) ? (array) $asenha_cfgroup_defs_scope['selected_slugs'] : array();
		if ( 'all' === $defs_mode || empty( $defs_slugs ) ) {
			return $scope;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $defs_slugs ), '%s' ) );
		$in_or_not_in = 'selected' === $defs_mode ? 'IN' : 'NOT IN';

		$restriction      = "(post_type <> %s OR post_name {$in_or_not_in} ({$placeholders}))";
		$restriction_args = array_merge( array( 'asenha_cfgroup' ), $defs_slugs );

		$existing_sql  = isset( $scope['condition_sql'] ) ? (string) $scope['condition_sql'] : '';
		$existing_args = isset( $scope['args'] ) ? (array) $scope['args'] : array();

		if ( '' === $existing_sql ) {
			return array(
				'condition_sql' => $restriction,
				'args'          => $restriction_args,
			);
		}

		return array(
			'condition_sql' => '(' . $existing_sql . ' AND ' . $restriction . ')',
			'args'          => array_merge( $existing_args, $restriction_args ),
		);
	}

	/**
	 * Normalize the provider-owned scope used by SQL predicates.
	 *
	 * @param array $provider_scope Raw provider scope.
	 * @return array
	 */
	private function normalize_provider_scope( $provider_scope ) {
		if ( ! is_array( $provider_scope ) ) {
			return array();
		}
		$provider = isset( $provider_scope['provider'] ) ? sanitize_key( $provider_scope['provider'] ) : '';
		if ( 'wordpress_core' === $provider ) {
			$definition_post_types = array();
			$contributors          = array();
			foreach ( isset( $provider_scope['contributors'] ) && is_array( $provider_scope['contributors'] ) ? $provider_scope['contributors'] : array() as $contributor_id => $contributor_scope ) {
				$contributor_id = sanitize_key( $contributor_id );
				if ( ! in_array( $contributor_id, array( 'acf', 'meta_box' ), true ) || ! is_array( $contributor_scope ) ) {
					continue;
				}
				$normalized_contributor = $this->normalize_provider_scope(
					array(
						'provider'              => $contributor_id,
						'definition_post_types' => isset( $contributor_scope['definition_post_types'] ) ? $contributor_scope['definition_post_types'] : array(),
					)
				);
				if ( empty( $normalized_contributor ) ) {
					continue;
				}
				$contributors[ $contributor_id ] = $normalized_contributor;
				foreach ( isset( $normalized_contributor['definition_post_types'] ) ? $normalized_contributor['definition_post_types'] : array() as $post_type => $keys ) {
					$definition_post_types[ $post_type ] = array_values(
						array_unique(
							array_merge(
								isset( $definition_post_types[ $post_type ] ) ? $definition_post_types[ $post_type ] : array(),
								(array) $keys
							)
						)
					);
				}
			}
			return array(
				'provider'              => $provider,
				'definition_post_types' => $definition_post_types,
				'ase_cct_required'      => ! empty( $provider_scope['ase_cct_required'] ),
				'contributors'          => $contributors,
			);
		}
		if ( ! in_array( $provider, array( 'acf', 'meta_box' ), true ) ) {
			return array();
		}

		$definitions = array();
		$allowed_definition_types = 'meta_box' === $provider
			? array( 'meta-box', 'mb-post-type', 'mb-taxonomy' )
			: array( 'acf-post-type', 'acf-taxonomy', 'acf-field-group', 'acf-field' );
		foreach ( isset( $provider_scope['definition_post_types'] ) && is_array( $provider_scope['definition_post_types'] ) ? $provider_scope['definition_post_types'] : array() as $post_type => $keys ) {
			$post_type = sanitize_key( $post_type );
			if ( '' === $post_type || ! in_array( $post_type, $allowed_definition_types, true ) ) {
				continue;
			}
			$normalized_keys = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_key', (array) $keys )
					)
				)
			);
			$definitions[ $post_type ] = $normalized_keys;
		}

		return array(
			'provider'              => $provider,
			'definition_post_types' => $definitions,
		);
	}

	/**
	 * Restrict provider-owned definition rows to stable definition keys.
	 *
	 * @param array $scope          Existing SQL condition/args.
	 * @param array $provider_scope Normalized provider scope.
	 * @return array|WP_Error
	 */
	private function apply_provider_scope( $scope, $provider_scope ) {
		if ( is_wp_error( $scope ) || empty( $provider_scope ) || ! is_array( $scope ) ) {
			return $scope;
		}

		$definitions = isset( $provider_scope['definition_post_types'] ) && is_array( $provider_scope['definition_post_types'] )
			? $provider_scope['definition_post_types']
			: array();
		$normalized_provider = isset( $provider_scope['provider'] ) ? sanitize_key( $provider_scope['provider'] ) : '';
		if ( 'wordpress_core' === $normalized_provider ) {
			$internal_types = array(
				'acf-post-type',
				'acf-taxonomy',
				'acf-field-group',
				'acf-field',
				'meta-box',
				'mb-post-type',
				'mb-taxonomy',
			);
		} elseif ( 'meta_box' === $normalized_provider ) {
			$internal_types = array( 'meta-box', 'mb-post-type', 'mb-taxonomy' );
		} else {
			$internal_types = array( 'acf-post-type', 'acf-taxonomy', 'acf-field-group', 'acf-field' );
		}
		$clauses = array();
		$args    = array();

		$internal_placeholders = implode( ', ', array_fill( 0, count( $internal_types ), '%s' ) );
		$clauses[] = "post_type NOT IN ({$internal_placeholders})";
		$args      = array_merge( $args, $internal_types );
		foreach ( $internal_types as $post_type ) {
			$keys = isset( $definitions[ $post_type ] ) ? (array) $definitions[ $post_type ] : array();
			if ( empty( $keys ) ) {
				continue;
			}
			$key_placeholders = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
			$clauses[] = "(post_type = %s AND post_name IN ({$key_placeholders}))";
			$args      = array_merge( $args, array( $post_type ), $keys );
		}

		$restriction = '(' . implode( ' OR ', $clauses ) . ')';
		$existing_sql  = isset( $scope['condition_sql'] ) ? (string) $scope['condition_sql'] : '';
		$existing_args = isset( $scope['args'] ) ? (array) $scope['args'] : array();
		return array(
			'condition_sql' => '' === $existing_sql ? $restriction : '(' . $existing_sql . ' AND ' . $restriction . ')',
			'args'          => array_merge( $existing_args, $args ),
		);
	}

	/**
	 * Post types whose rows stay on the mirror delete list in keep mode.
	 *
	 * Content posts are everything else in the selected list, except
	 * revisions and attachments, which have their own keep-mode rules.
	 *
	 * @param array $provider_scope Provider scope, normalized or raw.
	 * @return string[]
	 */
	private function get_posts_definition_post_types( array $provider_scope ) {
		$types = array(
			'asenha_cpt',
			'asenha_ctax',
			'asenha_cfgroup',
			'acf-post-type',
			'acf-taxonomy',
			'acf-field-group',
			'acf-field',
			'meta-box',
			'mb-post-type',
			'mb-taxonomy',
		);
		$normalized = $this->normalize_provider_scope( $provider_scope );
		$definition_map = isset( $normalized['definition_post_types'] ) && is_array( $normalized['definition_post_types'] )
			? $normalized['definition_post_types']
			: array();
		foreach ( array_keys( $definition_map ) as $post_type ) {
			$post_type = sanitize_key( (string) $post_type );
			if ( '' !== $post_type ) {
				$types[] = $post_type;
			}
		}

		return array_values( array_unique( array_filter( array_map( 'sanitize_key', $types ) ) ) );
	}

	/**
	 * Selected content post types for a keep-mode delete.
	 *
	 * @param array $selected_post_types Selected slugs, including revisions and definitions.
	 * @param array $provider_scope      Provider scope.
	 * @return string[]
	 */
	private function get_keep_destination_content_post_types( array $selected_post_types, array $provider_scope ) {
		$definition_types = $this->get_posts_definition_post_types( $provider_scope );
		$content_types    = array();
		foreach ( $this->normalize_sync_post_type_slugs( $selected_post_types ) as $slug ) {
			if ( in_array( $slug, array( 'revision', 'attachment' ), true ) ) {
				continue;
			}
			if ( in_array( $slug, $definition_types, true ) ) {
				continue;
			}
			$content_types[] = $slug;
		}

		return array_values( array_unique( $content_types ) );
	}

	/**
	 * Shrink a mirror delete predicate so destination-only content posts stay.
	 *
	 * Replace mode returns the predicate unchanged. Keep mode still deletes
	 * definition rows and in-scope attachments. A content post is deleted
	 * only when its ID is in the source temp table, and a revision is
	 * deleted only when its parent is one of those source content IDs.
	 *
	 * @param string $scope_sql           Current delete predicate.
	 * @param array  $scope_args          Placeholder values for $scope_sql.
	 * @param string $posts_temp_name     Source posts temp table.
	 * @param array  $selected_post_types Selected post type slugs.
	 * @param array  $provider_scope      Provider scope.
	 * @return array|WP_Error { condition_sql: string, args: array } or WP_Error.
	 */
	private function narrow_delete_scope_for_kept_destination_posts( $scope_sql, array $scope_args, $posts_temp_name, array $selected_post_types, array $provider_scope ) {
		$scope_sql = (string) $scope_sql;
		if ( 'keep' !== $this->get_posts_destination_mode() || '' === $scope_sql ) {
			return array(
				'condition_sql' => $scope_sql,
				'args'          => $scope_args,
			);
		}

		$posts_temp_name = sanitize_text_field( (string) $posts_temp_name );
		if ( '' === $posts_temp_name ) {
			return new WP_Error( 'scoped_keep_missing_temp_posts', __( 'Keep mode needs the source posts table to decide which destination posts to delete.', 'admin-site-enhancements' ) );
		}

		$definition_types = $this->get_posts_definition_post_types( $provider_scope );
		$content_types    = $this->get_keep_destination_content_post_types( $selected_post_types, $provider_scope );
		$safe_temp        = '`' . str_replace( '`', '``', $posts_temp_name ) . '`';
		$branches         = array();
		$args             = array();

		if ( ! empty( $definition_types ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $definition_types ), '%s' ) );
			$branches[]   = "post_type IN ({$placeholders})";
			$args         = array_merge( $args, $definition_types );
		}

		$branches[] = 'post_type = %s';
		$args[]     = 'attachment';

		if ( ! empty( $content_types ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $content_types ), '%s' ) );
			$branches[]   = "(post_type IN ({$placeholders}) AND ID IN (SELECT keep_src.ID FROM {$safe_temp} keep_src WHERE keep_src.post_type IN ({$placeholders})))";
			$args         = array_merge( $args, $content_types, $content_types );
			$branches[]   = "(post_type = %s AND post_parent IN (SELECT keep_parent.ID FROM {$safe_temp} keep_parent WHERE keep_parent.post_type IN ({$placeholders})))";
			$args[]       = 'revision';
			$args         = array_merge( $args, $content_types );
		}

		return array(
			'condition_sql' => '(' . $scope_sql . ') AND (' . implode( ' OR ', $branches ) . ')',
			'args'          => array_merge( $scope_args, $args ),
		);
	}

	/**
	 * Build a SQL post_type condition for scoped finalization.
	 *
	 * When $scoped_attachment_ids is non-empty, the `attachment` post type
	 * branch is restricted to rows with ID IN ($scoped_attachment_ids),
	 * which powers the "Only files used by selected posts" media sync mode.
	 *
	 * When $asenha_cpt_defs_scope mode is `selected` or `except`, the
	 * `asenha_cpt` branch is further restricted to rows whose `cpt_key`
	 * postmeta value is (or is not) in the selected slug list.
	 *
	 * When $asenha_ctax_defs_scope mode is `selected` or `except`, the
	 * `asenha_ctax` branch is further restricted to rows whose `ctax_key`
	 * postmeta value is (or is not) in the selected slug list. The
	 * restriction is applied automatically after every internal
	 * apply_asenha_cpt_defs_scope() call via a stashed instance property.
	 *
	 * @param string $post_types_filter_mode Post type filter mode.
	 * @param array  $selected_post_types Selected post type slugs.
	 * @param string $posts_table_name Optional posts table used for revision parent scoping.
	 * @param int[]  $scoped_attachment_ids Optional attachment IDs to restrict the attachment branch to.
	 * @param array  $asenha_cpt_defs_scope Optional ASE CPT definitions scope with keys `mode` and `selected_slugs`.
	 * @param array  $asenha_ctax_defs_scope Optional ASE Custom Taxonomy definitions scope with keys `mode` and `selected_slugs`.
	 * @param array  $asenha_cfgroup_defs_scope Optional ASE Custom Field Group definitions scope with keys `mode` and `selected_slugs`.
	 * @return array|WP_Error
	 */
	private function build_post_type_scope_sql( $post_types_filter_mode, $selected_post_types, $posts_table_name = '', $scoped_attachment_ids = array(), $asenha_cpt_defs_scope = array(), $asenha_ctax_defs_scope = array(), $asenha_cfgroup_defs_scope = array(), $provider_scope = array() ) {
		$normalized_ctax_defs_scope    = $this->normalize_asenha_ctax_defs_scope( $asenha_ctax_defs_scope );
		$normalized_cfgroup_defs_scope = $this->normalize_asenha_cfgroup_defs_scope( $asenha_cfgroup_defs_scope );
		$normalized_provider_scope     = $this->normalize_provider_scope( $provider_scope );
		$previous_pending_ctax         = $this->pending_asenha_ctax_defs_scope;
		$previous_pending_cfgroup      = $this->pending_asenha_cfgroup_defs_scope;
		$previous_pending_provider     = $this->pending_provider_scope;
		$this->pending_asenha_ctax_defs_scope    = $normalized_ctax_defs_scope;
		$this->pending_asenha_cfgroup_defs_scope = $normalized_cfgroup_defs_scope;
		$this->pending_provider_scope            = $normalized_provider_scope;

		try {
			$result = $this->build_post_type_scope_sql_inner( $post_types_filter_mode, $selected_post_types, $posts_table_name, $scoped_attachment_ids, $asenha_cpt_defs_scope );
			return $this->apply_provider_scope( $result, $normalized_provider_scope );
		} finally {
			$this->pending_asenha_ctax_defs_scope    = $previous_pending_ctax;
			$this->pending_asenha_cfgroup_defs_scope = $previous_pending_cfgroup;
			$this->pending_provider_scope            = $previous_pending_provider;
		}
	}

	/**
	 * Inner implementation of build_post_type_scope_sql().
	 *
	 * Kept private so the public wrapper can stash the pending ctax-defs scope
	 * on the instance and guarantee cleanup via try/finally. All existing
	 * `return $this->apply_asenha_cpt_defs_scope(...)` call sites inside this
	 * method automatically chain the ctax restriction through that stash.
	 *
	 * @param string $post_types_filter_mode Post type filter mode.
	 * @param array  $selected_post_types Selected post type slugs.
	 * @param string $posts_table_name Optional posts table used for revision parent scoping.
	 * @param int[]  $scoped_attachment_ids Optional attachment IDs to restrict the attachment branch to.
	 * @param array  $asenha_cpt_defs_scope Optional ASE CPT definitions scope with keys `mode` and `selected_slugs`.
	 * @return array|WP_Error
	 */
	private function build_post_type_scope_sql_inner( $post_types_filter_mode, $selected_post_types, $posts_table_name = '', $scoped_attachment_ids = array(), $asenha_cpt_defs_scope = array() ) {
		global $wpdb;

		$post_types_filter_mode = $this->normalize_post_types_filter_mode( $post_types_filter_mode );
		$selected_post_types    = $this->normalize_sync_post_type_slugs( $selected_post_types );
		$posts_table_name       = sanitize_text_field( (string) $posts_table_name );
		if ( '' === $posts_table_name ) {
			$posts_table_name = $wpdb->posts;
		}
		$safe_posts_table    = '`' . str_replace( '`', '``', $posts_table_name ) . '`';
		$revision_post_type  = 'revision';
		$attachment_post_type = 'attachment';
		$has_revision_filter = in_array( $revision_post_type, $selected_post_types, true );
		$parent_post_types   = array_values( array_diff( $selected_post_types, array( $revision_post_type ) ) );
		$has_attachment_filter = in_array( $attachment_post_type, $selected_post_types, true );

		// Normalize scoped attachment ID list (integers, unique, positive).
		$scoped_attachment_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', (array) $scoped_attachment_ids ),
					function( $id ) {
						return $id > 0;
					}
				)
			)
		);
		$use_scoped_attachments = ! empty( $scoped_attachment_ids );

		$normalized_defs_scope = $this->normalize_asenha_cpt_defs_scope( $asenha_cpt_defs_scope );

		if ( 'all' === $post_types_filter_mode ) {
			// 'all' top mode coerces the definitions filter to 'all' upstream,
			// so the defs wrapper is effectively a no-op here.
			return $this->apply_asenha_cpt_defs_scope(
				array(
					'condition_sql' => '',
					'args'          => array(),
				),
				$normalized_defs_scope,
				$posts_table_name
			);
		}

		if ( 'selected' === $post_types_filter_mode && empty( $selected_post_types ) ) {
			return new WP_Error( 'invalid_selected_post_types', __( 'Please select at least one post type for scoped replacement.', 'admin-site-enhancements' ) );
		}

		if ( 'except' === $post_types_filter_mode && empty( $selected_post_types ) ) {
			return $this->apply_asenha_cpt_defs_scope(
				array(
					'condition_sql' => '',
					'args'          => array(),
				),
				$normalized_defs_scope,
				$posts_table_name
			);
		}

		if ( 'selected' === $post_types_filter_mode ) {
			// Split the attachment slug out so it can be restricted by ID when
			// scoped_attachment_ids is present.
			$non_attachment_parents = $has_attachment_filter && $use_scoped_attachments
				? array_values( array_diff( $parent_post_types, array( $attachment_post_type ) ) )
				: $parent_post_types;
			$attachment_id_placeholders = $use_scoped_attachments
				? implode( ', ', array_fill( 0, count( $scoped_attachment_ids ), '%d' ) )
				: '';

			if ( $has_revision_filter ) {
				// Subquery for revisions' parents: matches parents by the current
				// parent list (non-attachment post types), plus the scoped
				// attachment IDs if both attachment and scoped IDs apply.
				if ( empty( $non_attachment_parents ) && ! ( $has_attachment_filter && $use_scoped_attachments ) ) {
					return $this->apply_asenha_cpt_defs_scope(
						array(
							'condition_sql' => 'post_type = %s',
							'args'          => array( $revision_post_type ),
						),
						$normalized_defs_scope,
						$posts_table_name
					);
				}

				$branches = array();
				$args     = array();

				if ( ! empty( $non_attachment_parents ) ) {
					$placeholders = implode( ', ', array_fill( 0, count( $non_attachment_parents ), '%s' ) );
					$branches[]   = "post_type IN ({$placeholders})";
					$args         = array_merge( $args, $non_attachment_parents );
				}

				if ( $has_attachment_filter ) {
					if ( $use_scoped_attachments ) {
						$branches[] = "(post_type = %s AND ID IN ({$attachment_id_placeholders}))";
						$args       = array_merge( $args, array( $attachment_post_type ), $scoped_attachment_ids );
					} else {
						$branches[] = 'post_type = %s';
						$args[]     = $attachment_post_type;
					}
				}

				// Revision parent subquery: parents include non-attachment types;
				// if scoped attachments are in play, also allow revisions of
				// those specific attachments.
				$parent_branches = array();
				$parent_args     = array();
				if ( ! empty( $non_attachment_parents ) ) {
					$placeholders      = implode( ', ', array_fill( 0, count( $non_attachment_parents ), '%s' ) );
					$parent_branches[] = "scope_parent.post_type IN ({$placeholders})";
					$parent_args       = array_merge( $parent_args, $non_attachment_parents );
				}
				if ( $has_attachment_filter ) {
					if ( $use_scoped_attachments ) {
						$parent_branches[] = "(scope_parent.post_type = %s AND scope_parent.ID IN ({$attachment_id_placeholders}))";
						$parent_args       = array_merge( $parent_args, array( $attachment_post_type ), $scoped_attachment_ids );
					} else {
						$parent_branches[] = 'scope_parent.post_type = %s';
						$parent_args[]     = $attachment_post_type;
					}
				}

				if ( ! empty( $parent_branches ) ) {
					$parent_sql = implode( ' OR ', $parent_branches );
					$branches[] = "(post_type = %s AND post_parent IN (SELECT scope_parent.ID FROM {$safe_posts_table} scope_parent WHERE {$parent_sql}))";
					$args       = array_merge( $args, array( $revision_post_type ), $parent_args );
				} else {
					// Revisions of only attachment types are unusual; drop the branch.
					$args[] = $revision_post_type; // placeholder just in case.
				}

				return $this->apply_asenha_cpt_defs_scope(
					array(
						'condition_sql' => '(' . implode( ' OR ', $branches ) . ')',
						'args'          => $args,
					),
					$normalized_defs_scope,
					$posts_table_name
				);
			}

			// No revisions branch.
			if ( $has_attachment_filter && $use_scoped_attachments ) {
				if ( empty( $non_attachment_parents ) ) {
					return $this->apply_asenha_cpt_defs_scope(
						array(
							'condition_sql' => "(post_type = %s AND ID IN ({$attachment_id_placeholders}))",
							'args'          => array_merge( array( $attachment_post_type ), $scoped_attachment_ids ),
						),
						$normalized_defs_scope,
						$posts_table_name
					);
				}

				$placeholders = implode( ', ', array_fill( 0, count( $non_attachment_parents ), '%s' ) );
				return $this->apply_asenha_cpt_defs_scope(
					array(
						'condition_sql' => "(post_type IN ({$placeholders}) OR (post_type = %s AND ID IN ({$attachment_id_placeholders})))",
						'args'          => array_merge( $non_attachment_parents, array( $attachment_post_type ), $scoped_attachment_ids ),
					),
					$normalized_defs_scope,
					$posts_table_name
				);
			}

			$placeholders = implode( ', ', array_fill( 0, count( $selected_post_types ), '%s' ) );
			return $this->apply_asenha_cpt_defs_scope(
				array(
					'condition_sql' => "post_type IN ({$placeholders})",
					'args'          => $selected_post_types,
				),
				$normalized_defs_scope,
				$posts_table_name
			);
		}

		// except mode.
		// If scoped_attachment_ids is non-empty AND attachment is NOT excluded
		// (i.e. attachment is still in scope), restrict attachment rows to the
		// scoped IDs by AND-ing an additional clause onto the base condition.
		$append_attachment_restriction = $use_scoped_attachments && ! in_array( $attachment_post_type, $selected_post_types, true );

		if ( $has_revision_filter ) {
			$excluded_post_types = $selected_post_types;
			$placeholders        = implode( ', ', array_fill( 0, count( $excluded_post_types ), '%s' ) );
			$base_sql            = "post_type NOT IN ({$placeholders})";
			$args                = $excluded_post_types;

			if ( $append_attachment_restriction ) {
				$attachment_id_placeholders = implode( ', ', array_fill( 0, count( $scoped_attachment_ids ), '%d' ) );
				$base_sql = "({$base_sql} AND (post_type <> %s OR ID IN ({$attachment_id_placeholders})))";
				$args     = array_merge( $args, array( $attachment_post_type ), $scoped_attachment_ids );
			}

			return $this->apply_asenha_cpt_defs_scope(
				array(
					'condition_sql' => $base_sql,
					'args'          => $args,
				),
				$normalized_defs_scope,
				$posts_table_name
			);
		}

		if ( empty( $parent_post_types ) ) {
			if ( $append_attachment_restriction ) {
				$attachment_id_placeholders = implode( ', ', array_fill( 0, count( $scoped_attachment_ids ), '%d' ) );
				return $this->apply_asenha_cpt_defs_scope(
					array(
						'condition_sql' => "(post_type <> %s OR ID IN ({$attachment_id_placeholders}))",
						'args'          => array_merge( array( $attachment_post_type ), $scoped_attachment_ids ),
					),
					$normalized_defs_scope,
					$posts_table_name
				);
			}
			return $this->apply_asenha_cpt_defs_scope(
				array(
					'condition_sql' => '',
					'args'          => array(),
				),
				$normalized_defs_scope,
				$posts_table_name
			);
		}

		$placeholders = implode( ', ', array_fill( 0, count( $parent_post_types ), '%s' ) );
		$base_sql     = "(post_type NOT IN ({$placeholders}) AND (post_type <> %s OR post_parent NOT IN (SELECT scope_parent.ID FROM {$safe_posts_table} scope_parent WHERE scope_parent.post_type IN ({$placeholders}))))";
		$args         = array_merge( $parent_post_types, array( $revision_post_type ), $parent_post_types );

		if ( $append_attachment_restriction ) {
			$attachment_id_placeholders = implode( ', ', array_fill( 0, count( $scoped_attachment_ids ), '%d' ) );
			$base_sql                   = "({$base_sql} AND (post_type <> %s OR ID IN ({$attachment_id_placeholders})))";
			$args                       = array_merge( $args, array( $attachment_post_type ), $scoped_attachment_ids );
		}

		return $this->apply_asenha_cpt_defs_scope(
			array(
				'condition_sql' => $base_sql,
				'args'          => $args,
			),
			$normalized_defs_scope,
			$posts_table_name
		);
	}

	/**
	 * Get all Freemius-related options from the current database.
	 *
	 * Captures license/activation state so it can be restored after
	 * the options table is swapped during sync finalization.
	 *
	 * @return array Array of option rows with option_name, option_value, and autoload.
	 */
	private function get_freemius_options() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$options = $wpdb->get_results(
			"SELECT option_name, option_value, autoload FROM {$wpdb->options}
			 WHERE option_name LIKE 'fs|_%' ESCAPE '|'
			    OR option_name LIKE '|_transient|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_transient|_timeout|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_site|_transient|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_site|_transient|_timeout|_fs%' ESCAPE '|'",
			ARRAY_A
		);

		return ! empty( $options ) ? $options : array();
	}

	/**
	 * Restore preserved Freemius options after table swap.
	 *
	 * Clears any Freemius data that came from the source site's database,
	 * then writes back the destination site's original Freemius options.
	 *
	 * @param array $freemius_options Previously captured Freemius option rows.
	 * @return void
	 */
	private function restore_freemius_options( $freemius_options ) {
		if ( empty( $freemius_options ) ) {
			return;
		}

		global $wpdb;

		// Clear source site's Freemius data that arrived via the table swap.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			"DELETE FROM {$wpdb->options}
			 WHERE option_name LIKE 'fs|_%' ESCAPE '|'
			    OR option_name LIKE '|_transient|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_transient|_timeout|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_site|_transient|_fs%' ESCAPE '|'
			    OR option_name LIKE '|_site|_transient|_timeout|_fs%' ESCAPE '|'"
		);

		// Write back the destination site's original Freemius options.
		foreach ( $freemius_options as $option ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->replace(
				$wpdb->options,
				array(
					'option_name'  => $option['option_name'],
					'option_value' => $option['option_value'],
					'autoload'     => isset( $option['autoload'] ) ? $option['autoload'] : 'yes',
				),
				array( '%s', '%s', '%s' )
			);
		}
	}

	/**
	 * Rollback: drop all temporary sync tables
	 *
	 * @param bool $strict Optional. Return a WP_Error when a temp table cannot
	 *                     be dropped or cleanup verification fails.
	 * @return int|WP_Error Number of temp tables dropped, or a cleanup error.
	 */
	public function rollback_temp_tables( $strict = false ) {
		global $wpdb;

		$temp_tables = $this->get_existing_temp_tables();
		$dropped     = 0;
		$failed      = array();

		foreach ( $temp_tables as $temp_info ) {
			$safe_temp = '`' . str_replace( '`', '``', $temp_info['temp_name'] ) . '`';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$result = $wpdb->query( "DROP TABLE IF EXISTS {$safe_temp}" );
			if ( false !== $result ) {
				$dropped++;
			} else {
				$failed[] = sanitize_text_field( (string) $temp_info['temp_name'] );
			}
		}

		// Also purge any leftover finalize-state transients from a previous
		// chunked-finalize run. Without this cleanup a crashed finalize
		// could leave stale plan state that a subsequent retry would try
		// to resume against temp tables that no longer exist.
		$this->purge_finalize_state_transients();

		if ( $strict && ! empty( $failed ) ) {
			return new WP_Error(
				'sync_temp_cleanup_failed',
				__( 'Could not remove all temporary sync tables.', 'admin-site-enhancements' ),
				array( 'tables' => $failed )
			);
		}

		if ( $strict ) {
			$remaining = $this->get_existing_temp_tables();
			if ( '' !== (string) $wpdb->last_error ) {
				return new WP_Error(
					'sync_temp_cleanup_check_failed',
					__( 'Could not verify temporary sync table cleanup.', 'admin-site-enhancements' )
				);
			}
			if ( ! empty( $remaining ) ) {
				return new WP_Error(
					'sync_temp_cleanup_incomplete',
					__( 'Temporary sync table cleanup was incomplete.', 'admin-site-enhancements' ),
					array( 'tables_remaining' => count( $remaining ) )
				);
			}
		}

		return $dropped;
	}

	/**
	 * List of "known" short table names that the sync pipeline may have
	 * accidentally RENAMEd into a source-prefixed table on the target when
	 * source and target prefixes differed. Used as a strict safety allowlist
	 * for orphan-original-table cleanup to prevent accidentally dropping
	 * unrelated tables that happen to match a non-target prefix.
	 *
	 * @return string[]
	 */
	private function get_known_sync_short_table_names() {
		return array(
			// WordPress core tables.
			'posts',
			'postmeta',
			'terms',
			'termmeta',
			'term_taxonomy',
			'term_relationships',
			'comments',
			'commentmeta',
			'options',
			'users',
			'usermeta',
			'links',
			// ASE plugin tables.
			'asenha_cfgroup_values',
			'asenha_cfgroup_values_for_terms',
			'asenha_backup_logs',
			'asenha_email_delivery',
			'asenha_failed_logins',
			'asenha_user_sessions',
			'asenha_sd_email_delivery_log',
			'asenha_sd_page_access_log',
			'asenha_smart_404_logs',
			'asenha_smart_404_rules',
		);
	}

	/**
	 * Find orphan "original" tables left behind by past cross-prefix syncs
	 *
	 * When source and target prefixes differ (e.g. source `wp_`, target
	 * `iwp888c_`), an older build of the sync pipeline could end up
	 * RENAMEing a source-prefixed temp table (e.g. `sync_wp_posts`) to a
	 * source-prefixed original (e.g. `wp_posts`) on the target. WordPress
	 * never reads those, so the rows effectively disappear. This method
	 * identifies them using a strict allowlist of known sync-relevant short
	 * table names so we cannot accidentally drop unrelated tables.
	 *
	 * @param string $source_prefix_hint Optional. Known source prefix to match (empty = detect any non-target prefix).
	 * @return array[] List of rows each with keys: table_name, short_name, detected_prefix.
	 */
	public function find_orphan_source_prefixed_tables( $source_prefix_hint = '' ) {
		global $wpdb;

		$source_prefix_hint = sanitize_text_field( (string) $source_prefix_hint );

		$known_short_names = $this->get_known_sync_short_table_names();
		$target_prefix     = $wpdb->prefix;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_TYPE = 'BASE TABLE'",
				DB_NAME
			)
		);

		$orphans = array();
		if ( ! empty( $results ) && is_array( $results ) ) {
			foreach ( $results as $table_name ) {
				if ( ! is_string( $table_name ) || '' === $table_name ) {
					continue;
				}

				// Never propose dropping tables that already use the target
				// prefix; those are the legitimate WordPress tables.
				if ( 0 === strpos( $table_name, $target_prefix ) ) {
					continue;
				}

				// Skip the `sync_`-infixed temp tables; rollback_temp_tables()
				// handles those.
				if ( 0 === strpos( $table_name, self::TEMP_PREFIX ) ) {
					continue;
				}

				// Must match the generic `<identifier>_<short_name>` shape.
				if ( ! preg_match( '/^([a-zA-Z0-9]+_)(.+)$/', $table_name, $matches ) ) {
					continue;
				}

				$detected_prefix = $matches[1];
				$short_name      = $matches[2];

				// If a source-prefix hint was supplied, only match that.
				if ( '' !== $source_prefix_hint && $detected_prefix !== $source_prefix_hint ) {
					continue;
				}

				// Strict allowlist: only flag tables whose short_name is a
				// known sync-relevant short name. This avoids dropping any
				// unrelated tables that happen to live in the same DB.
				if ( ! in_array( $short_name, $known_short_names, true ) ) {
					continue;
				}

				$orphans[] = array(
					'table_name'      => $table_name,
					'short_name'      => $short_name,
					'detected_prefix' => $detected_prefix,
				);
			}
		}

		return $orphans;
	}

	/**
	 * Drop orphan tables produced by past cross-prefix syncs
	 *
	 * This is a one-shot recovery action. It requires an explicit
	 * `$confirm = true` argument and can optionally be restricted to a
	 * known source prefix via `$source_prefix_hint`. In dry-run mode the
	 * caller just gets the list of what WOULD be dropped.
	 *
	 * @param bool   $confirm             Must be true to actually drop anything.
	 * @param string $source_prefix_hint  Optional. Only drop tables starting with this prefix.
	 * @param bool   $dry_run             If true, only list what would be dropped (default true).
	 * @return array{orphans:array[],dropped:int,dry_run:bool} Summary of the operation.
	 */
	public function cleanup_orphan_source_prefixed_tables( $confirm = false, $source_prefix_hint = '', $dry_run = true ) {
		global $wpdb;

		$orphans = $this->find_orphan_source_prefixed_tables( $source_prefix_hint );

		$summary = array(
			'orphans' => $orphans,
			'dropped' => 0,
			'dry_run' => (bool) $dry_run,
		);

		if ( true !== $confirm || (bool) $dry_run ) {
			// Treat anything other than explicit confirmation as dry-run.
			$summary['dry_run'] = true;
			return $summary;
		}

		foreach ( $orphans as $orphan ) {
			$safe_name = '`' . str_replace( '`', '``', $orphan['table_name'] ) . '`';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$result = $wpdb->query( "DROP TABLE IF EXISTS {$safe_name}" );
			if ( false !== $result ) {
				$summary['dropped']++;
			}
		}

		return $summary;
	}

	/**
	 * Pull database from a remote site
	 *
	 * Orchestrates the full Pull flow: get tables, create temp tables locally,
	 * fetch chunks, apply find/replace, insert into temp tables, then atomic swap.
	 *
	 * @param string   $sync_id           Unique sync session ID.
	 * @param string   $rest_url          Remote REST URL.
	 * @param string   $secret_key        Remote secret key.
	 * @param array    $replace_pairs     Find/replace pairs (remote->local direction).
	 * @param array    $preserve_options  Options to preserve from current DB.
	 * @param array    $selected_tables   Optional. Specific tables to pull (empty = all).
	 * @param string   $post_types_filter_mode Optional. Post type filter mode: all|selected|except.
	 * @param array    $selected_post_types Optional. Selected post type slugs.
	 * @param callable $progress_callback Optional. Progress callback.
	 * @param int[]    $scoped_attachment_ids Optional. Attachment IDs to restrict the attachment branch to.
	 * @param array    $asenha_cpt_defs_scope Optional. ASE CPT definitions scope (mode + selected_slugs).
	 * @param int[]    $scoped_term_taxonomy_ids Optional. term_taxonomy IDs (ScopedTerms resolver output).
	 * @param int[]    $scoped_term_ids       Optional. term IDs (ScopedTerms resolver output).
	 * @param array    $asenha_ctax_defs_scope Optional. ASE Custom Taxonomy definitions scope (mode + selected_slugs).
	 * @param array    $cursor            Optional. Resume cursor (db sub-state).
	 * @param callable $should_yield      Optional. `function(): bool` returning true when the bounded worker
	 *                                    should pause and let a successor worker continue.
	 * @return array|WP_Error Result summary or error.
	 */
	public function pull_database( $sync_id, $rest_url, $secret_key, $replace_pairs, $preserve_options, $selected_tables = array(), $post_types_filter_mode = 'all', $selected_post_types = array(), $progress_callback = null, $scoped_attachment_ids = array(), $asenha_cpt_defs_scope = array(), $scoped_term_taxonomy_ids = array(), $scoped_term_ids = array(), $asenha_ctax_defs_scope = array(), $asenha_cfgroup_defs_scope = array(), $cursor = array(), $should_yield = null, $provider_scope = array() ) {
		global $wpdb;

		$sync = new ASENHA_Site_Backup_Sync();
		$post_types_filter_mode = $this->normalize_post_types_filter_mode( $post_types_filter_mode );
		$selected_post_types    = $this->normalize_sync_post_type_slugs( $selected_post_types );
		$scoped_attachment_ids  = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', (array) $scoped_attachment_ids ),
					function( $id ) { return $id > 0; }
				)
			)
		);
		$asenha_cpt_defs_scope     = $this->normalize_asenha_cpt_defs_scope( $asenha_cpt_defs_scope );
		$asenha_ctax_defs_scope    = $this->normalize_asenha_ctax_defs_scope( $asenha_ctax_defs_scope );
		$asenha_cfgroup_defs_scope = $this->normalize_asenha_cfgroup_defs_scope( $asenha_cfgroup_defs_scope );
		$provider_scope            = $this->normalize_provider_scope( $provider_scope );
		$scoped_term_taxonomy_ids  = $this->normalize_positive_id_list( $scoped_term_taxonomy_ids );
		$scoped_term_ids           = $this->normalize_positive_id_list( $scoped_term_ids );

		// Cursor sub-state for the database phase.
		$db_cursor = ( is_array( $cursor ) && isset( $cursor['db'] ) && is_array( $cursor['db'] ) )
			? $cursor['db']
			: array();
		$resume_table_index    = isset( $db_cursor['table_index'] ) ? max( 1, (int) $db_cursor['table_index'] ) : 1;
		$resume_offset         = isset( $db_cursor['offset'] ) ? max( 0, (int) $db_cursor['offset'] ) : 0;
		$resume_total_imported = isset( $db_cursor['total_pushed'] ) ? max( 0, (int) $db_cursor['total_pushed'] ) : 0;
		$resume_sub_phase      = isset( $db_cursor['sub_phase'] ) ? (string) $db_cursor['sub_phase'] : 'iterating_tables';
		// Per-table counters travel in the cursor too. Without this, a
		// respawn resets the UI's "rows / total" counter to 0 at the top
		// of every bounded worker invocation even though real progress
		// continues (offset and total_imported ARE persisted).
		$resume_table_rows_processed = isset( $db_cursor['table_rows_processed'] ) ? max( 0, (int) $db_cursor['table_rows_processed'] ) : 0;
		$resume_table_rows_total     = isset( $db_cursor['table_rows_total'] ) ? max( 0, (int) $db_cursor['table_rows_total'] ) : 0;

		// Keyset pagination resume state (Pull). The remote chooses the
		// PK column on the first chunk and echoes it back; we then carry
		// it across subsequent chunks (and respawns) here on the local
		// side without ever probing the remote schema directly.
		$resume_pk_column         = isset( $db_cursor['pk_column'] ) ? (string) $db_cursor['pk_column'] : '';
		$resume_last_pk           = ( isset( $db_cursor['last_pk'] ) && '' !== $db_cursor['last_pk'] && null !== $db_cursor['last_pk'] )
			? (int) $db_cursor['last_pk']
			: null;
		$resume_cached_total_rows = ( isset( $db_cursor['cached_total_rows'] ) && '' !== $db_cursor['cached_total_rows'] && null !== $db_cursor['cached_total_rows'] )
			? (int) $db_cursor['cached_total_rows']
			: null;

		// Total row count across the selected tables, computed once by the
		// preparing phase. Used to express DB progress in a bytes-unified
		// "rows done / total rows" formula instead of the legacy table-
		// index ratio. 0 means weights are unavailable and the legacy
		// fallback in calculate_db_progress_pct() takes over.
		$db_total_rows = isset( $cursor['weights']['database']['rows'] ) ? max( 0, (int) $cursor['weights']['database']['rows'] ) : 0;

		$yield_check = is_callable( $should_yield ) ? $should_yield : null;

		// Step 1: Get remote table list.
		$tables_response = $sync->remote_request( 'db/tables', array( 'action' => 'list_tables' ), $rest_url, $secret_key );
		if ( is_wp_error( $tables_response ) ) {
			return $tables_response;
		}

		if ( empty( $tables_response['tables'] ) || ! is_array( $tables_response['tables'] ) ) {
			return new WP_Error( 'no_tables', __( 'No tables returned from remote site.', 'admin-site-enhancements' ) );
		}

		$remote_tables = $tables_response['tables'];

		// Determine remote prefix for table prefix remapping.
		$remote_prefix = '';
		foreach ( $remote_tables as $t ) {
			if ( ! empty( $t['is_wp'] ) && ! empty( $t['name'] ) && ! empty( $t['short_name'] ) ) {
				$remote_prefix = substr( $t['name'], 0, strlen( $t['name'] ) - strlen( $t['short_name'] ) );
				break;
			}
		}
		$local_prefix = $wpdb->prefix;

		// Filter to selected tables if specified.
		if ( ! empty( $selected_tables ) ) {
			$remote_tables = array_filter( $remote_tables, function( $t ) use ( $selected_tables ) {
				return in_array( $t['name'], $selected_tables, true ) || in_array( $t['short_name'], $selected_tables, true );
			} );
			$remote_tables = array_values( $remote_tables );
		}

		// Skip views for now (only BASE TABLEs).
		$remote_tables = array_filter( $remote_tables, function( $t ) {
			return 'BASE TABLE' === $t['type'];
		} );
		$remote_tables = array_values( $remote_tables );

		if ( $this->is_database_sync_cursor_at_fresh_table_iteration_start( $db_cursor ) ) {
			$cct_gate = $this->validate_destination_cct_for_scoped_cfgroup_table_list(
				$post_types_filter_mode,
				$selected_post_types,
				$remote_tables,
				$this->is_custom_content_types_module_enabled()
			);
			if ( is_wp_error( $cct_gate ) ) {
				return $cct_gate;
			}

			// A previous failed Pull may have left temp tables behind. Do
			// this only at a genuinely fresh cursor; resumed workers must
			// retain the rows already imported by earlier chunks.
			$cleanup_result = $this->rollback_temp_tables( true );
			if ( is_wp_error( $cleanup_result ) ) {
				return $cleanup_result;
			}
		}

		$total_tables   = count( $remote_tables );
		$total_rows     = 0;
		$total_imported = $resume_total_imported;
		$table_index    = 0;
		$batch_size     = $sync->determine_safe_db_batch_size( $this->remote_site_info );

		// Step 2: For each table, fetch chunks and insert into local temp tables.
		foreach ( $remote_tables as $table_info ) {
			$table_name = $table_info['name'];
			$table_rows = isset( $table_info['row_count'] ) ? absint( $table_info['row_count'] ) : 0;
			$table_index++;

			// Skip every table the previous worker already finished.
			if ( $table_index < $resume_table_index ) {
				continue;
			}

			$is_resumed_mid_table = ( $table_index === $resume_table_index && $resume_offset > 0 );
			$offset               = ( $table_index === $resume_table_index ) ? $resume_offset : 0;

			// Seed the per-table row counter from the cursor on the resumed
			// table so the UI keeps its "rows / total" counter monotonically
			// increasing across bounded-worker respawns. All other tables
			// start fresh.
			if ( $is_resumed_mid_table ) {
				$table_rows_processed = $resume_table_rows_processed;
				$table_rows_total     = $resume_table_rows_total > 0 ? $resume_table_rows_total : $table_rows;
			} else {
				$table_rows_processed = 0;
				$table_rows_total     = $table_rows;
			}

			// Keyset pagination state (driven by the remote response).
			// On the resumed table we carry the previous worker's cursor
			// across the respawn; on a fresh table we let the remote
			// auto-probe and return the PK column on the first chunk.
			if ( $is_resumed_mid_table ) {
				$pk_column         = $resume_pk_column;
				$last_pk           = $resume_last_pk;
				$cached_total_rows = $resume_cached_total_rows;
			} else {
				$pk_column         = '';
				$last_pk           = null;
				$cached_total_rows = null;
			}
			$use_keyset = ( '' !== $pk_column );

			// Remap table name from remote prefix to local prefix.
			$local_table_name = $this->remap_table_prefix( $table_name, $remote_prefix, $local_prefix );

			if ( $sync->is_cancelled( $sync_id ) ) {
				$this->rollback_temp_tables();
				return new WP_Error( 'sync_cancelled', __( 'Sync was cancelled.', 'admin-site-enhancements' ) );
			}

			// Fast-path: tables with zero rows never need a chunk round-trip.
			if ( 0 === $table_rows && 0 === $offset ) {
				if ( is_callable( $progress_callback ) ) {
					$pct = $this->calculate_db_progress_pct( $db_total_rows, $total_imported, $table_index, $total_tables, true );
					call_user_func( $progress_callback, array(
						'progress' => $pct,
						'message'  => $this->build_table_progress_message(
							'pull',
							$table_index,
							$total_tables,
							$table_info['short_name'],
							0,
							0
						),
						'sub_progress' => array(
							'table'         => $table_info['short_name'],
							'table_index'   => $table_index,
							'total_tables'  => $total_tables,
							'table_rows'    => 0,
							'table_rows_processed' => 0,
							'table_rows_total' => 0,
							'table_rows_incremental' => false,
							'tables_synced' => $table_index,
							'rows_count'    => absint( $total_imported ),
						),
						'cursor_delta' => array(
							'sub_phase'    => 'iterating_tables',
							'table_index'  => $table_index + 1,
							'offset'       => 0,
							'total_pushed' => $total_imported,
							'tables_synced' => $table_index,
							'table_rows_processed' => 0,
							'table_rows_total'     => 0,
							// Reset keyset state when crossing into the next
							// table. cursor_delta merges into the existing
							// cursor so omitted keys would otherwise persist
							// the previous table's last_pk / pk_column.
							'pk_column'         => '',
							'last_pk'           => null,
							'cached_total_rows' => null,
						),
					) );
				}

				if ( null !== $yield_check && call_user_func( $yield_check ) ) {
					return array(
						'yield'  => true,
						'cursor' => array(
							'db' => array(
								'sub_phase'    => 'iterating_tables',
								'table_index'  => $table_index + 1,
								'offset'       => 0,
								'total_pushed' => $total_imported,
								'tables_synced' => $table_index,
								'table_rows_processed' => 0,
								'table_rows_total'     => 0,
								'pk_column'         => '',
								'last_pk'           => null,
								'cached_total_rows' => null,
							),
						),
					);
				}

				continue;
			}

			// Skip the "table start" callback when resuming mid-table. It
			// would otherwise clobber the correctly-seeded per-table counter
			// with a stale snapshot before the first chunk round-trip emits
			// fresh numbers. On a fresh table it stays useful as an
			// immediate "now working on table X" signal.
			if ( is_callable( $progress_callback ) && ! $is_resumed_mid_table ) {
				$pct = $this->calculate_db_progress_pct( $db_total_rows, $total_imported, $table_index, $total_tables, false );
				$table_rows_incremental = $this->should_show_incremental_table_row_progress( $table_rows_total );
				call_user_func( $progress_callback, array(
					'progress' => $pct,
					'message'  => $this->build_table_progress_message(
						'pull',
						$table_index,
						$total_tables,
						$table_info['short_name'],
						$table_rows_processed,
						$table_rows_total
					),
					'sub_progress' => array(
						'table'         => $table_info['short_name'],
						'table_index'   => $table_index,
						'total_tables'  => $total_tables,
						'table_rows'    => $table_rows_total,
						'table_rows_processed' => $table_rows_processed,
						'table_rows_total' => $table_rows_total,
						'table_rows_incremental' => $table_rows_incremental,
						'tables_synced' => max( 0, $table_index - 1 ),
						'rows_count'    => absint( $total_imported ),
					),
					'cursor_delta' => array(
						'sub_phase'    => 'iterating_tables',
						'table_index'  => $table_index,
						'offset'       => $offset,
						'total_pushed' => $total_imported,
						'tables_synced' => max( 0, $table_index - 1 ),
						'table_rows_processed' => $table_rows_processed,
						'table_rows_total'     => $table_rows_total,
						// Initialise keyset state for this table so a stale
						// previous-table cursor never leaks via the merge.
						'pk_column'         => $pk_column,
						'last_pk'           => $last_pk,
						'cached_total_rows' => $cached_total_rows,
					),
				) );
			}

			$has_more = true;

			while ( $has_more ) {
				if ( $sync->is_cancelled( $sync_id ) ) {
					$this->rollback_temp_tables();
					return new WP_Error( 'sync_cancelled', __( 'Sync was cancelled.', 'admin-site-enhancements' ) );
				}

				$is_first_chunk = $use_keyset ? ( null === $last_pk ) : ( 0 === $offset );

				if ( method_exists( $wpdb, 'check_connection' ) && ! $wpdb->check_connection( false ) ) {
					$wpdb->db_connect();
				}

				$chunk_started = microtime( true );

				$chunk_response = $sync->remote_request(
					'db/export-chunk',
					array(
						'table_name'             => $table_name,
						'offset'                 => $offset,
						'batch_size'             => $batch_size,
						'replace_pairs'          => $replace_pairs,
						'post_types_filter_mode' => $post_types_filter_mode,
						'selected_post_types'    => $selected_post_types,
						'scoped_attachment_ids'  => $scoped_attachment_ids,
						'asenha_cpt_defs_mode'        => isset( $asenha_cpt_defs_scope['mode'] ) ? $asenha_cpt_defs_scope['mode'] : 'all',
						'selected_asenha_cpt_slugs'   => isset( $asenha_cpt_defs_scope['selected_slugs'] ) ? (array) $asenha_cpt_defs_scope['selected_slugs'] : array(),
						'asenha_ctax_defs_mode'       => isset( $asenha_ctax_defs_scope['mode'] ) ? $asenha_ctax_defs_scope['mode'] : 'all',
						'selected_asenha_ctax_slugs'  => isset( $asenha_ctax_defs_scope['selected_slugs'] ) ? (array) $asenha_ctax_defs_scope['selected_slugs'] : array(),
						'asenha_cfgroup_defs_mode'    => isset( $asenha_cfgroup_defs_scope['mode'] ) ? $asenha_cfgroup_defs_scope['mode'] : 'all',
						'selected_asenha_cfgroup_slugs' => isset( $asenha_cfgroup_defs_scope['selected_slugs'] ) ? (array) $asenha_cfgroup_defs_scope['selected_slugs'] : array(),
						'scoped_term_taxonomy_ids'    => $scoped_term_taxonomy_ids,
						'scoped_term_ids'             => $scoped_term_ids,
						'scoped_terms_active'         => $this->is_scoped_terms_active(),
						'posts_destination_mode'      => $this->get_posts_destination_mode(),
						'posts_destination_author_id' => $this->get_posts_destination_author_id(),
						'posts_provider'              => isset( $provider_scope['provider'] ) ? $provider_scope['provider'] : '',
						'provider_scope'              => $provider_scope,
						// Keyset pagination handshake. The remote auto-
						// probes the table on the first chunk (when
						// pk_column is empty) and echoes its choice back
						// so subsequent chunks reuse it without re-
						// probing. cached_total_rows is set after the
						// first chunk to skip per-chunk SELECT COUNT(*).
						'pk_column'               => $pk_column,
						'last_pk'                 => $last_pk,
						'cached_total_rows'       => $cached_total_rows,
					),
					$rest_url,
					$secret_key,
					array( 'timeout' => ASENHA_Site_Backup_Sync::DEFAULT_CHUNK_REMOTE_TIMEOUT )
				);

				if ( is_wp_error( $chunk_response ) ) {
					$this->rollback_temp_tables();
					return $chunk_response;
				}

				$statements = isset( $chunk_response['statements'] ) ? $chunk_response['statements'] : array();
				$has_more   = isset( $chunk_response['has_more'] ) ? (bool) $chunk_response['has_more'] : false;
				$offset     = isset( $chunk_response['next_offset'] ) ? (int) $chunk_response['next_offset'] : $offset + $batch_size;
				if ( isset( $chunk_response['total_rows'] ) ) {
					$table_rows_total = absint( $chunk_response['total_rows'] );
				}

				// Adopt the remote's keyset choice on the first chunk
				// (when it returns a non-empty pk_column) and advance
				// our local cursor on every keyset chunk thereafter.
				// Older remotes that don't speak the new protocol simply
				// return without these fields and we stay on OFFSET.
				if ( '' === $pk_column && ! empty( $chunk_response['pk_column'] ) ) {
					$pk_column  = (string) $chunk_response['pk_column'];
					$use_keyset = true;
				}
				if ( $use_keyset && array_key_exists( 'next_last_pk', $chunk_response ) ) {
					$last_pk = ( null === $chunk_response['next_last_pk'] ) ? $last_pk : (int) $chunk_response['next_last_pk'];
				}
				if ( null === $cached_total_rows && isset( $chunk_response['total_rows'] ) ) {
					$cached_total_rows = (int) $chunk_response['total_rows'];
				}

				if ( ! empty( $statements ) ) {
					$short_name = isset( $table_info['short_name'] ) ? (string) $table_info['short_name'] : '';
					if ( '' === $short_name ) {
						$short_name = ( 0 === strpos( $local_table_name, $wpdb->prefix ) )
							? substr( $local_table_name, strlen( $wpdb->prefix ) )
							: $local_table_name;
					}

					$import_result = $this->import_chunk_to_temp( $table_name, $statements, $is_first_chunk, '', $short_name );
					if ( is_wp_error( $import_result ) ) {
						$this->rollback_temp_tables();
						return $import_result;
					}

					$rows_imported        = isset( $import_result['rows_imported'] ) ? absint( $import_result['rows_imported'] ) : 0;
					$total_imported      += $rows_imported;
					$table_rows_processed += $rows_imported;
				}

				if ( method_exists( $wpdb, 'flush' ) ) {
					$wpdb->flush();
				}

				$chunk_elapsed_ms = (int) round( ( microtime( true ) - $chunk_started ) * 1000 );

				if ( is_callable( $progress_callback ) ) {
					$table_rows_total_display = max( $table_rows_total, $table_rows_processed );
					$table_rows_incremental   = $this->should_show_incremental_table_row_progress( $table_rows_total_display );
					// Mid-chunk emissions: $total_imported already reflects
					// every row imported up to and including this chunk,
					// so the weighted path uses it directly (no partial
					// addend - that would double-count).
					$pct = $this->calculate_db_progress_pct( $db_total_rows, $total_imported, $table_index, $total_tables, false );

					$cursor_table_index = $has_more ? $table_index : ( $table_index + 1 );
					$cursor_offset      = $has_more ? $offset : 0;
					$cursor_tables_synced = $has_more ? max( 0, $table_index - 1 ) : $table_index;

					call_user_func( $progress_callback, array(
						'progress' => $pct,
						'message'  => $this->build_table_progress_message(
							'pull',
							$table_index,
							$total_tables,
							$table_info['short_name'],
							$table_rows_processed,
							$table_rows_total_display
						),
						'sub_progress' => array(
							'table'         => $table_info['short_name'],
							'table_index'   => $table_index,
							'total_tables'  => $total_tables,
							'table_rows'    => $table_rows_total_display,
							'table_rows_processed' => $table_rows_processed,
							'table_rows_total' => $table_rows_total_display,
							'table_rows_incremental' => $table_rows_incremental,
							'tables_synced' => max( 0, $table_index - 1 ),
							'rows_count'    => absint( $total_imported ),
						),
						'cursor_delta' => array(
							'sub_phase'    => 'iterating_tables',
							'table_index'  => $cursor_table_index,
							'offset'       => $cursor_offset,
							'total_pushed' => $total_imported,
							'tables_synced' => $cursor_tables_synced,
							// Per-table counters: carry the running values when the
							// table still has more chunks, reset to 0 when we are
							// crossing into the next table so the new table starts
							// fresh on any subsequent respawn.
							'table_rows_processed' => $has_more ? $table_rows_processed : 0,
							'table_rows_total'     => $has_more ? $table_rows_total_display : 0,
							// Keyset pagination state - carry the cursor when
							// the table is still in progress, reset when the
							// next table will start fresh.
							'pk_column'         => $has_more ? $pk_column : '',
							'last_pk'           => $has_more ? $last_pk : null,
							'cached_total_rows' => $has_more ? $cached_total_rows : null,
						),
						'forensics' => array(
							'phase'         => 'database',
							'table_index'   => $table_index,
							'table_name'    => $table_name,
							'offset'        => $offset,
							'chunk_rows'    => isset( $chunk_response['rows_in_chunk'] ) ? (int) $chunk_response['rows_in_chunk'] : 0,
							'elapsed_ms'    => $chunk_elapsed_ms,
						),
					) );
				}

				if ( null !== $yield_check && call_user_func( $yield_check ) ) {
					$cursor_table_index_y = $has_more ? $table_index : ( $table_index + 1 );
					$cursor_offset_y      = $has_more ? $offset : 0;
					$cursor_tables_synced_y = $has_more ? max( 0, $table_index - 1 ) : $table_index;
					// Mirror the "display" total the progress callback uses
					// so the UI's counter doesn't regress from a corrected
					// total back to a stale estimate after a respawn.
					$table_rows_total_y = max( (int) $table_rows_total, (int) $table_rows_processed );

					return array(
						'yield'  => true,
						'cursor' => array(
							'db' => array(
								'sub_phase'    => 'iterating_tables',
								'table_index'  => $cursor_table_index_y,
								'offset'       => $cursor_offset_y,
								'total_pushed' => $total_imported,
								'tables_synced' => $cursor_tables_synced_y,
								// Carry the per-table counter across the respawn
								// so the UI doesn't flash back to 0 / total on the
								// successor's first emission.
								'table_rows_processed' => $has_more ? $table_rows_processed : 0,
								'table_rows_total'     => $has_more ? $table_rows_total_y : 0,
								// Same pattern for the keyset cursor: the
								// successor worker resumes from the same
								// PK position and skips re-running COUNT(*).
								'pk_column'         => $has_more ? $pk_column : '',
								'last_pk'           => $has_more ? $last_pk : null,
								'cached_total_rows' => $has_more ? $cached_total_rows : null,
							),
						),
					);
				}
			}

			$total_rows += $table_rows;
		}

		// Yield BEFORE the local atomic swap. The swap is fast and
		// transactional but should never be split across worker boundaries
		// because it touches every active table simultaneously.
		if ( null !== $yield_check && call_user_func( $yield_check ) ) {
			return array(
				'yield'  => true,
				'cursor' => array(
					'db' => array(
						'sub_phase'    => 'finalizing',
						'table_index'  => $total_tables + 1,
						'offset'       => 0,
						'total_pushed' => $total_imported,
						'tables_synced' => $total_tables,
					),
				),
			);
		}

		// Step 3: Atomic swap with option preservation.
		$finalize_result = $this->finalize_temp_tables( $preserve_options, $post_types_filter_mode, $selected_post_types, $scoped_attachment_ids, $asenha_cpt_defs_scope, $scoped_term_taxonomy_ids, $scoped_term_ids, $asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope, $provider_scope );
		if ( is_wp_error( $finalize_result ) ) {
			return $finalize_result;
		}

		if ( is_callable( $progress_callback ) ) {
			call_user_func( $progress_callback, array(
				'progress' => 100,
				'message'  => __( 'Database pull completed.', 'admin-site-enhancements' ),
			) );
		}

		return array(
			'tables_count'    => $total_tables,
			'rows_count'      => $total_imported,
			'finalize_stats'  => isset( $finalize_result['stats'] ) && is_array( $finalize_result['stats'] ) ? $finalize_result['stats'] : array(),
		);
	}

	/**
	 * Push database to a remote site
	 *
	 * Orchestrates the full Push flow: read local tables, export chunks with
	 * find/replace, send to remote temp tables, then trigger atomic swap.
	 *
	 * @param string   $sync_id           Unique sync session ID.
	 * @param string   $rest_url          Remote REST URL.
	 * @param string   $secret_key        Remote secret key.
	 * @param array    $replace_pairs     Find/replace pairs (local->remote direction).
	 * @param array    $preserve_options  Options to preserve on remote.
	 * @param array    $selected_tables   Optional. Specific tables to push (empty = all).
	 * @param string   $post_types_filter_mode Optional. Post type filter mode: all|selected|except.
	 * @param array    $selected_post_types Optional. Selected post type slugs.
	 * @param callable $progress_callback Optional. Progress callback.
	 * @param int[]    $scoped_attachment_ids Optional. Attachment IDs to restrict the attachment branch to.
	 * @param array    $asenha_cpt_defs_scope Optional. ASE CPT definitions scope (mode + selected_slugs).
	 * @param int[]    $scoped_term_taxonomy_ids Optional. term_taxonomy IDs (ScopedTerms resolver output).
	 * @param int[]    $scoped_term_ids       Optional. term IDs (ScopedTerms resolver output).
	 * @param array    $asenha_ctax_defs_scope Optional. ASE Custom Taxonomy definitions scope (mode + selected_slugs).
	 * @param array    $cursor            Optional. Resume cursor (db sub-state). When non-empty, resumes from
	 *                                    `cursor['db']['table_index']` / `offset` and seeds running counters.
	 * @param callable $should_yield      Optional. `function(): bool` returning true when the bounded worker
	 *                                    should pause and let a successor worker continue. When triggered, the
	 *                                    method returns `array('yield' => true, 'cursor' => array(...))` instead
	 *                                    of completing the push, leaving local state intact for resumption.
	 * @return array|WP_Error Result summary or error.
	 */
	public function push_database( $sync_id, $rest_url, $secret_key, $replace_pairs, $preserve_options, $selected_tables = array(), $post_types_filter_mode = 'all', $selected_post_types = array(), $progress_callback = null, $scoped_attachment_ids = array(), $asenha_cpt_defs_scope = array(), $scoped_term_taxonomy_ids = array(), $scoped_term_ids = array(), $asenha_ctax_defs_scope = array(), $asenha_cfgroup_defs_scope = array(), $cursor = array(), $should_yield = null, $provider_scope = array() ) {
		global $wpdb;

		$sync = new ASENHA_Site_Backup_Sync();
		$post_types_filter_mode = $this->normalize_post_types_filter_mode( $post_types_filter_mode );
		$selected_post_types    = $this->normalize_sync_post_type_slugs( $selected_post_types );
		$scoped_attachment_ids  = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', (array) $scoped_attachment_ids ),
					function( $id ) { return $id > 0; }
				)
			)
		);
		$asenha_cpt_defs_scope     = $this->normalize_asenha_cpt_defs_scope( $asenha_cpt_defs_scope );
		$asenha_ctax_defs_scope    = $this->normalize_asenha_ctax_defs_scope( $asenha_ctax_defs_scope );
		$asenha_cfgroup_defs_scope = $this->normalize_asenha_cfgroup_defs_scope( $asenha_cfgroup_defs_scope );
		$provider_scope            = $this->normalize_provider_scope( $provider_scope );
		$scoped_term_taxonomy_ids  = $this->normalize_positive_id_list( $scoped_term_taxonomy_ids );
		$scoped_term_ids           = $this->normalize_positive_id_list( $scoped_term_ids );

		// Cursor sub-state for the database phase. The keys mirror the loop
		// variables the caller needs to seed when resuming a stalled push.
		$db_cursor = ( is_array( $cursor ) && isset( $cursor['db'] ) && is_array( $cursor['db'] ) )
			? $cursor['db']
			: array();
		$resume_table_index    = isset( $db_cursor['table_index'] ) ? max( 1, (int) $db_cursor['table_index'] ) : 1;
		$resume_offset         = isset( $db_cursor['offset'] ) ? max( 0, (int) $db_cursor['offset'] ) : 0;
		$resume_is_first       = isset( $db_cursor['is_first'] ) ? (bool) $db_cursor['is_first'] : true;
		$resume_total_pushed   = isset( $db_cursor['total_pushed'] ) ? max( 0, (int) $db_cursor['total_pushed'] ) : 0;
		$resume_sub_phase      = isset( $db_cursor['sub_phase'] ) ? (string) $db_cursor['sub_phase'] : 'iterating_tables';
		$resume_finalize_id    = isset( $db_cursor['finalize_id'] ) ? (string) $db_cursor['finalize_id'] : '';
		$resume_finalize_iter  = isset( $db_cursor['finalize_iteration'] ) ? max( 0, (int) $db_cursor['finalize_iteration'] ) : 0;
		$resume_finalize_total = isset( $db_cursor['finalize_total_steps'] ) ? max( 0, (int) $db_cursor['finalize_total_steps'] ) : 0;
		// Per-table counters travel in the cursor too. Without this, a
		// respawn resets the UI's "rows / total" counter to 0 at the top
		// of every bounded worker invocation even though real progress
		// continues (offset and total_pushed ARE persisted).
		$resume_table_rows_processed = isset( $db_cursor['table_rows_processed'] ) ? max( 0, (int) $db_cursor['table_rows_processed'] ) : 0;
		$resume_table_rows_total     = isset( $db_cursor['table_rows_total'] ) ? max( 0, (int) $db_cursor['table_rows_total'] ) : 0;

		// Keyset pagination resume state. Only meaningful when we are
		// resuming mid-table on a table whose probed PK column matches
		// the one captured in the cursor (caller-side schema could have
		// changed between worker incarnations on a long sync).
		$resume_pk_column         = isset( $db_cursor['pk_column'] ) ? (string) $db_cursor['pk_column'] : '';
		$resume_last_pk           = ( isset( $db_cursor['last_pk'] ) && '' !== $db_cursor['last_pk'] && null !== $db_cursor['last_pk'] )
			? (int) $db_cursor['last_pk']
			: null;
		$resume_cached_total_rows = ( isset( $db_cursor['cached_total_rows'] ) && '' !== $db_cursor['cached_total_rows'] && null !== $db_cursor['cached_total_rows'] )
			? (int) $db_cursor['cached_total_rows']
			: null;

		// Total row count across the selected tables, computed once by the
		// preparing phase. Used to express DB progress in a bytes-unified
		// "rows done / total rows" formula instead of the legacy table-
		// index ratio. 0 means weights are unavailable and the legacy
		// fallback in calculate_db_progress_pct() takes over.
		$db_total_rows = isset( $cursor['weights']['database']['rows'] ) ? max( 0, (int) $cursor['weights']['database']['rows'] ) : 0;

		$yield_check = is_callable( $should_yield ) ? $should_yield : null;

		// Get local tables.
		$local_tables = $this->get_tables_with_info();

		// Filter to base tables.
		$local_tables = array_filter( $local_tables, function( $t ) {
			return 'BASE TABLE' === $t['type'];
		} );
		$local_tables = array_values( $local_tables );

		// Filter to selected tables if specified.
		if ( ! empty( $selected_tables ) ) {
			$local_tables = array_filter( $local_tables, function( $t ) use ( $selected_tables ) {
				return in_array( $t['name'], $selected_tables, true ) || in_array( $t['short_name'], $selected_tables, true );
			} );
			$local_tables = array_values( $local_tables );
		}

		if ( $this->is_database_sync_cursor_at_fresh_table_iteration_start( $db_cursor ) ) {
			$remote_cct = ! empty( $this->remote_site_info['custom_content_types'] );
			$cct_gate   = $this->validate_destination_cct_for_scoped_cfgroup_table_list(
				$post_types_filter_mode,
				$selected_post_types,
				$local_tables,
				$remote_cct
			);
			if ( is_wp_error( $cct_gate ) ) {
				return $cct_gate;
			}

			// A previous failed Push may have left temp tables on the
			// destination. Reset them before the first new import request.
			// Resumed workers do not enter this branch.
			$remote_rollback = $sync->remote_request( 'db/rollback', array(), $rest_url, $secret_key );
			if ( is_wp_error( $remote_rollback ) ) {
				$this->logger->log( 'sync', 'error', 'Could not reset remote sync temporary tables before a fresh Push', array(
					'sync_id'           => $sync_id,
					'remote_error_code' => $remote_rollback->get_error_code(),
				) );
				return new WP_Error(
					'fresh_push_temp_cleanup_failed',
					__( 'Could not reset the remote site before starting the Push.', 'admin-site-enhancements' ),
					array( 'remote_error_code' => $remote_rollback->get_error_code() )
				);
			}
		}

		$total_tables   = count( $local_tables );
		$total_pushed   = $resume_total_pushed;
		$table_index    = 0;
		$batch_size     = $sync->determine_safe_db_batch_size( $this->remote_site_info );

		// If we are resuming directly into the finalize sub-phase, jump
		// straight to the finalize loop and skip the table iteration.
		if ( 'finalizing' === $resume_sub_phase && '' !== $resume_finalize_id ) {
			return $this->push_database_continue_finalize(
				$sync_id,
				$rest_url,
				$secret_key,
				$resume_finalize_id,
				$resume_finalize_iter,
				$resume_finalize_total,
				$total_tables,
				$total_pushed,
				$progress_callback,
				$yield_check,
				$cursor
			);
		}

		foreach ( $local_tables as $table_info ) {
			$table_name = $table_info['name'];
			$table_rows = isset( $table_info['row_count'] ) ? absint( $table_info['row_count'] ) : 0;
			$table_index++;

			// Skip every table the previous worker already finished.
			if ( $table_index < $resume_table_index ) {
				continue;
			}

			// Seed mid-table resume state on the resumed table only.
			$is_resumed_mid_table = ( $table_index === $resume_table_index && $resume_offset > 0 );
			$offset               = ( $table_index === $resume_table_index ) ? $resume_offset : 0;
			$is_first             = ( $table_index === $resume_table_index ) ? $resume_is_first : true;

			// Seed the per-table row counter from the cursor on the resumed
			// table so the UI keeps its "rows / total" counter monotonically
			// increasing across bounded-worker respawns. All other tables
			// start fresh.
			if ( $is_resumed_mid_table ) {
				$table_rows_processed = $resume_table_rows_processed;
				$table_rows_total     = $resume_table_rows_total > 0 ? $resume_table_rows_total : $table_rows;
			} else {
				$table_rows_processed = 0;
				$table_rows_total     = $table_rows;
			}

			// Probe the table for keyset pagination eligibility. Tables
			// with a single-column integer PK use `WHERE pk > :last_pk`
			// (O(log N) per chunk, throughput stays flat); everything
			// else falls back to the legacy `LIMIT N OFFSET M` path.
			$strategy   = $this->probe_chunking_strategy( $table_name );
			$pk_column  = ( 'keyset' === $strategy['mode'] ) ? (string) $strategy['pk_column'] : '';
			$use_keyset = ( '' !== $pk_column );

			// Seed keyset cursor + cached row count. Carry the resume
			// values only when this is the resumed table AND the probed
			// PK matches what was captured before respawn (defends
			// against schema changes mid-sync).
			$cached_total_rows = null;
			$last_pk           = null;
			if ( $is_resumed_mid_table && $use_keyset && $pk_column === $resume_pk_column ) {
				$last_pk           = $resume_last_pk;
				$cached_total_rows = $resume_cached_total_rows;
			}

			if ( $sync->is_cancelled( $sync_id ) ) {
				$sync->remote_request( 'db/rollback', array(), $rest_url, $secret_key );
				return new WP_Error( 'sync_cancelled', __( 'Sync was cancelled.', 'admin-site-enhancements' ) );
			}

			// Fast-path: tables with zero rows never need a chunk round-trip.
			// Without this the while() loop would still spin up at least one
			// remote import-chunk request just to learn the table is empty,
			// which is exactly the kind of avoidable per-table cost that has
			// been killing long syncs at random "small" tables.
			if ( 0 === $table_rows && 0 === $offset ) {
				if ( is_callable( $progress_callback ) ) {
					$pct = $this->calculate_db_progress_pct( $db_total_rows, $total_pushed, $table_index, $total_tables, true );
					call_user_func( $progress_callback, array(
						'progress' => $pct,
						'message'  => $this->build_table_progress_message(
							'push',
							$table_index,
							$total_tables,
							$table_info['short_name'],
							0,
							0
						),
						'sub_progress' => array(
							'table'        => $table_info['short_name'],
							'table_index'  => $table_index,
							'total_tables' => $total_tables,
							'table_rows'   => 0,
							'table_rows_processed' => 0,
							'table_rows_total' => 0,
							'table_rows_incremental' => false,
							'tables_synced' => $table_index,
							'rows_count'   => absint( $total_pushed ),
						),
						'cursor_delta' => array(
							'sub_phase'    => 'iterating_tables',
							'table_index'  => $table_index + 1,
							'table_name'   => '',
							'short_name'   => '',
							'offset'       => 0,
							'is_first'     => true,
							'total_pushed' => $total_pushed,
							'tables_synced' => $table_index,
							'table_rows_processed' => 0,
							'table_rows_total'     => 0,
							// Reset keyset state when we cross into the next
							// table - cursor_delta uses array_merge so stale
							// values from the previous table would leak in.
							'pk_column'         => '',
							'last_pk'           => null,
							'cached_total_rows' => null,
						),
					) );
				}

				if ( null !== $yield_check && call_user_func( $yield_check ) ) {
					return array(
						'yield'  => true,
						'cursor' => array(
							'db' => array(
								'sub_phase'    => 'iterating_tables',
								'table_index'  => $table_index + 1,
								'table_name'   => '',
								'short_name'   => '',
								'offset'       => 0,
								'is_first'     => true,
								'total_pushed' => $total_pushed,
								'tables_synced' => $table_index,
								'table_rows_processed' => 0,
								'table_rows_total'     => 0,
								// Same reset as the progress callback above:
								// the next worker starts the next table with
								// a clean keyset cursor.
								'pk_column'         => '',
								'last_pk'           => null,
								'cached_total_rows' => null,
							),
						),
					);
				}

				continue;
			}

			// Skip the "table start" callback when resuming mid-table. It
			// would otherwise clobber the correctly-seeded per-table counter
			// with a stale snapshot before the first chunk round-trip emits
			// fresh numbers. On a fresh table it stays useful as an
			// immediate "now working on table X" signal.
			if ( is_callable( $progress_callback ) && ! $is_resumed_mid_table ) {
				$pct = $this->calculate_db_progress_pct( $db_total_rows, $total_pushed, $table_index, $total_tables, false );
				$table_rows_incremental = $this->should_show_incremental_table_row_progress( $table_rows_total );
				call_user_func( $progress_callback, array(
					'progress' => $pct,
					'message'  => $this->build_table_progress_message(
						'push',
						$table_index,
						$total_tables,
						$table_info['short_name'],
						$table_rows_processed,
						$table_rows_total
					),
					'sub_progress' => array(
						'table'        => $table_info['short_name'],
						'table_index'  => $table_index,
						'total_tables' => $total_tables,
						'table_rows'   => $table_rows_total,
						'table_rows_processed' => $table_rows_processed,
						'table_rows_total' => $table_rows_total,
						'table_rows_incremental' => $table_rows_incremental,
						'tables_synced' => max( 0, $table_index - 1 ),
						'rows_count'   => absint( $total_pushed ),
					),
					'cursor_delta' => array(
						'sub_phase'    => 'iterating_tables',
						'table_index'  => $table_index,
						'table_name'   => $table_name,
						'short_name'   => isset( $table_info['short_name'] ) ? (string) $table_info['short_name'] : '',
						'offset'       => $offset,
						'is_first'     => $is_first,
						'total_pushed' => $total_pushed,
						'tables_synced' => max( 0, $table_index - 1 ),
						'table_rows_processed' => $table_rows_processed,
						'table_rows_total'     => $table_rows_total,
						// Initialise keyset state for this table. Always
						// emitted (even when offset path) so a previous
						// table's stale cursor never leaks via the merge.
						'pk_column'         => $pk_column,
						'last_pk'           => $last_pk,
						'cached_total_rows' => $cached_total_rows,
					),
				) );
			}

			$has_more = true;

			while ( $has_more ) {
				if ( $sync->is_cancelled( $sync_id ) ) {
					$sync->remote_request( 'db/rollback', array(), $rest_url, $secret_key );
					return new WP_Error( 'sync_cancelled', __( 'Sync was cancelled.', 'admin-site-enhancements' ) );
				}

				// Defensive DB connection check at the top of every chunk.
				// Long-running sync workers regularly outlive the source
				// MySQL `wait_timeout` window, after which the next query
				// silently fails with "MySQL server has gone away" and the
				// worker dies in a way the watchdog has to clean up.
				if ( method_exists( $wpdb, 'check_connection' ) && ! $wpdb->check_connection( false ) ) {
					$wpdb->db_connect();
				}

				$chunk_started = microtime( true );

				$chunk = $this->export_table_chunk( $table_name, $offset, $batch_size, $replace_pairs, $post_types_filter_mode, $selected_post_types, $scoped_attachment_ids, $asenha_cpt_defs_scope, $scoped_term_taxonomy_ids, $scoped_term_ids, $asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope, $pk_column, $last_pk, $cached_total_rows, $provider_scope );
				if ( is_wp_error( $chunk ) ) {
					$sync->remote_request( 'db/rollback', array(), $rest_url, $secret_key );
					return $chunk;
				}

				$statements = isset( $chunk['statements'] ) ? $chunk['statements'] : array();
				$has_more   = isset( $chunk['has_more'] ) ? (bool) $chunk['has_more'] : false;
				$offset     = isset( $chunk['next_offset'] ) ? (int) $chunk['next_offset'] : $offset + $batch_size;
				if ( isset( $chunk['total_rows'] ) ) {
					$table_rows_total = absint( $chunk['total_rows'] );
				}

				// Advance the keyset cursor for the next chunk and cache
				// the table's row count after the first chunk so we never
				// re-run SELECT COUNT(*) on this table again.
				if ( $use_keyset && array_key_exists( 'next_last_pk', $chunk ) ) {
					$last_pk = ( null === $chunk['next_last_pk'] ) ? $last_pk : (int) $chunk['next_last_pk'];
				}
				if ( null === $cached_total_rows && isset( $chunk['total_rows'] ) ) {
					$cached_total_rows = (int) $chunk['total_rows'];
				}

				if ( ! empty( $statements ) ) {
					// Send the target-agnostic `short_name` (source table name with source's
					// `$wpdb->prefix` stripped) so the target can build temp + original
					// table names using its own prefix. Prevents a prefix mismatch between
					// source and target (e.g. source `wp_`, target `iwp888c_`) from
					// causing temp tables to be created with the source's prefix and
					// ultimately swapped into tables WordPress never reads.
					$short_name = isset( $table_info['short_name'] ) ? (string) $table_info['short_name'] : '';
					if ( '' === $short_name ) {
						$short_name = ( 0 === strpos( $table_name, $wpdb->prefix ) )
							? substr( $table_name, strlen( $wpdb->prefix ) )
							: $table_name;
					}

					$import_response = $sync->remote_request(
						'db/import-chunk',
						array(
							'table_name'   => $table_name,
							'short_name'   => $short_name,
							'statements'   => $statements,
							'create_table' => $is_first,
						),
						$rest_url,
						$secret_key,
						array( 'timeout' => ASENHA_Site_Backup_Sync::DEFAULT_CHUNK_REMOTE_TIMEOUT )
					);

					if ( is_wp_error( $import_response ) ) {
						$sync->remote_request( 'db/rollback', array(), $rest_url, $secret_key );
						return $import_response;
					}

					$rows_imported = isset( $import_response['rows_imported'] ) ? absint( $import_response['rows_imported'] ) : 0;
					$total_pushed += $rows_imported;
					$table_rows_processed += $rows_imported;
				}

				$is_first = false;

				// Release any rowset memory held by wpdb so it does not
				// accumulate across chunks for large tables.
				if ( method_exists( $wpdb, 'flush' ) ) {
					$wpdb->flush();
				}

				$chunk_elapsed_ms = (int) round( ( microtime( true ) - $chunk_started ) * 1000 );

				if ( is_callable( $progress_callback ) ) {
					$table_rows_total_display = max( $table_rows_total, $table_rows_processed );
					$table_rows_incremental   = $this->should_show_incremental_table_row_progress( $table_rows_total_display );
					// Mid-chunk emissions: $total_pushed already reflects
					// every row imported up to and including this chunk,
					// so the weighted path uses it directly (no partial
					// addend - that would double-count).
					$pct = $this->calculate_db_progress_pct( $db_total_rows, $total_pushed, $table_index, $total_tables, false );

					// When this chunk completes the table, the cursor must point
					// at the start of the next table so a respawn doesn't
					// re-import the table we just finished.
					$cursor_table_index = $has_more ? $table_index : ( $table_index + 1 );
					$cursor_offset      = $has_more ? $offset : 0;
					$cursor_is_first    = $has_more ? $is_first : true;
					$cursor_tables_synced = $has_more ? max( 0, $table_index - 1 ) : $table_index;

					call_user_func( $progress_callback, array(
						'progress' => $pct,
						'message'  => $this->build_table_progress_message(
							'push',
							$table_index,
							$total_tables,
							$table_info['short_name'],
							$table_rows_processed,
							$table_rows_total_display
						),
						'sub_progress' => array(
							'table'        => $table_info['short_name'],
							'table_index'  => $table_index,
							'total_tables' => $total_tables,
							'table_rows'   => $table_rows_total_display,
							'table_rows_processed' => $table_rows_processed,
							'table_rows_total' => $table_rows_total_display,
							'table_rows_incremental' => $table_rows_incremental,
							'tables_synced' => max( 0, $table_index - 1 ),
							'rows_count'   => absint( $total_pushed ),
						),
						'cursor_delta' => array(
							'sub_phase'    => 'iterating_tables',
							'table_index'  => $cursor_table_index,
							'table_name'   => $has_more ? $table_name : '',
							'short_name'   => $has_more ? ( isset( $table_info['short_name'] ) ? (string) $table_info['short_name'] : '' ) : '',
							'offset'       => $cursor_offset,
							'is_first'     => $cursor_is_first,
							'total_pushed' => $total_pushed,
							'tables_synced' => $cursor_tables_synced,
							// Per-table counters: carry the running values when the
							// table still has more chunks, reset to 0 when we are
							// crossing into the next table so the new table starts
							// fresh on any subsequent respawn.
							'table_rows_processed' => $has_more ? $table_rows_processed : 0,
							'table_rows_total'     => $has_more ? $table_rows_total_display : 0,
							// Keyset pagination state - carry the cursor when the
							// table is still in progress, reset when the next
							// table will start fresh.
							'pk_column'         => $has_more ? $pk_column : '',
							'last_pk'           => $has_more ? $last_pk : null,
							'cached_total_rows' => $has_more ? $cached_total_rows : null,
						),
						'forensics' => array(
							'phase'         => 'database',
							'table_index'   => $table_index,
							'table_name'    => $table_name,
							'offset'        => $offset,
							'chunk_rows'    => isset( $chunk['rows_in_chunk'] ) ? (int) $chunk['rows_in_chunk'] : 0,
							'elapsed_ms'    => $chunk_elapsed_ms,
						),
					) );
				}

				// Cooperative yield: if the bounded worker budget has been
				// exhausted, persist exactly where we are and let a successor
				// worker continue. Target temp tables are idempotent under
				// re-import at the same offset so resuming is safe.
				if ( null !== $yield_check && call_user_func( $yield_check ) ) {
					$cursor_table_index_y = $has_more ? $table_index : ( $table_index + 1 );
					$cursor_offset_y      = $has_more ? $offset : 0;
					$cursor_is_first_y    = $has_more ? $is_first : true;
					$cursor_tables_synced_y = $has_more ? max( 0, $table_index - 1 ) : $table_index;
					// Mirror the "display" total the progress callback uses
					// so the UI's counter doesn't regress from a corrected
					// total back to a stale estimate after a respawn.
					$table_rows_total_y = max( (int) $table_rows_total, (int) $table_rows_processed );

					return array(
						'yield'  => true,
						'cursor' => array(
							'db' => array(
								'sub_phase'    => 'iterating_tables',
								'table_index'  => $cursor_table_index_y,
								'table_name'   => $has_more ? $table_name : '',
								'short_name'   => $has_more ? ( isset( $table_info['short_name'] ) ? (string) $table_info['short_name'] : '' ) : '',
								'offset'       => $cursor_offset_y,
								'is_first'     => $cursor_is_first_y,
								'total_pushed' => $total_pushed,
								'tables_synced' => $cursor_tables_synced_y,
								// Carry the per-table counter across the respawn so
								// the UI doesn't flash back to 0 / total on the
								// successor's first emission.
								'table_rows_processed' => $has_more ? $table_rows_processed : 0,
								'table_rows_total'     => $has_more ? $table_rows_total_y : 0,
								// Keyset pagination state. Carry it so the
								// successor worker resumes from the same PK
								// position and skips re-running COUNT(*).
								'pk_column'         => $has_more ? $pk_column : '',
								'last_pk'           => $has_more ? $last_pk : null,
								'cached_total_rows' => $has_more ? $cached_total_rows : null,
							),
						),
					);
				}
			}
		}

		// Trigger atomic swap on remote using the chunked-finalize protocol.
		//
		// First call builds the plan on the target and returns a finalize_id
		// plus step totals. Subsequent calls (keyed by finalize_id) execute
		// one ~15s window of steps each and report progress. We loop until
		// the target reports done:true, bounded by a generous safety cap so
		// that a broken target (stuck queue, infinite restart, etc.) can
		// never hang the source sync indefinitely.
		$finalize_payload = array(
			'preserve_options'              => $preserve_options,
			'post_types_filter_mode'        => $post_types_filter_mode,
			'selected_post_types'           => $selected_post_types,
			'scoped_attachment_ids'         => $scoped_attachment_ids,
			'asenha_cpt_defs_mode'          => isset( $asenha_cpt_defs_scope['mode'] ) ? $asenha_cpt_defs_scope['mode'] : 'all',
			'selected_asenha_cpt_slugs'     => isset( $asenha_cpt_defs_scope['selected_slugs'] ) ? (array) $asenha_cpt_defs_scope['selected_slugs'] : array(),
			'asenha_ctax_defs_mode'         => isset( $asenha_ctax_defs_scope['mode'] ) ? $asenha_ctax_defs_scope['mode'] : 'all',
			'selected_asenha_ctax_slugs'    => isset( $asenha_ctax_defs_scope['selected_slugs'] ) ? (array) $asenha_ctax_defs_scope['selected_slugs'] : array(),
			'asenha_cfgroup_defs_mode'      => isset( $asenha_cfgroup_defs_scope['mode'] ) ? $asenha_cfgroup_defs_scope['mode'] : 'all',
			'selected_asenha_cfgroup_slugs' => isset( $asenha_cfgroup_defs_scope['selected_slugs'] ) ? (array) $asenha_cfgroup_defs_scope['selected_slugs'] : array(),
			'scoped_term_taxonomy_ids'      => $scoped_term_taxonomy_ids,
			'scoped_term_ids'               => $scoped_term_ids,
			'scoped_terms_active'           => $this->is_scoped_terms_active(),
			'posts_destination_mode'        => $this->get_posts_destination_mode(),
			'posts_destination_author_id'   => $this->get_posts_destination_author_id(),
			'posts_provider'                => isset( $provider_scope['provider'] ) ? $provider_scope['provider'] : '',
			'provider_scope'                => $provider_scope,
		);

		// Yield BEFORE we open the finalize plan when our budget is gone, so
		// the next worker can issue the initial finalize request itself.
		// Without this we could enter an unbounded finalize while loop right
		// after a long table-iteration phase had already exhausted the
		// per-worker budget.
		if ( null !== $yield_check && call_user_func( $yield_check ) ) {
			return array(
				'yield'  => true,
				'cursor' => array(
					'db' => array(
						'sub_phase'    => 'finalizing',
						'finalize_id'  => '',
						'finalize_iteration'  => 0,
						'finalize_total_steps' => 0,
						'total_pushed' => $total_pushed,
						'tables_synced' => $total_tables,
					),
				),
			);
		}

		$finalize_response = $sync->remote_request(
			'db/finalize',
			$finalize_payload,
			$rest_url,
			$secret_key,
			array( 'timeout' => ASENHA_Site_Backup_Sync::DEFAULT_CHUNK_REMOTE_TIMEOUT )
		);

		if ( is_wp_error( $finalize_response ) ) {
			return $finalize_response;
		}

		if ( ! is_array( $finalize_response ) || empty( $finalize_response['finalize_id'] ) ) {
			return new WP_Error( 'invalid_finalize_response', __( 'Remote did not return a finalize id.', 'admin-site-enhancements' ) );
		}

		$finalize_id  = (string) $finalize_response['finalize_id'];
		$total_steps  = isset( $finalize_response['total_steps'] ) ? (int) $finalize_response['total_steps'] : 0;

		return $this->push_database_continue_finalize(
			$sync_id,
			$rest_url,
			$secret_key,
			$finalize_id,
			0,
			$total_steps,
			$total_tables,
			$total_pushed,
			$progress_callback,
			$yield_check,
			$cursor,
			$finalize_response
		);
	}

	/**
	 * Continue (or run) the chunked finalize loop on the remote site.
	 *
	 * Extracted from `push_database()` so that a bounded worker which yielded
	 * mid-finalize can be respawned and pick up the same `finalize_id` /
	 * iteration counter without restarting the whole push.
	 *
	 * @param string         $sync_id          Unique sync session ID.
	 * @param string         $rest_url         Remote REST URL.
	 * @param string         $secret_key       Remote secret key.
	 * @param string         $finalize_id      Finalize plan ID returned by the first call.
	 * @param int            $iteration        Iteration counter to resume from.
	 * @param int            $total_steps      Total finalize steps (informational).
	 * @param int            $total_tables     Tables count for the success return.
	 * @param int            $total_pushed     Cumulative rows pushed for the success return.
	 * @param callable|null  $progress_callback Progress callback.
	 * @param callable|null  $yield_check      Yield check closure.
	 * @param array          $cursor           Existing cursor (for forwarding non-db keys).
	 * @param array|null     $finalize_response Optional. Pre-fetched first finalize response when available.
	 * @return array|WP_Error
	 */
	private function push_database_continue_finalize( $sync_id, $rest_url, $secret_key, $finalize_id, $iteration, $total_steps, $total_tables, $total_pushed, $progress_callback, $yield_check, $cursor = array(), $finalize_response = null ) {
		$sync = new ASENHA_Site_Backup_Sync();
		$max_iterations = 2000; // ample safety cap - at 15s/iter this covers ~8h of finalize work.

		// If we don't have a pre-fetched first response, ask the target to
		// resume the existing plan. This is what the post-yield respawn
		// code path takes when the previous worker died after building the
		// plan but before it could record progress.
		if ( ! is_array( $finalize_response ) || empty( $finalize_response ) ) {
			$finalize_response = $sync->remote_request(
				'db/finalize',
				array( 'finalize_id' => $finalize_id ),
				$rest_url,
				$secret_key,
				array( 'timeout' => ASENHA_Site_Backup_Sync::DEFAULT_CHUNK_REMOTE_TIMEOUT )
			);

			if ( is_wp_error( $finalize_response ) ) {
				return $finalize_response;
			}
		}

		while ( empty( $finalize_response['done'] ) ) {
			if ( $sync->is_cancelled( $sync_id ) ) {
				$sync->remote_request( 'db/rollback', array(), $rest_url, $secret_key );
				return new WP_Error( 'sync_cancelled', __( 'Sync was cancelled.', 'admin-site-enhancements' ) );
			}

			$iteration++;
			if ( $iteration > $max_iterations ) {
				$sync->remote_request( 'db/rollback', array(), $rest_url, $secret_key );
				return new WP_Error(
					'finalize_timeout',
					__( 'Remote finalize did not complete within the safety limit.', 'admin-site-enhancements' ),
					array( 'iterations' => $iteration, 'finalize_id' => $finalize_id )
				);
			}

			if ( is_callable( $progress_callback ) ) {
				$completed = isset( $finalize_response['completed_steps'] ) ? (int) $finalize_response['completed_steps'] : 0;
				$total     = isset( $finalize_response['total_steps'] ) ? (int) $finalize_response['total_steps'] : $total_steps;
				call_user_func( $progress_callback, array(
					'progress' => 100,
					'message'  => $total > 0
						? sprintf(
							/* translators: 1: completed finalize steps, 2: total finalize steps */
							__( 'Finalizing database on remote site (%1$d of %2$d steps).', 'admin-site-enhancements' ),
							$completed,
							$total
						)
						: __( 'Finalizing database on remote site.', 'admin-site-enhancements' ),
					'cursor_delta' => array(
						'sub_phase'           => 'finalizing',
						'finalize_id'         => $finalize_id,
						'finalize_iteration'  => $iteration,
						'finalize_total_steps' => $total,
						'total_pushed'        => $total_pushed,
						'tables_synced'       => $total_tables,
					),
				) );
			}

			// Yield mid-finalize when the worker budget is gone. The next
			// respawn will resume by re-issuing `db/finalize` with the same
			// `finalize_id`, which is idempotent on the target.
			if ( null !== $yield_check && call_user_func( $yield_check ) ) {
				return array(
					'yield'  => true,
					'cursor' => array(
						'db' => array(
							'sub_phase'           => 'finalizing',
							'finalize_id'         => $finalize_id,
							'finalize_iteration'  => $iteration,
							'finalize_total_steps' => $total_steps,
							'total_pushed'        => $total_pushed,
							'tables_synced'       => $total_tables,
						),
					),
				);
			}

			$finalize_response = $sync->remote_request(
				'db/finalize',
				array( 'finalize_id' => $finalize_id ),
				$rest_url,
				$secret_key,
				array( 'timeout' => ASENHA_Site_Backup_Sync::DEFAULT_CHUNK_REMOTE_TIMEOUT )
			);

			if ( is_wp_error( $finalize_response ) ) {
				return $finalize_response;
			}
		}

		// Validate the final response shape. The remote must explicitly
		// confirm success and report the tables_swapped counter. Anything
		// else gets treated as a broken remote and triggers a rollback
		// rather than being silently accepted as a successful no-op.
		if ( ! is_array( $finalize_response )
			|| empty( $finalize_response['success'] )
			|| ! isset( $finalize_response['tables_swapped'] )
		) {
			$sync->remote_request( 'db/rollback', array(), $rest_url, $secret_key );
			return new WP_Error(
				'invalid_finalize_response',
				__( 'Remote finalize did not report a valid completion state.', 'admin-site-enhancements' ),
				array( 'finalize_id' => $finalize_id )
			);
		}

		if ( is_callable( $progress_callback ) ) {
			call_user_func( $progress_callback, array(
				'progress' => 100,
				'message'  => __( 'Database push completed.', 'admin-site-enhancements' ),
				'cursor_delta' => array(
					'sub_phase'    => 'done',
					'total_pushed' => $total_pushed,
					'tables_synced' => $total_tables,
				),
			) );
		}

		return array(
			'tables_count'   => $total_tables,
			'rows_count'     => $total_pushed,
			'finalize_stats' => isset( $finalize_response['stats'] ) && is_array( $finalize_response['stats'] ) ? $finalize_response['stats'] : array(),
		);
	}

	/**
	 * Normalize post type filter mode.
	 *
	 * @param string $mode Requested filter mode.
	 * @return string
	 */
	private function normalize_post_types_filter_mode( $mode ) {
		$mode = sanitize_key( (string) $mode );
		if ( ! in_array( $mode, array( 'all', 'selected', 'except' ), true ) ) {
			$mode = 'all';
		}

		return $mode;
	}

	/**
	 * Normalize selected post type slugs.
	 *
	 * @param array $selected_post_types Raw selected post type slugs.
	 * @return array
	 */
	private function normalize_sync_post_type_slugs( $selected_post_types ) {
		return array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_key', (array) $selected_post_types )
				)
			)
		);
	}

	/**
	 * Normalize an arbitrary ID list into an array of deduped positive ints.
	 *
	 * Used by the scoped-term filter branches in `get_post_type_filter_sql_parts()`
	 * and the apply/finalize helpers so both sides consume the same shape
	 * regardless of how the IDs arrive (REST request, AJAX payload, internal).
	 *
	 * @param mixed $ids Raw IDs.
	 * @return int[]
	 */
	private function normalize_positive_id_list( $ids ) {
		return array_values(
			array_unique(
				array_filter(
					array_map( 'intval', (array) $ids ),
					function( $id ) {
						return $id > 0;
					}
				)
			)
		);
	}

	/**
	 * Quote a table name for interpolated SQL.
	 *
	 * @param string $table_name Table name.
	 * @return string
	 */
	private function quote_sync_table_name( $table_name ) {
		return '`' . str_replace( '`', '``', sanitize_text_field( (string) $table_name ) ) . '`';
	}

	/**
	 * Get a column collation from information_schema.
	 *
	 * @param string $table_name  Unquoted table name.
	 * @param string $column_name Column name.
	 * @return string Allowlisted collation name, or empty string.
	 */
	private function get_column_collation( $table_name, $column_name ) {
		global $wpdb;

		$table_name  = (string) $table_name;
		$column_name = (string) $column_name;
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table_name ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $column_name ) ) {
			return '';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$collation = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s',
				DB_NAME,
				$table_name,
				$column_name
			)
		);

		if ( ! is_string( $collation ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $collation ) ) {
			return '';
		}

		return $collation;
	}

	/**
	 * SQL fragment that compares two utf8mb4 text expressions using dest collation.
	 *
	 * Avoids "Illegal mix of collations" when joining dest tables (often
	 * utf8mb4_unicode_520_ci) to source temp tables created from source
	 * SHOW CREATE TABLE (often utf8mb4_unicode_ci).
	 *
	 * @param string $left_expr   Qualified column, e.g. target_tt.taxonomy.
	 * @param string $right_expr  Qualified column, e.g. tmp_tt.taxonomy.
	 * @param string $table_name  Destination table for collation lookup.
	 * @param string $column_name Destination column for collation lookup.
	 * @return string SQL equality predicate.
	 */
	private function sql_text_equals_using_table_collation( $left_expr, $right_expr, $table_name, $column_name ) {
		$collation = $this->get_column_collation( $table_name, $column_name );
		if ( '' === $collation ) {
			$collation = 'utf8mb4_unicode_ci';
		}

		return 'CONVERT(' . $left_expr . ' USING utf8mb4) COLLATE ' . $collation
			. ' = CONVERT(' . $right_expr . ' USING utf8mb4) COLLATE ' . $collation;
	}

	/**
	 * Append a MySQL error to a user-facing message so the source sync UI shows it.
	 *
	 * @param string $message     Translated message.
	 * @param string $mysql_error $wpdb->last_error.
	 * @return string
	 */
	private function append_mysql_error_message( $message, $mysql_error ) {
		$message     = (string) $message;
		$mysql_error = trim( (string) $mysql_error );
		if ( '' === $mysql_error ) {
			return $message;
		}

		return $message . ' ' . $mysql_error;
	}

	/**
	 * Delete destination term_taxonomy rows that conflict with temp rows on UNIQUE (term_id, taxonomy).
	 *
	 * Selects conflict IDs in PHP, then deletes with a prepared primary-key
	 * IN() list so MySQL cannot raise 1093 / derived_merge errors. Leftover
	 * term_relationships for those IDs are removed first (best-effort) so
	 * optional foreign keys cannot block the term_taxonomy delete.
	 *
	 * @param string $tt_original Destination term_taxonomy table.
	 * @param string $tt_temp     Source temp term_taxonomy table.
	 * @param string $tr_original Optional destination term_relationships table.
	 * @return int|WP_Error Number of term_taxonomy rows deleted.
	 */
	private function delete_conflicting_term_taxonomy_rows( $tt_original, $tt_temp, $tr_original = '' ) {
		global $wpdb;

		$tt_original = (string) $tt_original;
		$tt_temp     = (string) $tt_temp;
		$tr_original = (string) $tr_original;
		if ( '' === $tr_original ) {
			$tr_original = (string) $wpdb->term_relationships;
		}

		if ( '' === $tt_original || '' === $tt_temp ) {
			return new WP_Error( 'scoped_tt_missing', __( 'Scoped term_taxonomy finalize is missing table info.', 'admin-site-enhancements' ) );
		}

		$safe_tt_original = $this->quote_sync_table_name( $tt_original );
		$safe_tt_temp     = $this->quote_sync_table_name( $tt_temp );
		$taxonomy_equals  = $this->sql_text_equals_using_table_collation(
			'target_tt.taxonomy',
			'tmp_tt.taxonomy',
			$tt_original,
			'taxonomy'
		);

		$select_sql = "SELECT DISTINCT target_tt.term_taxonomy_id
			FROM {$safe_tt_original} target_tt
			INNER JOIN {$safe_tt_temp} tmp_tt
				ON target_tt.term_id = tmp_tt.term_id
				AND {$taxonomy_equals}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_col( $select_sql );
		if ( '' !== (string) $wpdb->last_error ) {
			$mysql_error = (string) $wpdb->last_error;
			$this->logger->log(
				'sync',
				'error',
				'Scoped term_taxonomy conflict SELECT failed',
				array(
					'mysql_error' => $mysql_error,
					'sql'         => $select_sql,
				)
			);
			return new WP_Error(
				'scoped_term_taxonomy_delete_by_key_failed',
				$this->append_mysql_error_message(
					__( 'Failed deleting scoped term_taxonomy rows conflicting on (term_id, taxonomy).', 'admin-site-enhancements' ),
					$mysql_error
				),
				array(
					'mysql_error' => $mysql_error,
				)
			);
		}

		$ids = $this->normalize_positive_id_list( $rows );
		if ( empty( $ids ) ) {
			return 0;
		}

		$deleted_tr = $this->delete_rows_by_positive_id_column( $tr_original, 'term_taxonomy_id', $ids );
		if ( false === $deleted_tr ) {
			$this->logger->log(
				'sync',
				'warning',
				'Scoped term_relationships cleanup before term_taxonomy conflict delete failed',
				array(
					'mysql_error' => (string) $wpdb->last_error,
					'table'       => $tr_original,
					'ids'         => count( $ids ),
				)
			);
		}

		$deleted_tt = $this->delete_rows_by_positive_id_column( $tt_original, 'term_taxonomy_id', $ids );
		if ( false === $deleted_tt ) {
			$mysql_error = (string) $wpdb->last_error;
			$this->logger->log(
				'sync',
				'error',
				'Scoped term_taxonomy conflict delete failed',
				array(
					'mysql_error' => $mysql_error,
					'table'       => $tt_original,
					'ids'         => count( $ids ),
				)
			);
			return new WP_Error(
				'scoped_term_taxonomy_delete_by_key_failed',
				$this->append_mysql_error_message(
					__( 'Failed deleting scoped term_taxonomy rows conflicting on (term_id, taxonomy).', 'admin-site-enhancements' ),
					$mysql_error
				),
				array(
					'mysql_error' => $mysql_error,
				)
			);
		}

		return (int) $deleted_tt;
	}

	/**
	 * Delete destination terms rows that conflict with temp rows on UNIQUE slug.
	 *
	 * Selects conflict IDs in PHP, then deletes with a prepared primary-key
	 * IN() list so MySQL cannot raise 1093 / derived_merge errors.
	 *
	 * @param string $terms_original Destination terms table.
	 * @param string $terms_temp     Source temp terms table.
	 * @return int|WP_Error Number of terms rows deleted.
	 */
	private function delete_conflicting_terms_rows_by_slug( $terms_original, $terms_temp ) {
		global $wpdb;

		$terms_original = (string) $terms_original;
		$terms_temp     = (string) $terms_temp;
		if ( '' === $terms_original || '' === $terms_temp ) {
			return new WP_Error( 'scoped_terms_missing', __( 'Scoped terms finalize is missing table info.', 'admin-site-enhancements' ) );
		}

		$safe_terms_original = $this->quote_sync_table_name( $terms_original );
		$safe_terms_temp     = $this->quote_sync_table_name( $terms_temp );
		$slug_equals         = $this->sql_text_equals_using_table_collation(
			'target_terms.slug',
			'tmp_terms.slug',
			$terms_original,
			'slug'
		);

		$select_sql = "SELECT DISTINCT target_terms.term_id
			FROM {$safe_terms_original} target_terms
			INNER JOIN {$safe_terms_temp} tmp_terms
				ON {$slug_equals}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_col( $select_sql );
		if ( '' !== (string) $wpdb->last_error ) {
			$mysql_error = (string) $wpdb->last_error;
			$this->logger->log(
				'sync',
				'error',
				'Scoped terms slug-conflict SELECT failed',
				array(
					'mysql_error' => $mysql_error,
					'sql'         => $select_sql,
				)
			);
			return new WP_Error(
				'scoped_terms_delete_by_slug_failed',
				$this->append_mysql_error_message(
					__( 'Failed deleting scoped terms rows conflicting on slug.', 'admin-site-enhancements' ),
					$mysql_error
				),
				array(
					'mysql_error' => $mysql_error,
				)
			);
		}

		$ids = $this->normalize_positive_id_list( $rows );
		if ( empty( $ids ) ) {
			return 0;
		}

		$deleted = $this->delete_rows_by_positive_id_column( $terms_original, 'term_id', $ids );
		if ( false === $deleted ) {
			$mysql_error = (string) $wpdb->last_error;
			$this->logger->log(
				'sync',
				'error',
				'Scoped terms slug-conflict delete failed',
				array(
					'mysql_error' => $mysql_error,
					'table'       => $terms_original,
					'ids'         => count( $ids ),
				)
			);
			return new WP_Error(
				'scoped_terms_delete_by_slug_failed',
				$this->append_mysql_error_message(
					__( 'Failed deleting scoped terms rows conflicting on slug.', 'admin-site-enhancements' ),
					$mysql_error
				),
				array(
					'mysql_error' => $mysql_error,
				)
			);
		}

		return (int) $deleted;
	}

	/**
	 * Delete rows by a positive integer column using chunked prepared IN() lists.
	 *
	 * @param string $table_name  Table name.
	 * @param string $column_name Allowlisted column: term_taxonomy_id|term_id.
	 * @param int[]  $ids         Positive IDs.
	 * @return int|false Rows deleted, or false on query failure.
	 */
	private function delete_rows_by_positive_id_column( $table_name, $column_name, $ids ) {
		global $wpdb;

		$allowed_columns = array( 'term_taxonomy_id', 'term_id' );
		if ( ! in_array( $column_name, $allowed_columns, true ) ) {
			return false;
		}

		$ids = $this->normalize_positive_id_list( $ids );
		if ( empty( $ids ) ) {
			return 0;
		}

		$safe_table = $this->quote_sync_table_name( $table_name );
		$deleted    = 0;

		foreach ( array_chunk( $ids, self::TERM_COUNT_IDS_CHUNK ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "DELETE FROM {$safe_table} WHERE {$column_name} IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$affected = $wpdb->query( $wpdb->prepare( $sql, $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( false === $affected ) {
				return false;
			}
			$deleted += (int) $affected;
		}

		return $deleted;
	}

	/**
	 * Collect distinct term_taxonomy IDs related to scoped destination posts.
	 *
	 * Uses the same unaliased posts WHERE fragment as scoped DELETE/INSERT
	 * (`object_id IN (SELECT ID FROM posts WHERE {scope_sql})`) so `$scope_sql`
	 * column names stay unambiguous.
	 *
	 * @param string $posts_table         Destination posts table name.
	 * @param string $relationships_table Destination term_relationships table name.
	 * @param string $scope_sql           Posts-table WHERE fragment.
	 * @param array  $scope_args          Prepare args for `$scope_sql`.
	 * @return int[]
	 */
	private function get_term_taxonomy_ids_for_scoped_posts( $posts_table, $relationships_table, $scope_sql, $scope_args ) {
		global $wpdb;

		$posts_table         = sanitize_text_field( (string) $posts_table );
		$relationships_table = sanitize_text_field( (string) $relationships_table );
		$scope_sql           = (string) $scope_sql;
		$scope_args          = (array) $scope_args;

		if ( '' === $posts_table || '' === $relationships_table || '' === $scope_sql ) {
			return array();
		}

		$safe_posts = '`' . str_replace( '`', '``', $posts_table ) . '`';
		$safe_tr    = '`' . str_replace( '`', '``', $relationships_table ) . '`';

		$sql = "SELECT DISTINCT tr.term_taxonomy_id FROM {$safe_tr} tr WHERE tr.object_id IN (SELECT ID FROM {$safe_posts} WHERE {$scope_sql})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! empty( $scope_args ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( $wpdb->prepare( $sql, $scope_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_col( $sql );
		}

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return $this->normalize_positive_id_list( $rows );
	}

	/**
	 * Merge two term_taxonomy ID lists into unique positive integers.
	 *
	 * @param mixed $existing Existing IDs.
	 * @param mixed $incoming Incoming IDs.
	 * @return int[]
	 */
	private function merge_term_taxonomy_ids_to_recount( $existing, $incoming ) {
		return $this->normalize_positive_id_list( array_merge( (array) $existing, (array) $incoming ) );
	}

	/**
	 * Resolve the destination default category to a term_taxonomy_id.
	 *
	 * @return int Term taxonomy ID, or 0 when missing.
	 */
	private function get_default_category_term_taxonomy_id() {
		global $wpdb;

		$term_id = absint( get_option( 'default_category' ) );
		if ( $term_id < 1 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$tt_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s LIMIT 1",
				$term_id,
				'category'
			)
		);

		return absint( $tt_id );
	}

	/**
	 * Recalculate term_taxonomy.count for the given term_taxonomy IDs.
	 *
	 * Best-effort: unknown taxonomies are skipped and failures are logged
	 * without aborting finalize.
	 *
	 * @param int[] $term_taxonomy_ids Term taxonomy IDs to refresh.
	 * @return int Number of term_taxonomy rows passed to wp_update_term_count_now().
	 */
	private function refresh_scoped_term_counts( $term_taxonomy_ids ) {
		global $wpdb;

		$term_taxonomy_ids = $this->normalize_positive_id_list( $term_taxonomy_ids );
		if ( empty( $term_taxonomy_ids ) ) {
			return 0;
		}

		$by_taxonomy = array();

		foreach ( array_chunk( $term_taxonomy_ids, self::TERM_COUNT_IDS_CHUNK ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "SELECT term_taxonomy_id, taxonomy FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! is_array( $rows ) ) {
				if ( ! empty( $wpdb->last_error ) ) {
					$this->logger->log(
						'sync',
						'warning',
						'Scoped term count refresh failed to load term_taxonomy rows',
						array(
							'mysql_error' => (string) $wpdb->last_error,
						)
					);
				}
				continue;
			}

			foreach ( $rows as $row ) {
				$tt_id    = isset( $row['term_taxonomy_id'] ) ? absint( $row['term_taxonomy_id'] ) : 0;
				$taxonomy = isset( $row['taxonomy'] ) ? sanitize_key( (string) $row['taxonomy'] ) : '';
				if ( $tt_id < 1 || '' === $taxonomy ) {
					continue;
				}
				if ( ! isset( $by_taxonomy[ $taxonomy ] ) ) {
					$by_taxonomy[ $taxonomy ] = array();
				}
				$by_taxonomy[ $taxonomy ][] = $tt_id;
			}
		}

		$refreshed = 0;
		$skipped   = array();

		foreach ( $by_taxonomy as $taxonomy => $ids ) {
			$ids = $this->normalize_positive_id_list( $ids );
			if ( empty( $ids ) ) {
				continue;
			}
			if ( ! get_taxonomy( $taxonomy ) ) {
				$skipped[] = $taxonomy;
				continue;
			}

			$result = wp_update_term_count_now( $ids, $taxonomy );
			if ( false === $result ) {
				$this->logger->log(
					'sync',
					'warning',
					'Scoped term count refresh skipped or failed for taxonomy',
					array(
						'taxonomy' => $taxonomy,
						'ids'      => count( $ids ),
					)
				);
				continue;
			}

			$refreshed += count( $ids );
		}

		$this->logger->log(
			'sync',
			'info',
			__( 'Scoped term counts refreshed', 'admin-site-enhancements' ),
			array(
				'term_counts_refreshed' => $refreshed,
				'skipped_taxonomies'    => $skipped,
			)
		);

		return $refreshed;
	}

	/**
	 * Build SQL filter fragments for post-type related row filtering.
	 *
	 * Also applies scoped-term filtering to the three term-related tables
	 * (terms, termmeta, term_taxonomy) when `$scoped_term_taxonomy_ids` /
	 * `$scoped_term_ids` are provided, regardless of the post-types filter
	 * mode. The fourth term table (term_relationships) is scoped by post_id
	 * via the standard post-types pipeline below because its object_id
	 * maps to wp_posts.ID.
	 *
	 * @param string $table_name               Table name being exported.
	 * @param string $post_types_filter_mode   Filter mode: all|selected|except.
	 * @param array  $selected_post_types      Selected post type slugs.
	 * @param int[]  $scoped_attachment_ids    Scoped attachment IDs (media scope).
	 * @param array  $asenha_cpt_defs_scope    ASE CPT definitions scope.
	 * @param int[]  $scoped_term_taxonomy_ids Optional. Scoped term_taxonomy IDs (for term_taxonomy).
	 * @param int[]  $scoped_term_ids          Optional. Scoped term IDs (for terms + termmeta).
	 * @param array  $asenha_ctax_defs_scope   ASE Custom Taxonomy definitions scope.
	 * @param array  $asenha_cfgroup_defs_scope ASE Custom Field Group definitions scope.
	 * @return array{where_sql:string,where_args:array}
	 */
	private function get_post_type_filter_sql_parts( $table_name, $post_types_filter_mode, $selected_post_types, $scoped_attachment_ids = array(), $asenha_cpt_defs_scope = array(), $scoped_term_taxonomy_ids = array(), $scoped_term_ids = array(), $asenha_ctax_defs_scope = array(), $asenha_cfgroup_defs_scope = array(), $provider_scope = array() ) {
		$mode               = $this->normalize_post_types_filter_mode( $post_types_filter_mode );
		$normalized_slugs   = $this->normalize_sync_post_type_slugs( $selected_post_types );
		$short_table_name   = $this->get_sync_short_table_name( $table_name );
		$is_posts_table              = $this->sync_table_matches_short_name( $short_table_name, 'posts' );
		$is_postmeta_table           = $this->sync_table_matches_short_name( $short_table_name, 'postmeta' );
		$is_comments_table           = $this->sync_table_matches_short_name( $short_table_name, 'comments' );
		$is_term_relationships_table = $this->sync_table_matches_short_name( $short_table_name, 'term_relationships' );
		$is_terms_table              = $this->sync_table_matches_short_name( $short_table_name, 'terms' );
		$is_termmeta_table           = $this->sync_table_matches_short_name( $short_table_name, 'termmeta' );
		$is_term_taxonomy_table      = $this->sync_table_matches_short_name( $short_table_name, 'term_taxonomy' );
		// ASE Custom Field Groups value tables (see cfgroup/includes/upgrade.php).
		// `asenha_cfgroup_values` has a `post_id` column that maps to wp_posts.ID
		// and is therefore scoped by the post-type filter pipeline. The companion
		// `asenha_cfgroup_values_for_terms` has a `term_id` column and is scoped
		// by the ScopedTerms resolver output (same pattern as termmeta). Both are
		// matched before the `_for_terms` check so the longer match wins.
		$is_cfgroup_values_for_terms_table = $this->sync_table_matches_short_name( $short_table_name, 'asenha_cfgroup_values_for_terms' );
		$is_cfgroup_values_table           = ! $is_cfgroup_values_for_terms_table && $this->sync_table_matches_short_name( $short_table_name, 'asenha_cfgroup_values' );

		$scoped_term_taxonomy_ids = $this->normalize_positive_id_list( $scoped_term_taxonomy_ids );
		$scoped_term_ids          = $this->normalize_positive_id_list( $scoped_term_ids );
		$scoped_terms_active      = $this->is_scoped_terms_active();

		// The three taxonomy-object tables (terms, termmeta, term_taxonomy) are
		// scoped independently by the ScopedTerms resolver output and do not
		// participate in the post-types WHERE clause build below.
		if ( $is_term_taxonomy_table && $scoped_terms_active && empty( $scoped_term_taxonomy_ids ) ) {
			return array(
				'where_sql'  => ' WHERE 1=0',
				'where_args' => array(),
			);
		}
		if ( $is_term_taxonomy_table && ! empty( $scoped_term_taxonomy_ids ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $scoped_term_taxonomy_ids ), '%d' ) );
			return array(
				'where_sql'  => " WHERE term_taxonomy_id IN ({$placeholders})",
				'where_args' => $scoped_term_taxonomy_ids,
			);
		}
		if ( $is_terms_table && $scoped_terms_active && empty( $scoped_term_ids ) ) {
			return array(
				'where_sql'  => ' WHERE 1=0',
				'where_args' => array(),
			);
		}
		if ( $is_terms_table && ! empty( $scoped_term_ids ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $scoped_term_ids ), '%d' ) );
			return array(
				'where_sql'  => " WHERE term_id IN ({$placeholders})",
				'where_args' => $scoped_term_ids,
			);
		}
		if ( $is_termmeta_table && $scoped_terms_active && empty( $scoped_term_ids ) ) {
			return array(
				'where_sql'  => ' WHERE 1=0',
				'where_args' => array(),
			);
		}
		if ( $is_termmeta_table && ! empty( $scoped_term_ids ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $scoped_term_ids ), '%d' ) );
			return array(
				'where_sql'  => " WHERE term_id IN ({$placeholders})",
				'where_args' => $scoped_term_ids,
			);
		}

		// asenha_cfgroup_values_for_terms: scoped by term_id (same pattern as termmeta).
		// When an explicit scoped-term mode has no IDs, return an empty scope
		// instead of allowing the full table to be exported.
		if ( $is_cfgroup_values_for_terms_table && $scoped_terms_active && empty( $scoped_term_ids ) ) {
			return array(
				'where_sql'  => ' WHERE 1=0',
				'where_args' => array(),
			);
		}
		if ( $is_cfgroup_values_for_terms_table && ! empty( $scoped_term_ids ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $scoped_term_ids ), '%d' ) );
			return array(
				'where_sql'  => " WHERE term_id IN ({$placeholders})",
				'where_args' => $scoped_term_ids,
			);
		}

		$is_supported_table = $is_posts_table || $is_postmeta_table || $is_comments_table || $is_term_relationships_table || $is_cfgroup_values_table;

		if ( 'all' === $mode || ! $is_supported_table ) {
			return array(
				'where_sql'  => '',
				'where_args' => array(),
			);
		}

		if ( empty( $normalized_slugs ) ) {
			if ( 'selected' === $mode ) {
				return array(
					'where_sql'  => ' WHERE 1=0',
					'where_args' => array(),
				);
			}

			return array(
				'where_sql'  => '',
				'where_args' => array(),
			);
		}

		if ( $is_posts_table ) {
			$scope = $this->build_post_type_scope_sql( $mode, $normalized_slugs, $table_name, $scoped_attachment_ids, $asenha_cpt_defs_scope, $asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope, $provider_scope );
			if ( is_wp_error( $scope ) ) {
				return array(
					'where_sql'  => ' WHERE 1=0',
					'where_args' => array(),
				);
			}

			return array(
				'where_sql'  => empty( $scope['condition_sql'] ) ? '' : ' WHERE ' . $scope['condition_sql'],
				'where_args' => isset( $scope['args'] ) ? (array) $scope['args'] : array(),
			);
		}

		$posts_table_name = $this->get_related_posts_table_name_for_sync_table( $table_name, $short_table_name );
		$safe_posts_table = '`' . str_replace( '`', '``', $posts_table_name ) . '`';
		$foreign_key      = 'post_id';

		if ( $is_comments_table ) {
			$foreign_key = 'comment_post_ID';
		} elseif ( $is_term_relationships_table ) {
			$foreign_key = 'object_id';
		}
		// asenha_cfgroup_values uses `post_id` (same as postmeta) — no FK override needed.

		$scope = $this->build_post_type_scope_sql( $mode, $normalized_slugs, $posts_table_name, $scoped_attachment_ids, $asenha_cpt_defs_scope, $asenha_ctax_defs_scope, $asenha_cfgroup_defs_scope, $provider_scope );
		if ( is_wp_error( $scope ) || empty( $scope['condition_sql'] ) ) {
			return array(
				'where_sql'  => ' WHERE 1=0',
				'where_args' => array(),
			);
		}

		$where_sql  = " WHERE {$foreign_key} IN (SELECT ID FROM {$safe_posts_table} WHERE {$scope['condition_sql']})";
		$where_args = isset( $scope['args'] ) ? (array) $scope['args'] : array();
		if ( $is_term_relationships_table && $scoped_terms_active ) {
			if ( empty( $scoped_term_taxonomy_ids ) ) {
				return array(
					'where_sql'  => ' WHERE 1=0',
					'where_args' => array(),
				);
			}
			$placeholders = implode( ', ', array_fill( 0, count( $scoped_term_taxonomy_ids ), '%d' ) );
			$where_sql   .= " AND term_taxonomy_id IN ({$placeholders})";
			$where_args   = array_merge( $where_args, $scoped_term_taxonomy_ids );
		}

		return array(
			'where_sql'  => $where_sql,
			'where_args' => $where_args,
		);
	}

	/**
	 * Resolve the related posts table name for post-related data tables.
	 *
	 * @param string $table_name Full table name being processed.
	 * @param string $short_table_name Short table name key.
	 * @return string
	 */
	private function get_related_posts_table_name_for_sync_table( $table_name, $short_table_name ) {
		global $wpdb;

		$table_name       = sanitize_text_field( (string) $table_name );
		$short_table_name = sanitize_text_field( (string) $short_table_name );
		$posts_table_name = '';

		if ( $this->sync_table_matches_short_name( $short_table_name, 'postmeta' ) ) {
			$posts_table_name = preg_replace( '/postmeta$/', 'posts', (string) $table_name );
		} elseif ( $this->sync_table_matches_short_name( $short_table_name, 'comments' ) ) {
			$posts_table_name = preg_replace( '/comments$/', 'posts', (string) $table_name );
		} elseif ( $this->sync_table_matches_short_name( $short_table_name, 'term_relationships' ) ) {
			$posts_table_name = preg_replace( '/term_relationships$/', 'posts', (string) $table_name );
		}

		if ( empty( $posts_table_name ) || $posts_table_name === $table_name ) {
			$posts_table_name = $wpdb->posts;
		}

		return $posts_table_name;
	}

	/**
	 * Derive short table name by removing the current site DB prefix.
	 *
	 * @param string $table_name Full table name.
	 * @return string
	 */
	private function get_sync_short_table_name( $table_name ) {
		global $wpdb;

		$table_name = sanitize_text_field( (string) $table_name );
		if ( '' !== $table_name && 0 === strpos( $table_name, $wpdb->prefix ) ) {
			return substr( $table_name, strlen( $wpdb->prefix ) );
		}

		return $table_name;
	}

	/**
	 * Determine whether a table key/name references a given short name.
	 *
	 * @param string $table_name_or_key Table key/full name.
	 * @param string $target_short_name Target short name (e.g. posts).
	 * @return bool
	 */
	private function sync_table_matches_short_name( $table_name_or_key, $target_short_name ) {
		global $wpdb;

		$table_name_or_key = sanitize_text_field( (string) $table_name_or_key );
		$target_short_name = sanitize_key( (string) $target_short_name );
		if ( '' === $table_name_or_key || '' === $target_short_name ) {
			return false;
		}

		if ( $target_short_name === $table_name_or_key ) {
			return true;
		}

		// Prefix-aware exact matching. Avoids matching unrelated tables such as
		// asenha_cfgroup_values_for_terms when looking for the WP core "terms".
		$prefix      = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		$base_prefix = isset( $wpdb->base_prefix ) ? (string) $wpdb->base_prefix : '';

		if ( '' !== $prefix && $table_name_or_key === $prefix . $target_short_name ) {
			return true;
		}

		if ( '' !== $base_prefix && $base_prefix !== $prefix && $table_name_or_key === $base_prefix . $target_short_name ) {
			return true;
		}

		return false;
	}

	/**
	 * Get the temporary table name for a given original table
	 *
	 * @param string $original_name Original table name.
	 * @return string Temporary table name.
	 */
	private function get_temp_table_name( $original_name ) {
		global $wpdb;

		if ( 0 === strpos( $original_name, $wpdb->prefix ) ) {
			return $wpdb->prefix . self::TEMP_PREFIX . substr( $original_name, strlen( $wpdb->prefix ) );
		}

		return self::TEMP_PREFIX . $original_name;
	}

	/**
	 * Get the intersection of columns between a target original table and its temp counterpart.
	 *
	 * Used by the scoped finalize path to build schema-robust INSERT statements.
	 * Because the temp table is created from the source's SHOW CREATE TABLE output
	 * (see import_chunk_to_temp()), its schema can legitimately diverge from the
	 * target's when source and target run different WP versions or have different
	 * plugin-added columns. Using SELECT src.* in that situation fails with
	 * "Column count doesn't match value count at row 1". Returning the intersection
	 * (in the target's column order) lets callers construct explicit column lists
	 * that align on both sides of the INSERT and tolerate schema drift.
	 *
	 * @param string $original_table Full target table name.
	 * @param string $temp_table     Full temp table name.
	 * @return array List of common column names in the target's ordinal order. Empty if unavailable.
	 */
	private function get_common_columns_for_tables( $original_table, $temp_table ) {
		global $wpdb;

		$original_table = (string) $original_table;
		$temp_table     = (string) $temp_table;

		if ( '' === $original_table || '' === $temp_table ) {
			return array();
		}

		if ( preg_match( '/[^a-zA-Z0-9_]/', $original_table ) || preg_match( '/[^a-zA-Z0-9_]/', $temp_table ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$target_cols = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION",
				DB_NAME,
				$original_table
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$temp_cols = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION",
				DB_NAME,
				$temp_table
			)
		);

		if ( empty( $target_cols ) || empty( $temp_cols ) ) {
			return array();
		}

		$temp_lookup = array_flip( (array) $temp_cols );
		$common      = array();
		foreach ( (array) $target_cols as $column_name ) {
			if ( isset( $temp_lookup[ $column_name ] ) ) {
				$common[] = (string) $column_name;
			}
		}

		return $common;
	}

	/**
	 * Return common metadata columns without the local auto-increment identity.
	 *
	 * `meta_id` is unique only within one site's metadata table. Carrying the
	 * source value into a destination INSERT can collide with an unrelated
	 * destination row and silently drop the source metadata. Let the
	 * destination assign this key instead.
	 *
	 * @param string $original_table Full target metadata table name.
	 * @param string $temp_table     Full temporary metadata table name.
	 * @return array
	 */
	private function get_common_metadata_columns_for_tables( $original_table, $temp_table ) {
		$common_columns = $this->get_common_columns_for_tables( $original_table, $temp_table );
		$columns        = array();

		foreach ( $common_columns as $column_name ) {
			if ( 'meta_id' === strtolower( (string) $column_name ) ) {
				continue;
			}
			$columns[] = $column_name;
		}

		return $columns;
	}

	/**
	 * Build a scoped metadata INSERT that lets the destination assign meta IDs.
	 *
	 * The source `meta_id` is used only for ordering, which preserves the
	 * order of repeated values such as Meta Box cloneable fields. It is never
	 * inserted or compared against a destination row.
	 *
	 * @param string $destination_table Safe destination table expression.
	 * @param string $temp_table        Safe temporary table expression.
	 * @param string $insert_columns    Quoted destination column list.
	 * @param string $select_columns    Source SELECT expression list.
	 * @param string $joins             Optional source joins.
	 * @return string
	 */
	private function build_scoped_metadata_insert_sql( $destination_table, $temp_table, $insert_columns, $select_columns, $joins = '' ) {
		$joins = trim( (string) $joins );
		$joins = '' !== $joins ? "\n\t" . $joins : '';

		return "INSERT INTO {$destination_table} ({$insert_columns})
			SELECT {$select_columns} FROM {$temp_table} src{$joins}
			ORDER BY src.meta_id"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Return common CFG value columns without the local auto-increment identity.
	 *
	 * `id` is unique only within one site's CFG values table. Carrying the
	 * source value into a destination INSERT can collide with an unrelated
	 * destination row and silently drop the source index. Let the destination
	 * assign this key instead.
	 *
	 * @param string $original_table Full target CFG values table name.
	 * @param string $temp_table     Full temporary CFG values table name.
	 * @return array
	 */
	private function get_common_cfgroup_values_columns_for_tables( $original_table, $temp_table ) {
		$common_columns = $this->get_common_columns_for_tables( $original_table, $temp_table );
		$columns        = array();

		foreach ( $common_columns as $column_name ) {
			if ( 'id' === strtolower( (string) $column_name ) ) {
				continue;
			}
			$columns[] = $column_name;
		}

		return $columns;
	}

	/**
	 * Quote a validated SQL identifier.
	 *
	 * @param string $name Table or alias name.
	 * @return string
	 */
	private function quote_sync_ident( $name ) {
		return '`' . str_replace( '`', '``', (string) $name ) . '`';
	}

	/**
	 * Drop session-scoped temporary tables used during CFG meta_id remapping.
	 *
	 * @param string[] $table_names Unquoted table names.
	 * @return void
	 */
	private function drop_temporary_sync_tables( array $table_names ) {
		global $wpdb;

		foreach ( $table_names as $table_name ) {
			$table_name = sanitize_text_field( (string) $table_name );
			if ( '' === $table_name || preg_match( '/[^a-zA-Z0-9_]/', $table_name ) ) {
				continue;
			}
			$safe_table = $this->quote_sync_ident( $table_name );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$safe_table}" );
		}
	}

	/**
	 * Charset/collation clause for session-scoped helper tables.
	 *
	 * @return string
	 */
	private function get_sync_charset_collate() {
		global $wpdb;

		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_charset_collate' ) ) {
			return trim( (string) $wpdb->get_charset_collate() );
		}

		return '';
	}

	/**
	 * Build a WP_Error for metadata ID map failures, including MySQL detail.
	 *
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @param string $sql     Failed SQL (optional).
	 * @return WP_Error
	 */
	private function make_scoped_meta_id_map_error( $code, $message, $sql = '' ) {
		global $wpdb;

		$mysql_error = ( is_object( $wpdb ) && isset( $wpdb->last_error ) ) ? (string) $wpdb->last_error : '';
		$sql_excerpt = '';
		if ( '' !== (string) $sql ) {
			$sql_excerpt = substr( preg_replace( '/\s+/', ' ', (string) $sql ), 0, 500 );
		}

		if ( is_object( $this->logger ) && method_exists( $this->logger, 'log' ) ) {
			$this->logger->log( 'sync', 'error', $message, array(
				'mysql_error' => $mysql_error,
				'sql'         => (string) $sql,
			) );
		}

		return new WP_Error(
			$code,
			$message,
			array(
				'status'      => 500,
				'mysql_error' => $mysql_error,
				'sql'         => $sql_excerpt,
			)
		);
	}

	/**
	 * Create a TEMPORARY table mapping source metadata IDs to destination IDs.
	 *
	 * Pairs source temp metadata rows with destination metadata rows per object
	 * (`post_id` or `term_id`) in source `meta_id` order. Destination-only keys
	 * (e.g. analytics meta written by save_post hooks) are excluded by requiring
	 * the destination `meta_key` to exist on the source object.
	 *
	 * Ranking uses AUTO_INCREMENT plus a separate mins table so MySQL/MariaDB
	 * never self-join the same TEMPORARY table ("Can't reopen table").
	 *
	 * @param string           $map_table          Unquoted map table name.
	 * @param string           $source_meta_table  Unquoted source temp metadata table.
	 * @param string           $dest_meta_table    Unquoted destination metadata table.
	 * @param string           $object_id_col      `post_id` or `term_id`.
	 * @param array<int,int>   $id_remap           Optional post ID remap for source `post_id`.
	 * @return true|WP_Error
	 */
	private function create_scoped_metadata_id_map_table( $map_table, $source_meta_table, $dest_meta_table, $object_id_col, array $id_remap = array() ) {
		global $wpdb;

		$map_table         = sanitize_text_field( (string) $map_table );
		$source_meta_table = sanitize_text_field( (string) $source_meta_table );
		$dest_meta_table   = sanitize_text_field( (string) $dest_meta_table );
		$object_id_col     = sanitize_key( (string) $object_id_col );

		if ( '' === $map_table || '' === $source_meta_table || '' === $dest_meta_table ) {
			return new WP_Error( 'scoped_meta_id_map_missing_tables', __( 'Scoped metadata ID map is missing table info.', 'admin-site-enhancements' ) );
		}
		if ( ! in_array( $object_id_col, array( 'post_id', 'term_id' ), true ) ) {
			return new WP_Error( 'scoped_meta_id_map_invalid_object', __( 'Scoped metadata ID map has an invalid object column.', 'admin-site-enhancements' ) );
		}
		if ( preg_match( '/[^a-zA-Z0-9_]/', $map_table )
			|| preg_match( '/[^a-zA-Z0-9_]/', $source_meta_table )
			|| preg_match( '/[^a-zA-Z0-9_]/', $dest_meta_table ) ) {
			return new WP_Error( 'scoped_meta_id_map_invalid_table', __( 'Scoped metadata ID map has an invalid table name.', 'admin-site-enhancements' ) );
		}

		$id_remap    = ( 'post_id' === $object_id_col ) ? $this->normalize_scoped_post_id_remap( $id_remap ) : array();
		$re_fr       = ( 'post_id' === $object_id_col ) ? $this->get_scoped_post_id_remap_left_join( $id_remap, 'src', 'post_id' ) : null;
		$re_join     = ( $re_fr && ! empty( $re_fr['sql'] ) ) ? ( ' ' . $re_fr['sql'] ) : '';
		$re_args     = ( $re_fr && isset( $re_fr['args'] ) ) ? (array) $re_fr['args'] : array();
		$object_expr = ( 'post_id' === $object_id_col )
			? $this->get_scoped_fk_id_sql_expression( $id_remap, 'src', 'post_id' )
			: 'src.`term_id`';

		$src_norm    = 'asenha_sync_src_pm_norm';
		$src_ord     = 'asenha_sync_src_pm_ord';
		$src_mins    = 'asenha_sync_src_pm_mins';
		$src_ranked  = 'asenha_sync_src_pm_ranked';
		$src_keys    = 'asenha_sync_src_meta_keys';
		$dest_norm   = 'asenha_sync_dest_pm_norm';
		$dest_ord    = 'asenha_sync_dest_pm_ord';
		$dest_mins   = 'asenha_sync_dest_pm_mins';
		$dest_ranked = 'asenha_sync_dest_pm_ranked';
		$helpers     = array( $src_norm, $src_ord, $src_mins, $src_ranked, $src_keys, $dest_norm, $dest_ord, $dest_mins, $dest_ranked, $map_table );

		$this->drop_temporary_sync_tables( $helpers );

		$safe_source = $this->quote_sync_ident( $source_meta_table );
		$safe_dest   = $this->quote_sync_ident( $dest_meta_table );
		$safe_map    = $this->quote_sync_ident( $map_table );
		$safe_src_n  = $this->quote_sync_ident( $src_norm );
		$safe_src_o  = $this->quote_sync_ident( $src_ord );
		$safe_src_m  = $this->quote_sync_ident( $src_mins );
		$safe_src_r  = $this->quote_sync_ident( $src_ranked );
		$safe_keys   = $this->quote_sync_ident( $src_keys );
		$safe_dst_n  = $this->quote_sync_ident( $dest_norm );
		$safe_dst_o  = $this->quote_sync_ident( $dest_ord );
		$safe_dst_m  = $this->quote_sync_ident( $dest_mins );
		$safe_dst_r  = $this->quote_sync_ident( $dest_ranked );
		$safe_obj    = $this->quote_sync_ident( $object_id_col );
		$charset     = $this->get_sync_charset_collate();
		$charset_sql = '' !== $charset ? ' ' . $charset : '';

		$statements = array(
			"CREATE TEMPORARY TABLE {$safe_src_n} (
				source_meta_id BIGINT UNSIGNED NOT NULL,
				object_id BIGINT UNSIGNED NOT NULL,
				meta_key VARCHAR(255) NOT NULL,
				PRIMARY KEY (source_meta_id),
				KEY object_id (object_id)
			){$charset_sql}",
			"CREATE TEMPORARY TABLE {$safe_src_o} (
				seq INT UNSIGNED NOT NULL AUTO_INCREMENT,
				source_meta_id BIGINT UNSIGNED NOT NULL,
				object_id BIGINT UNSIGNED NOT NULL,
				PRIMARY KEY (seq),
				KEY object_id (object_id)
			){$charset_sql}",
			"CREATE TEMPORARY TABLE {$safe_src_m} (
				object_id BIGINT UNSIGNED NOT NULL,
				min_seq INT UNSIGNED NOT NULL,
				PRIMARY KEY (object_id)
			){$charset_sql}",
			"CREATE TEMPORARY TABLE {$safe_src_r} (
				source_meta_id BIGINT UNSIGNED NOT NULL,
				object_id BIGINT UNSIGNED NOT NULL,
				rn INT UNSIGNED NOT NULL,
				PRIMARY KEY (source_meta_id),
				KEY object_rn (object_id, rn)
			){$charset_sql}",
			"CREATE TEMPORARY TABLE {$safe_keys} (
				object_id BIGINT UNSIGNED NOT NULL,
				meta_key VARCHAR(255) NOT NULL,
				KEY object_key (object_id, meta_key(191))
			){$charset_sql}",
			"CREATE TEMPORARY TABLE {$safe_dst_n} (
				dest_meta_id BIGINT UNSIGNED NOT NULL,
				object_id BIGINT UNSIGNED NOT NULL,
				PRIMARY KEY (dest_meta_id),
				KEY object_id (object_id)
			){$charset_sql}",
			"CREATE TEMPORARY TABLE {$safe_dst_o} (
				seq INT UNSIGNED NOT NULL AUTO_INCREMENT,
				dest_meta_id BIGINT UNSIGNED NOT NULL,
				object_id BIGINT UNSIGNED NOT NULL,
				PRIMARY KEY (seq),
				KEY object_id (object_id)
			){$charset_sql}",
			"CREATE TEMPORARY TABLE {$safe_dst_m} (
				object_id BIGINT UNSIGNED NOT NULL,
				min_seq INT UNSIGNED NOT NULL,
				PRIMARY KEY (object_id)
			){$charset_sql}",
			"CREATE TEMPORARY TABLE {$safe_dst_r} (
				dest_meta_id BIGINT UNSIGNED NOT NULL,
				object_id BIGINT UNSIGNED NOT NULL,
				rn INT UNSIGNED NOT NULL,
				PRIMARY KEY (dest_meta_id),
				KEY object_rn (object_id, rn)
			){$charset_sql}",
			"CREATE TEMPORARY TABLE {$safe_map} (
				source_meta_id BIGINT UNSIGNED NOT NULL,
				dest_meta_id BIGINT UNSIGNED NOT NULL,
				PRIMARY KEY (source_meta_id)
			){$charset_sql}",
		);

		foreach ( $statements as $sql ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$created = $wpdb->query( $sql );
			if ( false === $created ) {
				$this->drop_temporary_sync_tables( $helpers );
				return $this->make_scoped_meta_id_map_error(
					'scoped_meta_id_map_create_failed',
					__( 'Failed creating the scoped metadata ID map.', 'admin-site-enhancements' ),
					$sql
				);
			}
		}

		$insert_src_norm_sql = "INSERT INTO {$safe_src_n} (source_meta_id, object_id, meta_key)
			SELECT src.`meta_id`, {$object_expr}, src.`meta_key` FROM {$safe_source} src{$re_join}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! empty( $re_args ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$inserted_src_norm = $wpdb->query( $wpdb->prepare( $insert_src_norm_sql, $re_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$inserted_src_norm = $wpdb->query( $insert_src_norm_sql );
		}
		if ( false === $inserted_src_norm ) {
			$this->drop_temporary_sync_tables( $helpers );
			return $this->make_scoped_meta_id_map_error(
				'scoped_meta_id_map_source_failed',
				__( 'Failed reading source metadata for the CFG index remap.', 'admin-site-enhancements' ),
				$insert_src_norm_sql
			);
		}

		$populate_sql = array(
			"INSERT INTO {$safe_src_o} (source_meta_id, object_id)
				SELECT source_meta_id, object_id FROM {$safe_src_n}
				ORDER BY object_id, source_meta_id",
			"INSERT INTO {$safe_src_m} (object_id, min_seq)
				SELECT object_id, MIN(seq) FROM {$safe_src_o} GROUP BY object_id",
			"INSERT INTO {$safe_src_r} (source_meta_id, object_id, rn)
				SELECT o.source_meta_id, o.object_id, (o.seq - m.min_seq + 1)
				FROM {$safe_src_o} o
				INNER JOIN {$safe_src_m} m ON m.object_id = o.object_id",
			"INSERT INTO {$safe_keys} (object_id, meta_key)
				SELECT DISTINCT object_id, meta_key FROM {$safe_src_n}",
			"INSERT INTO {$safe_dst_n} (dest_meta_id, object_id)
				SELECT DISTINCT dest.`meta_id`, dest.{$safe_obj}
				FROM {$safe_dest} dest
				INNER JOIN {$safe_keys} src_keys ON src_keys.object_id = dest.{$safe_obj} AND src_keys.meta_key = dest.`meta_key`",
			"INSERT INTO {$safe_dst_o} (dest_meta_id, object_id)
				SELECT dest_meta_id, object_id FROM {$safe_dst_n}
				ORDER BY object_id, dest_meta_id",
			"INSERT INTO {$safe_dst_m} (object_id, min_seq)
				SELECT object_id, MIN(seq) FROM {$safe_dst_o} GROUP BY object_id",
			"INSERT INTO {$safe_dst_r} (dest_meta_id, object_id, rn)
				SELECT o.dest_meta_id, o.object_id, (o.seq - m.min_seq + 1)
				FROM {$safe_dst_o} o
				INNER JOIN {$safe_dst_m} m ON m.object_id = o.object_id",
			"INSERT INTO {$safe_map} (source_meta_id, dest_meta_id)
				SELECT src_ranked.source_meta_id, dest_ranked.dest_meta_id
				FROM {$safe_src_r} src_ranked
				INNER JOIN {$safe_dst_r} dest_ranked ON dest_ranked.object_id = src_ranked.object_id AND dest_ranked.rn = src_ranked.rn",
		);

		foreach ( $populate_sql as $sql ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$populated = $wpdb->query( $sql );
			if ( false === $populated ) {
				$this->drop_temporary_sync_tables( $helpers );
				return $this->make_scoped_meta_id_map_error(
					'scoped_meta_id_map_populate_failed',
					__( 'Failed building the scoped metadata ID map.', 'admin-site-enhancements' ),
					$sql
				);
			}
		}

		$this->drop_temporary_sync_tables( array( $src_norm, $src_ord, $src_mins, $src_ranked, $src_keys, $dest_norm, $dest_ord, $dest_mins, $dest_ranked ) );

		return true;
	}

	/**
	 * SELECT expressions for CFG values insert using destination meta IDs.
	 *
	 * @param string[]       $common_cols Column list without `id`.
	 * @param string         $table_alias Source alias, e.g. "src".
	 * @param string         $id_col      Object column (`post_id` or `term_id`).
	 * @param array<int,int> $remap       Optional post ID remap.
	 * @param string         $map_alias   Meta ID map alias.
	 * @return string
	 */
	private function build_scoped_cfgroup_values_select_expressions( array $common_cols, $table_alias, $id_col, array $remap, $map_alias = 'ase_meta_id_map' ) {
		$table_alias = (string) $table_alias;
		$id_col      = (string) $id_col;
		$map_alias   = str_replace( '`', '``', (string) $map_alias );
		$re_alias    = 'ase_remap_id';
		$parts       = array();

		foreach ( $common_cols as $col ) {
			$safe_c = str_replace( '`', '``', (string) $col );
			if ( 'meta_id' === strtolower( (string) $col ) ) {
				$parts[] = "`{$map_alias}`.dest_meta_id AS `{$safe_c}`";
			} elseif ( ! empty( $remap ) && (string) $col === $id_col ) {
				$parts[] = "IFNULL( `{$re_alias}`.new_id, {$table_alias}.`{$safe_c}` ) AS `{$safe_c}`";
			} else {
				$parts[] = "{$table_alias}.`{$safe_c}`";
			}
		}

		return implode( ', ', $parts );
	}

	/**
	 * Build a CFG values INSERT that joins destination meta IDs from the map.
	 *
	 * @param string $destination_table Safe destination table expression.
	 * @param string $temp_table        Safe temporary CFG values table expression.
	 * @param string $insert_columns    Quoted destination column list.
	 * @param string $select_columns    Source SELECT expression list.
	 * @param string $map_table         Unquoted map table name.
	 * @param string $joins             Optional extra joins (e.g. post ID remap).
	 * @param string $where             Optional WHERE clause without the WHERE keyword.
	 * @return string
	 */
	private function build_scoped_cfgroup_values_insert_sql( $destination_table, $temp_table, $insert_columns, $select_columns, $map_table, $joins = '', $where = '' ) {
		$map_table = $this->quote_sync_ident( $map_table );
		$joins     = trim( (string) $joins );
		$where     = trim( (string) $where );
		$join_sql  = '' !== $joins ? "\n\t" . $joins : '';
		$where_sql = '' !== $where ? "\n\tWHERE " . $where : '';

		return "INSERT INTO {$destination_table} ({$insert_columns})
			SELECT {$select_columns} FROM {$temp_table} src
			INNER JOIN {$map_table} ase_meta_id_map ON ase_meta_id_map.source_meta_id = src.`meta_id`{$join_sql}{$where_sql}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Insert scoped CFG value rows with destination meta_id remapping.
	 *
	 * @param array $args {
	 *     @type string         $cfv_temp         Source temp CFG values table.
	 *     @type string         $cfv_original     Destination CFG values table.
	 *     @type string         $meta_temp        Source temp metadata table.
	 *     @type string         $meta_original    Destination metadata table.
	 *     @type string         $object_id_col    `post_id` or `term_id`.
	 *     @type array<int,int> $id_remap         Optional post ID remap.
	 *     @type string         $where_sql        Optional WHERE clause using `src` / remap aliases.
	 *     @type array          $where_args       Placeholders for `$where_sql`.
	 *     @type string         $error_code       WP_Error code on insert failure.
	 *     @type string         $error_message    WP_Error message on insert failure.
	 *     @type string         $log_label        Logger label for insert failure.
	 * }
	 * @return int|WP_Error Affected row count.
	 */
	private function insert_scoped_cfgroup_value_rows( array $args ) {
		global $wpdb;

		$cfv_temp      = sanitize_text_field( (string) ( isset( $args['cfv_temp'] ) ? $args['cfv_temp'] : '' ) );
		$cfv_original  = sanitize_text_field( (string) ( isset( $args['cfv_original'] ) ? $args['cfv_original'] : '' ) );
		$meta_temp     = sanitize_text_field( (string) ( isset( $args['meta_temp'] ) ? $args['meta_temp'] : '' ) );
		$meta_original = sanitize_text_field( (string) ( isset( $args['meta_original'] ) ? $args['meta_original'] : '' ) );
		$object_id_col = sanitize_key( (string) ( isset( $args['object_id_col'] ) ? $args['object_id_col'] : 'post_id' ) );
		$id_remap      = isset( $args['id_remap'] ) ? $this->normalize_scoped_post_id_remap( (array) $args['id_remap'] ) : array();
		$where_sql     = isset( $args['where_sql'] ) ? (string) $args['where_sql'] : '';
		$where_args    = isset( $args['where_args'] ) ? (array) $args['where_args'] : array();
		$error_code    = isset( $args['error_code'] ) ? (string) $args['error_code'] : 'scoped_cfgroup_values_insert_failed';
		$error_message = isset( $args['error_message'] ) ? (string) $args['error_message'] : __( 'Failed inserting scoped asenha_cfgroup_values rows.', 'admin-site-enhancements' );
		$log_label     = isset( $args['log_label'] ) ? (string) $args['log_label'] : 'Scoped cfgroup_values INSERT failed';

		if ( '' === $cfv_temp || '' === $cfv_original || '' === $meta_temp || '' === $meta_original ) {
			return new WP_Error( 'scoped_cfgroup_values_missing', __( 'Scoped asenha_cfgroup_values finalize is missing table info.', 'admin-site-enhancements' ) );
		}
		if ( ! in_array( $object_id_col, array( 'post_id', 'term_id' ), true ) ) {
			return new WP_Error( 'scoped_cfgroup_values_invalid_object', __( 'Scoped asenha_cfgroup_values finalize has an invalid object column.', 'admin-site-enhancements' ) );
		}

		$common_cols = $this->get_common_cfgroup_values_columns_for_tables( $cfv_original, $cfv_temp );
		if ( empty( $common_cols ) ) {
			if ( is_object( $this->logger ) && method_exists( $this->logger, 'log' ) ) {
				$this->logger->log( 'sync', 'error', 'Scoped cfgroup_values common columns empty', array(
					'original' => $cfv_original,
					'temp'     => $cfv_temp,
				) );
			}
			return new WP_Error( 'scoped_cfgroup_values_no_common_columns', __( 'No common columns between source and target for scoped asenha_cfgroup_values insert.', 'admin-site-enhancements' ) );
		}

		$map_table  = 'asenha_sync_meta_id_map';
		$map_result = $this->create_scoped_metadata_id_map_table( $map_table, $meta_temp, $meta_original, $object_id_col, $id_remap );
		if ( is_wp_error( $map_result ) ) {
			return $map_result;
		}

		$safe_cfv_temp     = $this->quote_sync_ident( $cfv_temp );
		$safe_cfv_original = $this->quote_sync_ident( $cfv_original );
		$safe_map          = $this->quote_sync_ident( $map_table );
		$insert_cols       = $this->quote_column_list( $common_cols );
		$select_cols       = $this->build_scoped_cfgroup_values_select_expressions( $common_cols, 'src', $object_id_col, $id_remap );

		$re_fr   = ( 'post_id' === $object_id_col ) ? $this->get_scoped_post_id_remap_left_join( $id_remap, 'src', 'post_id' ) : null;
		$re_join = ( $re_fr && ! empty( $re_fr['sql'] ) ) ? (string) $re_fr['sql'] : '';
		$re_args = ( $re_fr && isset( $re_fr['args'] ) ) ? (array) $re_fr['args'] : array();

		$unmapped_sql = "SELECT COUNT(*) FROM {$safe_cfv_temp} src LEFT JOIN {$safe_map} ase_meta_id_map ON ase_meta_id_map.source_meta_id = src.`meta_id` WHERE ase_meta_id_map.source_meta_id IS NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$unmapped = (int) $wpdb->get_var( $unmapped_sql );
		if ( $unmapped > 0 && is_object( $this->logger ) && method_exists( $this->logger, 'log' ) ) {
			$this->logger->log( 'sync', 'warning', 'Scoped cfgroup_values skipped unmapped meta_id rows', array(
				'unmapped' => $unmapped,
				'table'    => $cfv_original,
			) );
		}

		$sql       = $this->build_scoped_cfgroup_values_insert_sql( $safe_cfv_original, $safe_cfv_temp, $insert_cols, $select_cols, $map_table, $re_join, $where_sql );
		$prep_args = array_merge( $re_args, $where_args );
		if ( ! empty( $prep_args ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$affected = $wpdb->query( $wpdb->prepare( $sql, $prep_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$affected = $wpdb->query( $sql );
		}

		$this->drop_temporary_sync_tables( array( $map_table ) );

		if ( false === $affected ) {
			if ( is_object( $this->logger ) && method_exists( $this->logger, 'log' ) ) {
				$this->logger->log( 'sync', 'error', $log_label, array(
					'mysql_error' => (string) $wpdb->last_error,
					'sql'         => $sql,
				) );
			}
			return new WP_Error( $error_code, $error_message );
		}

		return (int) $affected;
	}

	/**
	 * Build a comma-separated list of backtick-quoted column names.
	 *
	 * Optionally prefixes each column with a table alias (e.g. "src.").
	 *
	 * @param array  $columns     List of raw column names.
	 * @param string $table_alias Optional alias to prefix each column with.
	 * @return string
	 */
	private function quote_column_list( array $columns, $table_alias = '' ) {
		$prefix = '';
		if ( '' !== (string) $table_alias ) {
			$prefix = $table_alias . '.';
		}

		$parts = array();
		foreach ( $columns as $column_name ) {
			$safe_column = str_replace( '`', '``', (string) $column_name );
			$parts[]     = $prefix . '`' . $safe_column . '`';
		}

		return implode( ', ', $parts );
	}

	/**
	 * Get all existing temporary sync tables in the database
	 *
	 * @return array Array of arrays with temp_name and original_name.
	 */
	private function get_existing_temp_tables() {
		global $wpdb;

		$prefix_pattern = $wpdb->prefix . self::TEMP_PREFIX;
		$db_name_escaped = str_replace( '`', '``', DB_NAME );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s",
				DB_NAME,
				$wpdb->esc_like( $prefix_pattern ) . '%'
			)
		);

		$tables = array();
		if ( ! empty( $results ) ) {
			foreach ( $results as $row ) {
				$temp_name = $row->TABLE_NAME;
				// Reconstruct original name by removing the _sync_ infix.
				$original_name = str_replace( $wpdb->prefix . self::TEMP_PREFIX, $wpdb->prefix, $temp_name );
				$tables[] = array(
					'temp_name'     => $temp_name,
					'original_name' => $original_name,
				);
			}
		}

		// Also check for non-prefixed temp tables.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$non_prefixed = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s AND TABLE_NAME NOT LIKE %s",
				DB_NAME,
				$wpdb->esc_like( self::TEMP_PREFIX ) . '%',
				$wpdb->esc_like( $prefix_pattern ) . '%'
			)
		);

		if ( ! empty( $non_prefixed ) ) {
			foreach ( $non_prefixed as $row ) {
				$temp_name = $row->TABLE_NAME;
				$stripped  = substr( $temp_name, strlen( self::TEMP_PREFIX ) );

				// Strip any leading `xxx_` identifier segment that may be a
				// source-site prefix (e.g. `wp_` in `sync_wp_posts`). We can
				// then reprefix with the TARGET's prefix so downstream
				// finalize matching (get_sync_short_table_name +
				// sync_table_matches_short_name) works regardless of source
				// prefix. Recovery path for temp tables produced by an older
				// build or by a cross-prefix push that pre-dated this fix.
				$short = $stripped;
				if ( preg_match( '/^([a-zA-Z0-9]+_)(.+)$/', $stripped, $matches ) ) {
					$leading_segment = $matches[1];
					$candidate_short = $matches[2];
					if ( $leading_segment !== $wpdb->prefix && '' !== $candidate_short ) {
						$short = $candidate_short;
					}
				}

				$original_name = $wpdb->prefix . $short;
				$tables[]      = array(
					'temp_name'     => $temp_name,
					'original_name' => $original_name,
				);
			}
		}

		return $tables;
	}
}
