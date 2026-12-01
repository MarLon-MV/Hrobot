<?php
/**
 * Site Backup Sync Scoped Media Resolver Class
 *
 * Discovers attachment IDs (and their relative upload paths, including
 * intermediate image sizes) that are referenced by a set of posts whose
 * post types have been selected for scoped sync. Used by the
 * "Only files used by selected posts" media sync mode.
 *
 * The resolver inspects:
 *   - `post_parent` (attachments attached to selected posts)
 *   - `_thumbnail_id` postmeta (featured images)
 *   - `post_content` (wp-image-<ID> class tokens and upload URLs)
 *   - every `postmeta` row of selected posts (numeric IDs and upload URLs)
 *   - `termmeta` for every taxonomy term associated with the selected posts
 *
 * @since 8.8.0
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Site_Backup_Sync_Scoped_Media
 */
class ASENHA_Site_Backup_Sync_Scoped_Media {

	/**
	 * Transient prefix used when caching resolver results per sync id.
	 *
	 * @var string
	 */
	const TRANSIENT_PREFIX = 'asenha_sbm_scoped_media_';

	/**
	 * Maximum number of selected post IDs we feed into a single SQL IN() clause.
	 *
	 * @var int
	 */
	const POST_IDS_CHUNK = 500;

	/**
	 * Core/internal post type slugs that live in the "WordPress core post types"
	 * column of the Sync UI and should never be treated as content post types
	 * for media-discovery purposes.
	 *
	 * @var string[]
	 */
	private $core_internal_post_types = array(
		'customize_changeset',
		'custom_css',
		'wp_font_face',
		'wp_font_family',
		'wp_global_styles',
		'nav_menu_item',
		'wp_navigation',
		'oembed_cache',
		'wp_block',
		'wp_template_part',
		'wp_template',
		'user_request',
	);

	/**
	 * Resolve attachment IDs and relative upload paths for a given post-types
	 * scope. Caches the result in a transient keyed by $sync_id for the
	 * duration of the sync operation.
	 *
	 * @param string $post_types_filter_mode Either 'selected' or 'except'.
	 * @param array  $selected_post_types    Post type slugs chosen in the UI.
	 * @param string $sync_id                Optional sync id used for transient caching.
	 * @param array  $provider_context       Optional provider-specific field and term scope.
	 * @return array {
	 *     @type int[]    $attachment_ids Unique attachment post IDs.
	 *     @type string[] $relative_paths Uploads-relative file paths (originals + sizes).
	 *     @type int[]    $post_ids       Post IDs whose attachments were discovered (capped for sanity).
	 *     @type int      $attachment_count Count of attachment IDs resolved.
	 * }
	 */
	public function resolve_for_post_types( $post_types_filter_mode, $selected_post_types, $sync_id = '', $provider_context = array() ) {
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

		$sync_id = sanitize_text_field( (string) $sync_id );
		if ( '' !== $sync_id ) {
			$cached = get_transient( self::TRANSIENT_PREFIX . $sync_id );
			if ( is_array( $cached ) && isset( $cached['attachment_ids'] ) && isset( $cached['relative_paths'] ) ) {
				return $cached;
			}
		}

		$post_ids = $this->get_scoped_post_ids( $post_types_filter_mode, $selected_post_types );

		$attachment_ids = array();

		if ( ! empty( $post_ids ) ) {
			$attachment_ids = array_merge( $attachment_ids, $this->collect_post_parent_attachments( $post_ids ) );
			$attachment_ids = array_merge( $attachment_ids, $this->collect_featured_images( $post_ids ) );
			$attachment_ids = array_merge( $attachment_ids, $this->collect_content_attachments( $post_ids ) );
			$provider = isset( $provider_context['provider'] ) ? sanitize_key( $provider_context['provider'] ) : '';
			if ( ! in_array( $provider, array( 'acf', 'meta_box' ), true ) ) {
				$attachment_ids = array_merge( $attachment_ids, $this->collect_postmeta_attachments( $post_ids ) );
				$attachment_ids = array_merge( $attachment_ids, $this->collect_term_attachments( $post_ids ) );
			} elseif ( 'meta_box' === $provider ) {
				// Meta Box post-field values are handled by the field schema,
				// but native term relationships still use standard termmeta
				// keys such as `thumbnail_id`.
				$attachment_ids = array_merge( $attachment_ids, $this->collect_term_attachments( $post_ids ) );
			}
			$attachment_ids = array_merge( $attachment_ids, $this->collect_provider_media_attachments( $post_ids, $provider_context ) );
		}

		if ( ! empty( $provider_context['term_ids'] ) ) {
			$attachment_ids = array_merge(
				$attachment_ids,
				$this->collect_provider_term_media_attachments( (array) $provider_context['term_ids'], $provider_context )
			);
		}

		$attachment_ids = array_values(
			array_unique(
				array_map( 'intval', array_filter( $attachment_ids, 'is_numeric' ) )
			)
		);

		// Only keep IDs that actually resolve to attachments in wp_posts.
		$attachment_ids = $this->filter_existing_attachment_ids( $attachment_ids );

		$relative_paths = $this->expand_to_relative_paths( $attachment_ids );

		$result = array(
			'attachment_ids'   => $attachment_ids,
			'relative_paths'   => $relative_paths,
			'post_ids'         => $post_ids,
			'attachment_count' => count( $attachment_ids ),
		);

		if ( '' !== $sync_id ) {
			set_transient( self::TRANSIENT_PREFIX . $sync_id, $result, 2 * HOUR_IN_SECONDS );
		}

		return $result;
	}

