<?php
/**
 * Site Backup Sync Scoped Terms Resolver Class
 *
 * Discovers the set of term_taxonomy rows (and therefore terms) that are
 * referenced by a set of posts whose post types have been selected for
 * scoped sync, then narrows them by an optional taxonomy-slug filter.
 *
 * The resolver inspects:
 *   - `term_relationships` for the scoped post IDs (finds term_taxonomy_ids)
 *   - `term_taxonomy` ancestors chain (`parent` column) so hierarchical
 *     taxonomies render correctly on the destination site
 *   - `taxonomy` column on `term_taxonomy` to apply the selected/except filter
 *   - `termmeta` keys commonly used to store a term's feature image
 *     (to merge those attachments into the scoped-media set)
 *
 * Output is consumed by class-site-backup-sync-db.php when exporting and
 * finalizing the four term-related tables (terms, termmeta, term_taxonomy,
 * term_relationships).
 *
 * @since 8.9.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Sync_Scoped_Terms
 */
class ASENHA_Site_Backup_Sync_Scoped_Terms {

	/**
	 * Transient prefix used when caching resolver results per sync id.
	 *
	 * @var string
	 */
	const TRANSIENT_PREFIX = 'asenha_sbm_scoped_terms_';

	/**
	 * Maximum number of IDs we feed into a single SQL IN() clause.
	 *
	 * @var int
	 */
	const IDS_CHUNK = 500;

	/**
	 * Hard safety cap on the ancestor walker loop (iteration count).
	 *
	 * @var int
	 */
	const ANCESTOR_MAX_ITERATIONS = 1000;

	/**
	 * Hard safety cap on the total number of term_taxonomy rows we collect
	 * during the ancestor walk. Prevents pathological growth on sites with
	 * unusually deep or corrupt term hierarchies.
	 *
	 * @var int
	 */
	const ANCESTOR_MAX_NODES = 100000;

	/**
	 * Termmeta keys commonly used to store a term's feature image (attachment ID).
	 *
	 * @var string[]
	 */
	private $term_image_meta_keys = array(
		'thumbnail_id',
		'_thumbnail_id',
		'term_image',
		'category_image',
		'image_id',
	);

