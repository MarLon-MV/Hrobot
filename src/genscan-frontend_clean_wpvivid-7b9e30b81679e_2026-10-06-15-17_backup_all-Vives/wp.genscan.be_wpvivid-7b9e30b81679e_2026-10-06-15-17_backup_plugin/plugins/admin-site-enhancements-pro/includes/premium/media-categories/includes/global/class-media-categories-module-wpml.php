<?php
/**
 * WPML bridge for Media Categories.
 *
 * Keeps `asenha-media-category` term relationships in sync across WPML
 * attachment translations so frontend builders (e.g. Bricks) can resolve
 * `{post_terms_asenha-media-category:...}` on secondary-language pages.
 *
 * @package Media_Categories_Module
 */

/**
 * Sync media category terms onto WPML attachment translations.
 *
 * @since 8.9.3
 */
class Media_Categories_Module_WPML {

	/**
	 * Taxonomy slug.
	 *
	 * @var string
	 */
	const TAXONOMY = 'asenha-media-category';

	/**
	 * Option storing the completed backfill version.
	 *
	 * @var string
	 */
	const BACKFILL_OPTION = 'asenha_media_categories_wpml_term_backfill';

	/**
	 * Current backfill version.
	 *
	 * @var string
	 */
	const BACKFILL_VERSION = '1';

	/**
	 * Holds the base class object.
	 *
	 * @var object
	 */
	public $base;

	/**
	 * Whether a term sync is already in progress (re-entrancy guard).
	 *
	 * @var bool
	 */
	private $syncing = false;

	/**
	 * Whether the admin backfill already ran this request.
	 *
	 * @var bool
	 */
	private $backfill_ran = false;

	/**
	 * Constructor.
	 *
	 * @param object $base Base Plugin Class.
	 */
	public function __construct( $base ) {
		$this->base = $base;

		add_action( 'set_object_terms', array( $this, 'sync_terms_after_set_object_terms' ), 20, 6 );
		add_action( 'wpml_media_create_duplicate_attachment', array( $this, 'sync_terms_after_media_duplicate' ), 20, 2 );
		add_action( 'wpml_pro_translation_completed', array( $this, 'sync_terms_after_wpml_translation' ), 20, 3 );
		add_action( 'admin_init', array( $this, 'maybe_backfill_missing_translated_attachment_terms' ), 40 );
	}

	/**
	 * After media categories are assigned on an attachment, mirror mapped terms
	 * onto every sibling attachment translation.
	 *
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      Term IDs or slugs that were set.
	 * @param array  $tt_ids     Term taxonomy IDs.
	 * @param string $taxonomy   Taxonomy slug.
	 * @param bool   $append     Whether terms were appended.
	 * @param array  $old_tt_ids Previous term taxonomy IDs.
	 * @return void
	 */
	public function sync_terms_after_set_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append = false, $old_tt_ids = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( $this->syncing || self::TAXONOMY !== $taxonomy ) {
			return;
		}

		$object_id = (int) $object_id;
		if ( $object_id <= 0 || 'attachment' !== get_post_type( $object_id ) ) {
			return;
		}