	/**
	 * Discover attachment IDs from recognized provider field values.
	 *
	 * @param int[] $post_ids         Scoped post IDs.
	 * @param array $provider_context Provider field metadata.
	 * @return int[]
	 */
	private function collect_provider_media_attachments( $post_ids, $provider_context ) {
		$provider_context = is_array( $provider_context ) ? $provider_context : array();
		$provider = isset( $provider_context['provider'] ) ? sanitize_key( $provider_context['provider'] ) : '';
		if ( ! in_array( $provider, array( 'acf', 'meta_box' ), true ) ) {
			return array();
		}

		$field_names = isset( $provider_context['field_names']['media'] ) ? (array) $provider_context['field_names']['media'] : array();
		$field_schema = isset( $provider_context['field_schema'] ) && is_array( $provider_context['field_schema'] ) ? $provider_context['field_schema'] : array();
		if ( 'meta_box' === $provider && ! empty( $field_schema ) && class_exists( 'ASENHA_Site_Backup_Sync_Posts_Provider_Meta_Box' ) ) {
			$root_schema = array();
			foreach ( $field_schema as $key => $field ) {
				if ( is_array( $field ) && ! empty( $field['contains_media'] ) ) {
					$root_schema[ sanitize_key( $key ) ] = $field;
				}
			}
			if ( empty( $root_schema ) ) {
				return array();
			}

			$rows = $this->get_provider_meta_rows_exact( $post_ids, array_keys( $root_schema ), 'post_id', 'postmeta' );
			$ids  = array();
			$provider_object = new ASENHA_Site_Backup_Sync_Posts_Provider_Meta_Box();
			foreach ( $rows as $row ) {
				$key = isset( $row['meta_key'] ) ? sanitize_key( $row['meta_key'] ) : '';
				if ( isset( $root_schema[ $key ] ) ) {
					$ids = array_merge( $ids, $provider_object->extract_media_ids( isset( $row['meta_value'] ) ? $row['meta_value'] : '', $root_schema[ $key ] ) );
				}
			}
			return $ids;
		}
		if ( empty( $field_names ) ) {
			return array();
		}

		$rows = $this->get_provider_meta_rows( $post_ids, $field_names, 'post_id', 'postmeta' );
		$ids  = array();
		foreach ( $rows as $row ) {
			$ids = array_merge(
				$ids,
				$this->extract_provider_media_ids( isset( $row['meta_value'] ) ? $row['meta_value'] : '' )
			);
		}
		return $ids;
	}