	/**
	 * Resolve the scoped set of term data for a given post-types scope and
	 * taxonomy filter. Result is cached per sync id in a transient.
	 *
	 * @param string $post_types_filter_mode Either 'selected' or 'except'.
	 * @param array  $selected_post_types    Post type slugs chosen in the UI.
	 * @param array  $scoped_attachment_ids  Optional attachment IDs from the scoped-media resolver; unused directly but retained so callers can pass the full sync context.
	 * @param array  $asenha_cpt_defs_scope  Optional ASE CPT definitions scope (mode + selected_slugs).
	 * @param string $taxonomies_filter_mode Either 'all', 'selected', or 'except'.
	 * @param array  $selected_taxonomies    Taxonomy slugs selected in the UI.
	 * @param string $sync_id                Optional sync id used for transient caching.
	 * @param array  $provider_term_ids     Optional term IDs discovered in provider-specific field values.
	 * @return array {
	 *     @type int[]    $term_taxonomy_ids         Unique term_taxonomy IDs in scope (after ancestor expansion + taxonomy filter).
	 *     @type int[]    $term_ids                  Unique term IDs derived from the surviving term_taxonomy rows.
	 *     @type string[] $taxonomy_slugs            Distinct taxonomy slugs represented in the scope.
	 *     @type int[]    $term_image_attachment_ids Attachment IDs referenced by term images in termmeta.
	 *     @type array    $counts                    { term_taxonomy_ids, term_ids, term_image_attachment_ids }
	 * }
	 */
	public function resolve_for_scope( $post_types_filter_mode, $selected_post_types, $scoped_attachment_ids = array(), $asenha_cpt_defs_scope = array(), $taxonomies_filter_mode = 'all', $selected_taxonomies = array(), $sync_id = '', $provider_term_ids = array() ) {
		unset( $scoped_attachment_ids, $asenha_cpt_defs_scope ); // Not consumed here; kept in signature for orchestrator symmetry.
		$provider_term_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $provider_term_ids ) ) ) );

		$post_types_filter_mode = (string) $post_types_filter_mode;
		if ( ! in_array( $post_types_filter_mode, array( 'selected', 'except' ), true ) ) {
			$post_types_filter_mode = 'selected';
		}

		$selected_post_types = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_key', (array) $selected_post_types )
				)
			)
		);

		$taxonomies_filter_mode = sanitize_key( (string) $taxonomies_filter_mode );
		if ( ! in_array( $taxonomies_filter_mode, array( 'all', 'selected', 'except' ), true ) ) {
			$taxonomies_filter_mode = 'all';
		}

		$selected_taxonomies = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_key', (array) $selected_taxonomies )
				)
			)
		);

		// Collapse selected/except + empty list to 'all' so downstream SQL
		// treats the filter uniformly.
		if ( 'all' !== $taxonomies_filter_mode && empty( $selected_taxonomies ) ) {
			$taxonomies_filter_mode = 'all';
		}

		$sync_id = sanitize_text_field( (string) $sync_id );
		if ( '' !== $sync_id ) {
			$cached = get_transient( self::TRANSIENT_PREFIX . $sync_id );
			if ( is_array( $cached ) && isset( $cached['term_taxonomy_ids'] ) && isset( $cached['term_ids'] ) ) {
				return $cached;
			}
		}

		$post_ids = $this->get_scoped_post_ids( $post_types_filter_mode, $selected_post_types );

		$term_taxonomy_ids = array();

		if ( ! empty( $post_ids ) ) {
			$term_taxonomy_ids = $this->collect_term_taxonomy_ids_for_posts( $post_ids );
		}
		if ( ! empty( $provider_term_ids ) ) {
			$term_taxonomy_ids = array_merge(
				$term_taxonomy_ids,
				$this->get_term_taxonomy_ids_for_term_ids( $provider_term_ids )
			);
		}

		// Expand with hierarchical ancestors so destination sites can render
		// the full taxonomy tree (parent categories, etc.).
		$term_taxonomy_ids = $this->expand_ancestors( $term_taxonomy_ids );

		// Apply the selected/except taxonomy filter.
		list( $term_taxonomy_ids, $taxonomy_slugs ) = $this->apply_taxonomy_filter(
			$term_taxonomy_ids,
			$taxonomies_filter_mode,
			$selected_taxonomies
		);

		// Derive term_ids from the surviving term_taxonomy rows.
		$term_ids = $this->get_term_ids_for_term_taxonomies( $term_taxonomy_ids );

		// Collect attachment IDs from termmeta (term images).
		$term_image_attachment_ids = $this->collect_term_image_attachment_ids( $term_ids );

		$result = array(
			'term_taxonomy_ids'         => $term_taxonomy_ids,
			'term_ids'                  => $term_ids,
			'taxonomy_slugs'            => $taxonomy_slugs,
			'term_image_attachment_ids' => $term_image_attachment_ids,
			'counts'                    => array(
				'term_taxonomy_ids'         => count( $term_taxonomy_ids ),
				'term_ids'                  => count( $term_ids ),
				'term_image_attachment_ids' => count( $term_image_attachment_ids ),
			),
		);

		if ( '' !== $sync_id ) {
			set_transient( self::TRANSIENT_PREFIX . $sync_id, $result, 2 * HOUR_IN_SECONDS );
		}

		return $result;
	}

	/**
	 * Delete the cached resolver result for a given sync id.
	 *
	 * @param string $sync_id Sync identifier.
	 * @return void
	 */
	public function forget_cached_resolution( $sync_id ) {
		$sync_id = sanitize_text_field( (string) $sync_id );
		if ( '' === $sync_id ) {
			return;
		}
		delete_transient( self::TRANSIENT_PREFIX . $sync_id );
	}

	/**
	 * Return the set of post IDs in scope for a post-types filter.
	 *
	 * Mirrors the scoped-media resolver: revisions follow their parent and
	 * attachments are excluded here because they are not sources of
	 * taxonomy associations in the typical WordPress data model.
	 *
	 * @param string $post_types_filter_mode Either 'selected' or 'except'.
	 * @param array  $selected_post_types    Post type slugs.
	 * @return int[] Post IDs in scope.
	 */
	private function get_scoped_post_ids( $post_types_filter_mode, $selected_post_types ) {
		global $wpdb;

		$parent_post_types = array_values( array_diff( $selected_post_types, array( 'revision', 'attachment' ) ) );

		if ( 'selected' === $post_types_filter_mode ) {
			if ( empty( $parent_post_types ) ) {
				return array();
			}

			$placeholders = implode( ', ', array_fill( 0, count( $parent_post_types ), '%s' ) );
			$sql          = $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$placeholders})",
				$parent_post_types
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( $sql );
			return array_values( array_unique( array_map( 'intval', (array) $rows ) ) );
		}

		// except mode: posts whose post_type is NOT in the excluded set (and not attachments/revisions).
		$excluded     = array_values( array_unique( array_merge( $selected_post_types, array( 'attachment', 'revision' ) ) ) );
		$placeholders = implode( ', ', array_fill( 0, count( $excluded ), '%s' ) );
		$sql          = $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type NOT IN ({$placeholders})",
			$excluded
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col( $sql );
		return array_values( array_unique( array_map( 'intval', (array) $rows ) ) );
	}

	/**
	 * Collect distinct term_taxonomy IDs attached to any of the scoped posts
	 * via the term_relationships pivot table.
	 *
	 * @param int[] $post_ids Scoped post IDs.
	 * @return int[] term_taxonomy IDs.
	 */
	private function collect_term_taxonomy_ids_for_posts( $post_ids ) {
		global $wpdb;

		$collected = array();
		foreach ( $this->chunk_ids( $post_ids ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = $wpdb->prepare(
				"SELECT DISTINCT term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id IN ({$placeholders})",
				$chunk
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( $sql );
			foreach ( (array) $rows as $tt_id ) {
				$tt_id = (int) $tt_id;
				if ( $tt_id > 0 ) {
					$collected[] = $tt_id;
				}
			}
		}

		return array_values( array_unique( $collected ) );
	}

	/**
	 * Walk the hierarchical ancestor chain of each term_taxonomy row so that
	 * parent categories are included in scope. Uses `term_taxonomy.parent`
	 * (which stores a term_id, not a term_taxonomy_id) and resolves it back
	 * to the corresponding term_taxonomy row within the same taxonomy.
	 *
	 * Bounded by ANCESTOR_MAX_ITERATIONS / ANCESTOR_MAX_NODES to defend
	 * against cyclic or corrupt hierarchies.
	 *
	 * @param int[] $term_taxonomy_ids Starting term_taxonomy IDs.
	 * @return int[] Expanded set including ancestors.
	 */
	private function expand_ancestors( $term_taxonomy_ids ) {
		global $wpdb;

		$term_taxonomy_ids = array_values( array_unique( array_map( 'intval', (array) $term_taxonomy_ids ) ) );
		if ( empty( $term_taxonomy_ids ) ) {
			return array();
		}

		$visited = array_fill_keys( $term_taxonomy_ids, true );
		$queue   = $term_taxonomy_ids;
		$iteration = 0;

		while ( ! empty( $queue ) ) {
			$iteration++;
			if ( $iteration > self::ANCESTOR_MAX_ITERATIONS ) {
				break;
			}
			if ( count( $visited ) > self::ANCESTOR_MAX_NODES ) {
				break;
			}

			// Step 1: fetch parent term_ids (and taxonomy) for the current frontier.
			$parent_map = array(); // term_taxonomy_id => parent term_id.
			$tax_map    = array(); // term_taxonomy_id => taxonomy.
			foreach ( array_chunk( $queue, self::IDS_CHUNK ) as $chunk ) {
				$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
				$sql          = $wpdb->prepare(
					"SELECT term_taxonomy_id, taxonomy, parent FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$placeholders})",
					$chunk
				); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$rows = $wpdb->get_results( $sql, ARRAY_A );
				foreach ( (array) $rows as $row ) {
					$tt_id  = isset( $row['term_taxonomy_id'] ) ? (int) $row['term_taxonomy_id'] : 0;
					$parent = isset( $row['parent'] ) ? (int) $row['parent'] : 0;
					$tax    = isset( $row['taxonomy'] ) ? (string) $row['taxonomy'] : '';
					if ( $tt_id <= 0 ) {
						continue;
					}
					$parent_map[ $tt_id ] = $parent;
					$tax_map[ $tt_id ]    = $tax;
				}
			}

			// Step 2: resolve parent term_ids back to term_taxonomy_ids within
			// the same taxonomy (one term_id can have multiple taxonomies).
			$next_queue = array();
			$parents_by_taxonomy = array();
			foreach ( $parent_map as $tt_id => $parent_term_id ) {
				if ( $parent_term_id <= 0 ) {
					continue;
				}
				$taxonomy = isset( $tax_map[ $tt_id ] ) ? $tax_map[ $tt_id ] : '';
				if ( '' === $taxonomy ) {
					continue;
				}
				if ( ! isset( $parents_by_taxonomy[ $taxonomy ] ) ) {
					$parents_by_taxonomy[ $taxonomy ] = array();
				}
				$parents_by_taxonomy[ $taxonomy ][] = $parent_term_id;
			}

			foreach ( $parents_by_taxonomy as $taxonomy => $parent_ids ) {
				$parent_ids = array_values( array_unique( array_map( 'intval', $parent_ids ) ) );
				foreach ( array_chunk( $parent_ids, self::IDS_CHUNK ) as $chunk ) {
					$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
					$sql          = $wpdb->prepare(
						"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND term_id IN ({$placeholders})",
						array_merge( array( $taxonomy ), $chunk )
					); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$rows = $wpdb->get_col( $sql );
					foreach ( (array) $rows as $new_tt_id ) {
						$new_tt_id = (int) $new_tt_id;
						if ( $new_tt_id <= 0 || isset( $visited[ $new_tt_id ] ) ) {
							continue;
						}
						$visited[ $new_tt_id ]     = true;
						$next_queue[ $new_tt_id ]  = true;
					}
				}
			}

			$queue = array_keys( $next_queue );
		}

		$expanded = array_keys( $visited );
		sort( $expanded );
		return $expanded;
	}

	/**
	 * Apply the taxonomy-slug filter (selected/except) to the current set of
	 * term_taxonomy IDs by joining their `taxonomy` column. Also returns the
	 * distinct taxonomy slugs represented in the surviving scope.
	 *
	 * @param int[]  $term_taxonomy_ids      Candidate term_taxonomy IDs.
	 * @param string $taxonomies_filter_mode Either 'all', 'selected', or 'except'.
	 * @param array  $selected_taxonomies    Taxonomy slugs.
	 * @return array { int[] filtered_ids, string[] taxonomy_slugs }
	 */
	private function apply_taxonomy_filter( $term_taxonomy_ids, $taxonomies_filter_mode, $selected_taxonomies ) {
		global $wpdb;

		$term_taxonomy_ids = array_values( array_unique( array_map( 'intval', (array) $term_taxonomy_ids ) ) );
		if ( empty( $term_taxonomy_ids ) ) {
			return array( array(), array() );
		}

		$filtered_ids   = array();
		$taxonomy_slugs = array();

		foreach ( array_chunk( $term_taxonomy_ids, self::IDS_CHUNK ) as $chunk ) {
			$id_placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql_args        = $chunk;
			$sql             = "SELECT term_taxonomy_id, taxonomy FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$id_placeholders})";

			if ( 'selected' === $taxonomies_filter_mode && ! empty( $selected_taxonomies ) ) {
				$tax_placeholders = implode( ', ', array_fill( 0, count( $selected_taxonomies ), '%s' ) );
				$sql             .= " AND taxonomy IN ({$tax_placeholders})";
				$sql_args         = array_merge( $sql_args, $selected_taxonomies );
			} elseif ( 'except' === $taxonomies_filter_mode && ! empty( $selected_taxonomies ) ) {
				$tax_placeholders = implode( ', ', array_fill( 0, count( $selected_taxonomies ), '%s' ) );
				$sql             .= " AND taxonomy NOT IN ({$tax_placeholders})";
				$sql_args         = array_merge( $sql_args, $selected_taxonomies );
			}

			$prepared = $wpdb->prepare( $sql, $sql_args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $prepared, ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$tt_id = isset( $row['term_taxonomy_id'] ) ? (int) $row['term_taxonomy_id'] : 0;
				$tax   = isset( $row['taxonomy'] ) ? (string) $row['taxonomy'] : '';
				if ( $tt_id <= 0 ) {
					continue;
				}
				$filtered_ids[] = $tt_id;
				if ( '' !== $tax ) {
					$taxonomy_slugs[ $tax ] = true;
				}
			}
		}

		$filtered_ids   = array_values( array_unique( $filtered_ids ) );
		$taxonomy_slugs = array_keys( $taxonomy_slugs );
		sort( $filtered_ids );
		sort( $taxonomy_slugs );

		return array( $filtered_ids, $taxonomy_slugs );
	}

	/**
	 * Derive the unique set of term_ids corresponding to the given
	 * term_taxonomy_ids. One term_id can point at multiple taxonomies, but
	 * we only care about the surviving ones after filtering.
	 *
	 * @param int[] $term_taxonomy_ids
	 * @return int[]
	 */
	private function get_term_ids_for_term_taxonomies( $term_taxonomy_ids ) {
		global $wpdb;

		$term_taxonomy_ids = array_values( array_unique( array_map( 'intval', (array) $term_taxonomy_ids ) ) );
		if ( empty( $term_taxonomy_ids ) ) {
			return array();
		}

		$term_ids = array();
		foreach ( array_chunk( $term_taxonomy_ids, self::IDS_CHUNK ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = $wpdb->prepare(
				"SELECT DISTINCT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$placeholders})",
				$chunk
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( $sql );
			foreach ( (array) $rows as $term_id ) {
				$term_id = (int) $term_id;
				if ( $term_id > 0 ) {
					$term_ids[] = $term_id;
				}
			}
		}

		$term_ids = array_values( array_unique( $term_ids ) );
		sort( $term_ids );
		return $term_ids;
	}

	/**
	 * Resolve term-taxonomy rows for provider-discovered term IDs.
	 *
	 * ACF taxonomy fields can store term IDs in postmeta without creating a
	 * native post-to-term relationship. Those IDs still need their complete
	 * term and taxonomy rows transferred.
	 *
	 * @param int[] $term_ids Term IDs.
	 * @return int[] Term-taxonomy IDs.
	 */
	private function get_term_taxonomy_ids_for_term_ids( $term_ids ) {
		global $wpdb;

		$term_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $term_ids ) ) ) );
		if ( empty( $term_ids ) ) {
			return array();
		}

		$term_taxonomy_ids = array();
		foreach ( array_chunk( $term_ids, self::IDS_CHUNK ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = $wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id IN ({$placeholders})",
				$chunk
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( $sql );
			foreach ( (array) $rows as $term_taxonomy_id ) {
				$term_taxonomy_id = absint( $term_taxonomy_id );
				if ( $term_taxonomy_id > 0 ) {
					$term_taxonomy_ids[] = $term_taxonomy_id;
				}
			}
		}

		return array_values( array_unique( $term_taxonomy_ids ) );
	}

	/**
	 * Collect attachment IDs referenced by termmeta entries of the given
	 * term IDs. Covers both meta_key-based references (common feature-image
	 * keys) and value-based URL references into /wp-content/uploads/.
	 *
	 * @param int[] $term_ids Term IDs.
	 * @return int[] Attachment IDs.
	 */
	private function collect_term_image_attachment_ids( $term_ids ) {
		global $wpdb;

		if ( empty( $term_ids ) || empty( $wpdb->termmeta ) ) {
			return array();
		}

		$candidate_ids = array();

		foreach ( array_chunk( $term_ids, self::IDS_CHUNK ) as $chunk ) {
			$id_placeholders  = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$key_placeholders = implode( ', ', array_fill( 0, count( $this->term_image_meta_keys ), '%s' ) );
			$like             = '%' . $wpdb->esc_like( '/wp-content/uploads/' ) . '%';
			$sql              = $wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->termmeta} WHERE term_id IN ({$id_placeholders}) AND (meta_key IN ({$key_placeholders}) OR meta_value LIKE %s)",
				array_merge( $chunk, $this->term_image_meta_keys, array( $like ) )
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $sql, ARRAY_A );

			foreach ( (array) $rows as $row ) {
				$value = isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '';
				if ( '' === $value ) {
					continue;
				}

				if ( is_numeric( $value ) ) {
					$candidate_ids[] = (int) $value;
					continue;
				}

				$candidate_ids = array_merge( $candidate_ids, $this->resolve_attachment_ids_in_string( $value ) );
			}
		}

		$candidate_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $candidate_ids ),
					function( $id ) {
						return $id > 0;
					}
				)
			)
		);

		return $this->filter_existing_attachment_ids( $candidate_ids );
	}

	/**
	 * Extract upload URLs from an arbitrary string and resolve them to
	 * attachment IDs via attachment_url_to_postid(). Mirrors the helper
	 * used by the scoped-media resolver.
	 *
	 * @param string $text Input string.
	 * @return int[] Attachment IDs.
	 */
	private function resolve_attachment_ids_in_string( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return array();
		}

		$uploads  = wp_get_upload_dir();
		$base_url = isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '';
		if ( '' === $base_url ) {
			return array();
		}

		$found = array();

		$base_pattern = preg_quote( $base_url, '/' );
		if ( preg_match_all( '/' . $base_pattern . '\/[^\s"\'<>)]+/i', $text, $matches ) ) {
			foreach ( array_unique( $matches[0] ) as $url ) {
				$attachment_id = attachment_url_to_postid( $url );
				if ( ! $attachment_id ) {
					// Strip a trailing size suffix: "name-1024x768.jpg" -> "name.jpg".
					$stripped = preg_replace( '/-\d+x\d+(\.[A-Za-z0-9]+)$/', '$1', $url );
					if ( is_string( $stripped ) && $stripped !== $url ) {
						$attachment_id = attachment_url_to_postid( $stripped );
					}
				}
				if ( $attachment_id > 0 ) {
					$found[] = (int) $attachment_id;
				}
			}
		}

		return $found;
	}

	/**
	 * Ensure the given IDs correspond to attachment rows in wp_posts.
	 *
	 * @param int[] $attachment_ids Candidate IDs.
	 * @return int[] Validated attachment IDs.
	 */
	private function filter_existing_attachment_ids( $attachment_ids ) {
		global $wpdb;

		if ( empty( $attachment_ids ) ) {
			return array();
		}

		$validated = array();
		foreach ( $this->chunk_ids( $attachment_ids ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND ID IN ({$placeholders})",
				array_merge( array( 'attachment' ), $chunk )
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( $sql );
			foreach ( (array) $rows as $id ) {
				$validated[] = (int) $id;
			}
		}

		$validated = array_values( array_unique( $validated ) );
		sort( $validated );
		return $validated;
	}

	/**
	 * Chunk an array of numeric IDs into smaller groups for SQL IN() clauses.
	 *
	 * @param int[] $ids IDs.
	 * @return array[]
	 */
	private function chunk_ids( $ids ) {
		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', (array) $ids ),
					function( $id ) {
						return $id > 0;
					}
				)
			)
		);
		if ( empty( $ids ) ) {
			return array();
		}
		return array_chunk( $ids, self::IDS_CHUNK );
	}
}