		$this->sync_attachment_terms_to_translations( $object_id );
	}

	/**
	 * When WPML creates a media translation, copy mapped categories from the source.
	 *
	 * @param int $source_attachment_id     Source attachment ID.
	 * @param int $duplicated_attachment_id New attachment translation ID.
	 * @return void
	 */
	public function sync_terms_after_media_duplicate( $source_attachment_id, $duplicated_attachment_id ) {
		$source_attachment_id     = (int) $source_attachment_id;
		$duplicated_attachment_id = (int) $duplicated_attachment_id;

		if ( $source_attachment_id <= 0 || $duplicated_attachment_id <= 0 ) {
			return;
		}

		$this->copy_mapped_terms_to_attachment( $source_attachment_id, $duplicated_attachment_id );
	}

	/**
	 * After a WPML translation job completes for an attachment, sync categories.
	 *
	 * @param int    $new_post_id Translated post ID.
	 * @param array  $fields      Translated fields.
	 * @param object $job         Translation job.
	 * @return void
	 */
	public function sync_terms_after_wpml_translation( $new_post_id, $fields, $job ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$new_post_id = (int) $new_post_id;
		if ( $new_post_id <= 0 || 'attachment' !== get_post_type( $new_post_id ) ) {
			return;
		}

		$source_attachment_id = $this->get_source_attachment_id( $new_post_id );
		if ( $source_attachment_id <= 0 || $source_attachment_id === $new_post_id ) {
			return;
		}

		$this->copy_mapped_terms_to_attachment( $source_attachment_id, $new_post_id );
	}

	/**
	 * One-time admin backfill for attachment translations missing media categories.
	 *
	 * @return void
	 */
	public function maybe_backfill_missing_translated_attachment_terms() {
		if ( $this->backfill_ran ) {
			return;
		}

		$this->backfill_ran = true;

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( self::BACKFILL_VERSION === (string) get_option( self::BACKFILL_OPTION, '' ) ) {
			return;
		}

		$this->backfill_missing_translated_attachment_terms();
		update_option( self::BACKFILL_OPTION, self::BACKFILL_VERSION, true );
	}

	/**
	 * Repair translated attachments that are missing media category relationships.
	 *
	 * @return int Number of attachments updated.
	 */
	public function backfill_missing_translated_attachment_terms() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$source_attachment_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT tr.object_id
				FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
				INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				INNER JOIN {$wpdb->prefix}icl_translations it
					ON it.element_id = tr.object_id
					AND it.element_type = %s
				WHERE tt.taxonomy = %s
				AND p.post_type = %s
				AND ( it.source_language_code IS NULL OR it.source_language_code = '' )",
				'post_attachment',
				self::TAXONOMY,
				'attachment'
			)
		);

		if ( empty( $source_attachment_ids ) ) {
			return 0;
		}

		$updated = 0;

		foreach ( $source_attachment_ids as $source_attachment_id ) {
			$source_attachment_id = (int) $source_attachment_id;
			if ( $source_attachment_id <= 0 ) {
				continue;
			}

			if ( $this->sync_attachment_terms_to_translations( $source_attachment_id, true ) ) {
				++$updated;
			}
		}

		return $updated;
	}

	/**
	 * Mirror this attachment's media categories onto all WPML siblings.
	 *
	 * @param int  $attachment_id          Attachment ID that was just updated.
	 * @param bool $only_when_sibling_empty When true, skip siblings that already have terms.
	 * @return bool Whether any sibling was updated.
	 */
	private function sync_attachment_terms_to_translations( $attachment_id, $only_when_sibling_empty = false ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return false;
		}

		$source_terms = wp_get_object_terms(
			$attachment_id,
			self::TAXONOMY,
			array(
				'fields' => 'ids',
			)
		);

		if ( is_wp_error( $source_terms ) ) {
			return false;
		}

		$source_terms = array_values( array_unique( array_map( 'intval', (array) $source_terms ) ) );
		$translations = $this->get_attachment_translations( $attachment_id );

		if ( empty( $translations ) ) {
			return false;
		}

		$changed = false;

		foreach ( $translations as $language_code => $translation ) {
			$sibling_id = is_object( $translation ) ? (int) $translation->element_id : (int) $translation;
			$lang       = is_object( $translation ) && ! empty( $translation->language_code )
				? (string) $translation->language_code
				: (string) $language_code;

			if ( $sibling_id <= 0 || $sibling_id === $attachment_id || '' === $lang ) {
				continue;
			}

			if ( $only_when_sibling_empty && $this->attachment_has_media_category_terms( $sibling_id ) ) {
				continue;
			}

			if ( $this->assign_mapped_terms_to_attachment( $sibling_id, $source_terms, $lang ) ) {
				$changed = true;
			}
		}

		return $changed;
	}

	/**
	 * Copy mapped media categories from a source attachment onto a target attachment.
	 *
	 * @param int $source_attachment_id Source attachment ID.
	 * @param int $target_attachment_id Target attachment ID.
	 * @return bool Whether terms were assigned.
	 */
	private function copy_mapped_terms_to_attachment( $source_attachment_id, $target_attachment_id ) {
		$source_attachment_id = (int) $source_attachment_id;
		$target_attachment_id = (int) $target_attachment_id;

		if ( $source_attachment_id <= 0 || $target_attachment_id <= 0 || $source_attachment_id === $target_attachment_id ) {
			return false;
		}

		$target_lang = $this->get_attachment_language_code( $target_attachment_id );
		if ( '' === $target_lang ) {
			return false;
		}

		$source_terms = wp_get_object_terms(
			$source_attachment_id,
			self::TAXONOMY,
			array(
				'fields' => 'ids',
			)
		);

		if ( empty( $source_terms ) || is_wp_error( $source_terms ) ) {
			return false;
		}

		$source_terms = array_values( array_unique( array_map( 'intval', (array) $source_terms ) ) );

		return $this->assign_mapped_terms_to_attachment( $target_attachment_id, $source_terms, $target_lang );
	}

	/**
	 * Map source term IDs into a language and assign them to an attachment.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param array  $source_terms  Source-language term IDs.
	 * @param string $target_lang   Target language code.
	 * @return bool Whether assignment changed.
	 */
	private function assign_mapped_terms_to_attachment( $attachment_id, $source_terms, $target_lang ) {
		$attachment_id = (int) $attachment_id;
		$target_lang   = (string) $target_lang;

		if ( $attachment_id <= 0 || '' === $target_lang ) {
			return false;
		}

		$mapped_term_ids = array();

		foreach ( (array) $source_terms as $source_term_id ) {
			$mapped_term_id = $this->map_term_id_to_language( (int) $source_term_id, $target_lang );
			if ( $mapped_term_id > 0 ) {
				$mapped_term_ids[] = $mapped_term_id;
			}
		}

		$mapped_term_ids = array_values( array_unique( $mapped_term_ids ) );

		$existing_terms = wp_get_object_terms(
			$attachment_id,
			self::TAXONOMY,
			array(
				'fields' => 'ids',
			)
		);

		if ( ! is_wp_error( $existing_terms ) ) {
			$existing_terms = array_values( array_unique( array_map( 'intval', (array) $existing_terms ) ) );
			sort( $existing_terms );
			$compare = $mapped_term_ids;
			sort( $compare );
			if ( $existing_terms === $compare ) {
				return false;
			}
		}

		$this->syncing = true;
		$result        = wp_set_object_terms( $attachment_id, $mapped_term_ids, self::TAXONOMY, false );
		$this->syncing = false;

		return ! is_wp_error( $result );
	}

	/**
	 * Whether an attachment already has media category terms.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private function attachment_has_media_category_terms( $attachment_id ) {
		$terms = wp_get_object_terms(
			(int) $attachment_id,
			self::TAXONOMY,
			array(
				'fields' => 'ids',
			)
		);

		return ! empty( $terms ) && ! is_wp_error( $terms );
	}

	/**
	 * Map a media category term ID to another language.
	 *
	 * @param int    $term_id     Source term ID.
	 * @param string $target_lang Target language code.
	 * @return int
	 */
	private function map_term_id_to_language( $term_id, $target_lang ) {
		$term_id     = (int) $term_id;
		$target_lang = (string) $target_lang;

		if ( $term_id <= 0 || '' === $target_lang ) {
			return 0;
		}

		$mapped_id = apply_filters( 'wpml_object_id', $term_id, self::TAXONOMY, false, $target_lang );
		if ( ! empty( $mapped_id ) ) {
			return (int) $mapped_id;
		}

		global $sitepress;

		if ( ! is_object( $sitepress ) || ! method_exists( $sitepress, 'get_element_language_details' ) ) {
			return 0;
		}

		$element_type = 'tax_' . self::TAXONOMY;
		$details      = $sitepress->get_element_language_details( $term_id, $element_type );
		if ( ! is_object( $details ) || empty( $details->trid ) ) {
			return 0;
		}

		if ( ! method_exists( $sitepress, 'get_element_translations' ) ) {
			return 0;
		}

		$translations = $sitepress->get_element_translations( (int) $details->trid, $element_type );
		if ( ! is_array( $translations ) ) {
			return 0;
		}

		foreach ( $translations as $language_code => $translation ) {
			$translation_lang = is_object( $translation ) && ! empty( $translation->language_code )
				? (string) $translation->language_code
				: (string) $language_code;

			if ( $translation_lang === $target_lang ) {
				$element_id = is_object( $translation ) ? (int) $translation->element_id : (int) $translation;
				if ( $element_id > 0 ) {
					return $element_id;
				}
			}
		}

		return 0;
	}

	/**
	 * Get all attachment translations for a translation group.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array
	 */
	private function get_attachment_translations( $attachment_id ) {
		global $sitepress;

		$attachment_id = (int) $attachment_id;
		$element_type  = 'post_attachment';

		if ( $attachment_id <= 0 ) {
			return array();
		}

		$trid = 0;

		if ( is_object( $sitepress ) && method_exists( $sitepress, 'get_element_language_details' ) ) {
			$details = $sitepress->get_element_language_details( $attachment_id, $element_type );
			if ( is_object( $details ) && ! empty( $details->trid ) ) {
				$trid = (int) $details->trid;
			}
		}

		if ( $trid <= 0 ) {
			$trid = (int) apply_filters( 'wpml_element_trid', null, $attachment_id, $element_type );
		}

		if ( $trid <= 0 ) {
			return array();
		}

		if ( is_object( $sitepress ) && method_exists( $sitepress, 'get_element_translations' ) ) {
			$translations = $sitepress->get_element_translations( $trid, $element_type );
			if ( is_array( $translations ) ) {
				return $translations;
			}
		}

		$translations = apply_filters( 'wpml_get_element_translations', null, $trid, $element_type );

		return is_array( $translations ) ? $translations : array();
	}

	/**
	 * Resolve the source-language attachment ID for a translated attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int
	 */
	private function get_source_attachment_id( $attachment_id ) {
		$translations = $this->get_attachment_translations( (int) $attachment_id );

		foreach ( $translations as $translation ) {
			if (
				is_object( $translation )
				&& empty( $translation->source_language_code )
				&& ! empty( $translation->element_id )
			) {
				return (int) $translation->element_id;
			}
		}

		return 0;
	}

	/**
	 * Get the WPML language code for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	private function get_attachment_language_code( $attachment_id ) {
		$lang = apply_filters(
			'wpml_element_language_code',
			null,
			array(
				'element_id'   => (int) $attachment_id,
				'element_type' => 'post_attachment',
			)
		);

		return is_string( $lang ) ? $lang : '';
	}
}