	/**
	 * Discover attachment IDs from provider taxonomy-term field values.
	 *
	 * @param int[] $term_ids         Term IDs.
	 * @param array $provider_context Provider field metadata.
	 * @return int[]
	 */
	private function collect_provider_term_media_attachments( $term_ids, $provider_context ) {
		$provider_context = is_array( $provider_context ) ? $provider_context : array();
		$provider = isset( $provider_context['provider'] ) ? sanitize_key( $provider_context['provider'] ) : '';
		if ( ! in_array( $provider, array( 'acf', 'meta_box' ), true ) || empty( $term_ids ) ) {
			return array();
		}
		// Meta Box post field groups are scoped to post objects here. Term
		// field groups use a different object type/storage model and are
		// intentionally excluded, so never interpret unrelated termmeta keys
		// as media for a Meta Box post-field scope.
		if ( 'meta_box' === $provider ) {
			return array();
		}

		$field_names = isset( $provider_context['field_names']['media'] ) ? (array) $provider_context['field_names']['media'] : array();
		if ( empty( $field_names ) ) {
			return array();
		}

		$rows = $this->get_provider_meta_rows( $term_ids, $field_names, 'term_id', 'termmeta' );
		$ids  = array();
		foreach ( $rows as $row ) {
			$ids = array_merge(
				$ids,
				$this->extract_provider_media_ids( isset( $row['meta_value'] ) ? $row['meta_value'] : '' )
			);
		}
		return $ids;
	}

	/**
	 * Query provider field rows using exact root keys.
	 *
	 * Meta Box stores nested clone/group values inside the root field's
	 * serialized value. Wildcard key matching would incorrectly include
	 * unrelated fields with similar names, so its field-aware path uses this
	 * stricter query.
	 *
	 * @param int[]    $object_ids Object IDs.
	 * @param string[] $field_names Root field names.
	 * @param string   $id_column  Foreign-key column.
	 * @param string   $table_type postmeta or termmeta.
	 * @return array
	 */
	private function get_provider_meta_rows_exact( $object_ids, $field_names, $id_column, $table_type ) {
		global $wpdb;

		$object_ids  = array_values( array_filter( array_map( 'absint', (array) $object_ids ) ) );
		$field_names = array_values( array_filter( array_map( 'sanitize_key', (array) $field_names ) ) );
		if ( empty( $object_ids ) || empty( $field_names ) ) {
			return array();
		}

		$table = 'termmeta' === $table_type ? $wpdb->termmeta : $wpdb->postmeta;
		if ( empty( $table ) ) {
			return array();
		}

		$rows = array();
		foreach ( array_chunk( $object_ids, self::POST_IDS_CHUNK ) as $chunk ) {
			$id_placeholders  = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$key_placeholders = implode( ', ', array_fill( 0, count( $field_names ), '%s' ) );
			$args             = array_merge( $chunk, $field_names );
			$sql              = "SELECT {$id_column}, meta_key, meta_value FROM {$table} WHERE {$id_column} IN ({$id_placeholders}) AND meta_key IN ({$key_placeholders})";
			$rows             = array_merge(
				$rows,
				(array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			);
		}

		return $rows;
	}

	/**
	 * Query provider field rows, including nested repeater field keys.
	 *
	 * @param int[]    $object_ids Object IDs.
	 * @param string[] $field_names Root field names.
	 * @param string   $id_column  Foreign-key column.
	 * @param string   $table_type postmeta or termmeta.
	 * @return array
	 */
	private function get_provider_meta_rows( $object_ids, $field_names, $id_column, $table_type ) {
		global $wpdb;

		$object_ids  = array_values( array_filter( array_map( 'absint', (array) $object_ids ) ) );
		$field_names = array_values( array_filter( array_map( 'sanitize_key', (array) $field_names ) ) );
		if ( empty( $object_ids ) || empty( $field_names ) ) {
			return array();
		}

		$table = 'termmeta' === $table_type ? $wpdb->termmeta : $wpdb->postmeta;
		if ( empty( $table ) ) {
			return array();
		}

		$rows = array();
		foreach ( array_chunk( $object_ids, self::POST_IDS_CHUNK ) as $chunk ) {
			$id_placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$args            = $chunk;
			$key_conditions  = array();
			foreach ( $field_names as $field_name ) {
				$key_conditions[] = '(meta_key = %s OR meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s)';
				$args[]            = $field_name;
				$args[]            = $field_name . '\_%';
				$args[]            = '%\_' . $field_name;
				$args[]            = '%\_' . $field_name . '\_%';
			}
			$sql = "SELECT {$id_column}, meta_key, meta_value FROM {$table} WHERE {$id_column} IN ({$id_placeholders}) AND (" . implode( ' OR ', $key_conditions ) . ')';
			$rows = array_merge(
				$rows,
				(array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			);
		}
		return $rows;
	}

	/**
	 * Extract recognized attachment IDs and upload URLs from a serialized ACF
	 * image/file/gallery value without treating relationship IDs as media.
	 *
	 * @param mixed $value Raw field value.
	 * @return int[]
	 */
	private function extract_provider_media_ids( $value ) {
		$value = maybe_unserialize( $value );
		if ( is_object( $value ) ) {
			return array();
		}
		if ( is_array( $value ) ) {
			$ids = array();
			foreach ( $value as $key => $child ) {
				if ( in_array( (string) $key, array( 'ID', 'id' ), true ) && is_numeric( $child ) ) {
					$ids[] = absint( $child );
					continue;
				}
				if ( is_int( $key ) && is_numeric( $child ) ) {
					$ids[] = absint( $child );
					continue;
				}
				$ids = array_merge( $ids, $this->extract_provider_media_ids( $child ) );
			}
			return $ids;
		}
		if ( is_numeric( $value ) ) {
			return array( absint( $value ) );
		}
		if ( is_string( $value ) ) {
			$json_value = json_decode( $value, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $json_value ) ) {
				return $this->extract_provider_media_ids( $json_value );
			}
			return $this->resolve_attachment_ids_in_string( $value );
		}
		return array();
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
	 * Mirrors the SQL logic of {@see ASENHA_Site_Backup_Sync_DB::build_post_type_scope_sql()}
	 * but only for the "selected"/"except" modes. Revisions follow their parent,
	 * attachments are always excluded here because they are the thing being
	 * discovered, not the source of discovery.
	 *
	 * @param string $post_types_filter_mode Either 'selected' or 'except'.
	 * @param array  $selected_post_types    Post type slugs.
	 * @return int[] Post IDs in scope (attachments and revisions excluded).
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

		// except mode: scope = all posts whose post_type is NOT in $selected_post_types,
		// and that are not attachments (we are discovering them) or revisions
		// (handled via their parent elsewhere).
		$excluded = array_values( array_unique( array_merge( $selected_post_types, array( 'attachment', 'revision' ) ) ) );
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
	 * Collect attachment IDs whose `post_parent` matches one of the scoped posts.
	 *
	 * @param int[] $post_ids Scoped post IDs.
	 * @return int[] Attachment IDs.
	 */
	private function collect_post_parent_attachments( $post_ids ) {
		global $wpdb;

		$collected = array();
		foreach ( $this->chunk_ids( $post_ids ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_parent IN ({$placeholders})",
				array_merge( array( 'attachment' ), $chunk )
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( $sql );
			$collected = array_merge( $collected, array_map( 'intval', (array) $rows ) );
		}

		return $collected;
	}

	/**
	 * Collect featured image attachment IDs for a set of posts.
	 *
	 * @param int[] $post_ids Scoped post IDs.
	 * @return int[] Attachment IDs.
	 */
	private function collect_featured_images( $post_ids ) {
		global $wpdb;

		$collected = array();
		foreach ( $this->chunk_ids( $post_ids ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = $wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$placeholders})",
				array_merge( array( '_thumbnail_id' ), $chunk )
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( $sql );
			foreach ( (array) $rows as $value ) {
				if ( is_numeric( $value ) ) {
					$collected[] = (int) $value;
				}
			}
		}

		return $collected;
	}

	/**
	 * Scan `post_content` for attachment references:
	 *   - `wp-image-<ID>` class tokens (Gutenberg image blocks).
	 *   - Upload URLs (src/href). Size-suffixed filenames are normalized back
	 *     to the original via `_wp_attached_file` lookup.
	 *
	 * @param int[] $post_ids Scoped post IDs.
	 * @return int[] Attachment IDs.
	 */
	private function collect_content_attachments( $post_ids ) {
		global $wpdb;

		$collected = array();

		foreach ( $this->chunk_ids( $post_ids ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = $wpdb->prepare(
				"SELECT post_content FROM {$wpdb->posts} WHERE ID IN ({$placeholders})",
				$chunk
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( $sql );

			foreach ( (array) $rows as $content ) {
				if ( ! is_string( $content ) || '' === $content ) {
					continue;
				}

				// Extract wp-image-<ID> class tokens first (cheapest path).
				if ( preg_match_all( '/wp-image-(\d+)/i', $content, $matches ) ) {
					foreach ( $matches[1] as $id ) {
						$collected[] = (int) $id;
					}
				}

				// Extract upload URLs and resolve them to attachment IDs.
				$collected = array_merge( $collected, $this->resolve_attachment_ids_in_string( $content ) );
			}
		}

		return $collected;
	}

	/**
	 * Scan every postmeta row of the scoped posts for attachment references:
	 *   - Pure numeric meta_value entries (validated against wp_posts below).
	 *   - Upload URLs, mapped via {@see attachment_url_to_postid()}.
	 *
	 * Meta values are not unserialized on purpose; we only grep the raw string
	 * so serialized arrays (e.g. ACF repeater fields) are still covered.
	 *
	 * @param int[] $post_ids Scoped post IDs.
	 * @return int[] Attachment IDs.
	 */
	private function collect_postmeta_attachments( $post_ids ) {
		global $wpdb;

		$collected = array();

		foreach ( $this->chunk_ids( $post_ids ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = $wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$placeholders})",
				$chunk
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $sql, ARRAY_A );

			foreach ( (array) $rows as $row ) {
				$value = isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '';
				if ( '' === $value ) {
					continue;
				}

				// Pure numeric meta_value: likely an attachment ID reference.
				if ( is_numeric( $value ) ) {
					$collected[] = (int) $value;
					continue;
				}

				// Gallery-like comma-separated numeric lists (e.g. `1,2,3`).
				if ( preg_match( '/^[\s\d,]+$/', $value ) ) {
					$ids = array_filter( array_map( 'intval', explode( ',', $value ) ) );
					foreach ( $ids as $id ) {
						$collected[] = (int) $id;
					}
					continue;
				}

				// URL-based references and wp-image-<ID> class tokens.
				$collected = array_merge( $collected, $this->resolve_attachment_ids_in_string( $value ) );

				if ( preg_match_all( '/wp-image-(\d+)/i', $value, $matches ) ) {
					foreach ( $matches[1] as $id ) {
						$collected[] = (int) $id;
					}
				}
			}
		}

		return $collected;
	}

	/**
	 * Collect attachment IDs referenced by any taxonomy terms associated with
	 * the scoped posts. Checks common meta keys that store attachment IDs
	 * (e.g. `thumbnail_id`, `term_image`, `category_image`) and also resolves
	 * any upload URLs found in termmeta values.
	 *
	 * @param int[] $post_ids Scoped post IDs.
	 * @return int[] Attachment IDs.
	 */
	private function collect_term_attachments( $post_ids ) {
		global $wpdb;

		if ( empty( $wpdb->termmeta ) ) {
			return array();
		}

		$collected          = array();
		$term_taxonomy_ids  = array();

		foreach ( $this->chunk_ids( $post_ids ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = $wpdb->prepare(
				"SELECT DISTINCT term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id IN ({$placeholders})",
				$chunk
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( $sql );
			foreach ( (array) $rows as $tt_id ) {
				$term_taxonomy_ids[] = (int) $tt_id;
			}
		}

		if ( empty( $term_taxonomy_ids ) ) {
			return array();
		}

		$term_taxonomy_ids = array_values( array_unique( $term_taxonomy_ids ) );

		$term_ids = array();
		foreach ( array_chunk( $term_taxonomy_ids, self::POST_IDS_CHUNK ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = $wpdb->prepare(
				"SELECT DISTINCT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$placeholders})",
				$chunk
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( $sql );
			foreach ( (array) $rows as $term_id ) {
				$term_ids[] = (int) $term_id;
			}
		}

		if ( empty( $term_ids ) ) {
			return array();
		}

		$term_ids     = array_values( array_unique( $term_ids ) );
		$image_keys   = array( 'thumbnail_id', '_thumbnail_id', 'term_image', 'category_image', 'image_id' );

		foreach ( array_chunk( $term_ids, self::POST_IDS_CHUNK ) as $chunk ) {
			$id_placeholders  = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$key_placeholders = implode( ', ', array_fill( 0, count( $image_keys ), '%s' ) );
			$sql              = $wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->termmeta} WHERE term_id IN ({$id_placeholders}) AND (meta_key IN ({$key_placeholders}) OR meta_value LIKE %s)",
				array_merge( $chunk, $image_keys, array( '%' . $wpdb->esc_like( '/wp-content/uploads/' ) . '%' ) )
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $sql, ARRAY_A );

			foreach ( (array) $rows as $row ) {
				$value = isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '';
				if ( '' === $value ) {
					continue;
				}
				if ( is_numeric( $value ) ) {
					$collected[] = (int) $value;
					continue;
				}
				$collected = array_merge( $collected, $this->resolve_attachment_ids_in_string( $value ) );
			}
		}

		return $collected;
	}

	/**
	 * Extract upload URLs from an arbitrary string and resolve them to
	 * attachment IDs via {@see attachment_url_to_postid()}. Handles the common
	 * case where a URL carries an intermediate size suffix (`-WxH.ext`).
	 *
	 * @param string $text Input string (post_content, meta_value, etc.).
	 * @return int[] Attachment IDs.
	 */
	private function resolve_attachment_ids_in_string( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return array();
		}

		$uploads = wp_get_upload_dir();
		$base_url = isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '';
		if ( '' === $base_url ) {
			return array();
		}

		$found = array();

		// Match any URL that starts with the uploads base URL. Accept common
		// image/file extensions but also generic file types.
		$base_pattern = preg_quote( $base_url, '/' );
		if ( preg_match_all( '/' . $base_pattern . '\/[^\s"\'<>)]+/i', $text, $matches ) ) {
			foreach ( array_unique( $matches[0] ) as $url ) {
				$attachment_id = $this->attachment_url_to_postid_with_sizes( $url );
				if ( $attachment_id > 0 ) {
					$found[] = $attachment_id;
				}
			}
		}

		return $found;
	}

	/**
	 * Resolve an upload URL to an attachment ID. Falls back to stripping a
	 * `-WxH.ext` size suffix when the direct lookup fails, because
	 * `attachment_url_to_postid()` only matches the originally-uploaded path
	 * stored in `_wp_attached_file`.
	 *
	 * @param string $url Full upload URL.
	 * @return int Attachment ID, or 0 if unresolved.
	 */
	private function attachment_url_to_postid_with_sizes( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return 0;
		}

		$attachment_id = attachment_url_to_postid( $url );
		if ( $attachment_id > 0 ) {
			return (int) $attachment_id;
		}

		// Strip a trailing size suffix before the extension: "name-1024x768.jpg" -> "name.jpg".
		$stripped = preg_replace( '/-\d+x\d+(\.[A-Za-z0-9]+)$/', '$1', $url );
		if ( is_string( $stripped ) && $stripped !== $url ) {
			$attachment_id = attachment_url_to_postid( $stripped );
			if ( $attachment_id > 0 ) {
				return (int) $attachment_id;
			}
		}

		return 0;
	}

	/**
	 * Ensure the given IDs correspond to rows in wp_posts with post_type=attachment.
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

		return array_values( array_unique( $validated ) );
	}

	/**
	 * Expand a set of attachment IDs to the full list of files they occupy on
	 * disk. For each attachment, this adds the original file (from
	 * `_wp_attached_file`) plus every intermediate size file recorded in
	 * `_wp_attachment_metadata['sizes']`, all resolved as uploads-relative paths.
	 *
	 * @param int[] $attachment_ids Attachment IDs.
	 * @return string[] Uploads-relative file paths, with forward slashes and no leading slash.
	 */
	private function expand_to_relative_paths( $attachment_ids ) {
		if ( empty( $attachment_ids ) ) {
			return array();
		}

		global $wpdb;

		$uploads  = wp_get_upload_dir();
		$basedir  = isset( $uploads['basedir'] ) ? wp_normalize_path( (string) $uploads['basedir'] ) : '';
		$basedir  = untrailingslashit( $basedir );
		$paths    = array();

		foreach ( $this->chunk_ids( $attachment_ids ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = $wpdb->prepare(
				"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$placeholders}) AND meta_key IN (%s, %s)",
				array_merge( $chunk, array( '_wp_attached_file', '_wp_attachment_metadata' ) )
			); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $sql, ARRAY_A );

			$attached = array();
			$metadata = array();
			foreach ( (array) $rows as $row ) {
				$pid  = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
				$key  = isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '';
				$raw  = isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '';
				if ( 0 === $pid || '' === $key ) {
					continue;
				}
				if ( '_wp_attached_file' === $key ) {
					$attached[ $pid ] = $raw;
				} elseif ( '_wp_attachment_metadata' === $key ) {
					// Safely unserialize metadata; if it fails skip gracefully.
					$meta = maybe_unserialize( $raw );
					if ( is_array( $meta ) ) {
						$metadata[ $pid ] = $meta;
					}
				}
			}

			foreach ( $chunk as $attachment_id ) {
				$file = isset( $attached[ $attachment_id ] ) ? trim( $attached[ $attachment_id ], '/' ) : '';
				if ( '' === $file ) {
					continue;
				}
				$normalized = $this->normalize_uploads_relative_path( $file, $basedir );
				if ( '' !== $normalized ) {
					$paths[ $normalized ] = true;
				}

				// Expand intermediate sizes relative to the original file's directory.
				$meta = isset( $metadata[ $attachment_id ] ) ? $metadata[ $attachment_id ] : array();
				if ( is_array( $meta ) && isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
					$dir = trim( str_replace( basename( $file ), '', $file ), '/' );
					foreach ( $meta['sizes'] as $size_data ) {
						if ( ! is_array( $size_data ) || empty( $size_data['file'] ) ) {
							continue;
						}
						$size_file = ( '' === $dir ? '' : $dir . '/' ) . ltrim( (string) $size_data['file'], '/' );
						$size_norm = $this->normalize_uploads_relative_path( $size_file, $basedir );
						if ( '' !== $size_norm ) {
							$paths[ $size_norm ] = true;
						}
					}
				}

				// Some sites include an `original_image` (full uncropped) - include if present.
				if ( is_array( $meta ) && ! empty( $meta['original_image'] ) ) {
					$dir       = trim( str_replace( basename( $file ), '', $file ), '/' );
					$orig_file = ( '' === $dir ? '' : $dir . '/' ) . ltrim( (string) $meta['original_image'], '/' );
					$orig_norm = $this->normalize_uploads_relative_path( $orig_file, $basedir );
					if ( '' !== $orig_norm ) {
						$paths[ $orig_norm ] = true;
					}
				}
			}
		}

		$result = array_keys( $paths );
		sort( $result );
		return $result;
	}

	/**
	 * Normalize a candidate file path to a clean uploads-relative path.
	 * Rejects anything that would escape the uploads base directory.
	 *
	 * @param string $candidate Relative or absolute path.
	 * @param string $basedir   Absolute uploads basedir (no trailing slash).
	 * @return string Relative path (forward slashes, no leading slash), or empty string.
	 */
	private function normalize_uploads_relative_path( $candidate, $basedir ) {
		$candidate = wp_normalize_path( (string) $candidate );
		if ( '' === $candidate ) {
			return '';
		}

		if ( '' !== $basedir && 0 === strpos( $candidate, $basedir ) ) {
			$candidate = substr( $candidate, strlen( $basedir ) );
		}

		$candidate = ltrim( $candidate, '/' );
		if ( '' === $candidate ) {
			return '';
		}

		// Reject directory traversal and Windows-style drive references.
		if ( false !== strpos( $candidate, '..' ) ) {
			return '';
		}
		if ( preg_match( '#^[a-zA-Z]:/#', $candidate ) ) {
			return '';
		}

		return $candidate;
	}

	/**
	 * Chunk an array of numeric IDs into smaller groups for SQL IN() clauses.
	 *
	 * @param int[] $ids IDs.
	 * @return array[]
	 */
	private function chunk_ids( $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		return array_chunk( $ids, self::POST_IDS_CHUNK );
	}
}
