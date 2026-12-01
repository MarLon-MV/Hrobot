<?php
/**
 * Rollback archives class.
 *
 * @since 8.7.3
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ASENHA_Rollback_Archives
 */
class ASENHA_Rollback_Archives {

	/**
	 * Helper instance.
	 *
	 * @var ASENHA_Rollback_Helper
	 */
	private $helper;

	/**
	 * Constructor.
	 *
	 * @param ASENHA_Rollback_Helper $helper Helper instance.
	 */
	public function __construct( $helper ) {
		$this->helper = $helper;
	}

	/**
	 * Get archive entries for an asset.
	 *
	 * @param string $asset_type Asset type.
	 * @param string $asset_key  Asset key.
	 * @return array
	 */
	public function get_archives( $asset_type, $asset_key ) {
		$entry = $this->helper->get_catalog_entry( $asset_type, $asset_key );

		if ( ! isset( $entry['archives'] ) || ! is_array( $entry['archives'] ) ) {
			return array();
		}

		$archives = array();

		foreach ( $entry['archives'] as $version => $archive ) {
			if ( ! is_array( $archive ) || empty( $archive['relative_path'] ) ) {
				continue;
			}

			$absolute_path = $this->helper->get_archive_absolute_path( $archive['relative_path'] );

			if ( ! file_exists( $absolute_path ) ) {
				continue;
			}

			$archives[ $version ] = $archive;
		}

		return $archives;
	}

	/**
	 * Get an archive entry by version.
	 *
	 * @param string $asset_type Asset type.
	 * @param string $asset_key  Asset key.
	 * @param string $version    Target version.
	 * @return array
	 */
	public function get_archive_by_version( $asset_type, $asset_key, $version ) {
		$archives = $this->get_archives( $asset_type, $asset_key );

		if ( isset( $archives[ $version ] ) && is_array( $archives[ $version ] ) ) {
			return $archives[ $version ];
		}

		return array();
	}

	/**
	 * Create a local rollback archive for the currently installed asset.
	 *
	 * @param array $asset_context Asset context.
	 * @return array|WP_Error
	 */
	public function create_archive( $asset_context ) {
		if ( ! is_array( $asset_context ) || empty( $asset_context['asset_type'] ) || empty( $asset_context['asset_key'] ) ) {
			return new WP_Error(
				'asenha_rollback_invalid_context',
				__( 'The rollback archive context is invalid.', 'admin-site-enhancements' )
			);
		}

		$asset_type    = $asset_context['asset_type'];
		$asset_key     = $asset_context['asset_key'];
		$current_entry = $this->helper->get_catalog_entry( $asset_type, $asset_key );

		if ( ! empty( $asset_context['current_version'] ) && isset( $current_entry['archives'][ $asset_context['current_version'] ] ) ) {
			$existing_archive = $current_entry['archives'][ $asset_context['current_version'] ];

			if ( isset( $existing_archive['relative_path'] ) && file_exists( $this->helper->get_archive_absolute_path( $existing_archive['relative_path'] ) ) ) {
				return $existing_archive;
			}
		}

		$storage_result = $this->helper->ensure_storage_root();
		if ( is_wp_error( $storage_result ) ) {
			return $storage_result;
		}

		$source_path = $this->get_source_path( $asset_context );
		if ( is_wp_error( $source_path ) ) {
			return $source_path;
		}

		$package_slug      = ! empty( $asset_context['package_slug'] ) ? $asset_context['package_slug'] : sanitize_title( $asset_context['slug'] );
		$archive_directory = dirname( $this->helper->get_archive_absolute_path( $this->helper->get_archive_relative_path( $asset_type, $package_slug, 'placeholder.zip' ) ) );

		if ( ! wp_mkdir_p( $archive_directory ) ) {
			return new WP_Error(
				'asenha_rollback_archive_directory_failed',
				__( 'The rollback archive directory could not be created.', 'admin-site-enhancements' )
			);
		}

		$archive_filename      = $this->helper->build_archive_filename( $package_slug, $asset_context['current_version'] );
		$archive_relative_path = $this->helper->get_archive_relative_path( $asset_type, $package_slug, $archive_filename );
		$archive_absolute_path = $this->helper->get_archive_absolute_path( $archive_relative_path );

		$archive_root_name = $this->get_archive_root_name( $asset_context, $source_path );
		$archive_result    = $this->create_zip_archive( $source_path, $archive_absolute_path, $archive_root_name );

		if ( is_wp_error( $archive_result ) ) {
			return $archive_result;
		}

		clearstatcache( true, $archive_absolute_path );

		$archive_meta = array(
			'version'       => (string) $asset_context['current_version'],
			'relative_path' => $archive_relative_path,
			'stored_at'     => time(),
			'size'          => file_exists( $archive_absolute_path ) ? (int) filesize( $archive_absolute_path ) : 0,
			'checksum'      => file_exists( $archive_absolute_path ) ? md5_file( $archive_absolute_path ) : '',
			'source'        => 'local_archive',
		);

		$this->persist_archive_meta( $asset_context, $archive_meta );

		return $archive_meta;
	}

	/**
	 * Persist archive metadata into the catalog entry.
	 *
	 * @param array $asset_context Asset context.
	 * @param array $archive_meta  Archive metadata.
	 * @return void
	 */
	private function persist_archive_meta( $asset_context, $archive_meta ) {
		$asset_type = $asset_context['asset_type'];
		$asset_key  = $asset_context['asset_key'];
		$entry      = $this->helper->get_catalog_entry( $asset_type, $asset_key );

		if ( ! is_array( $entry ) ) {
			$entry = array();
		}

		if ( ! isset( $entry['archives'] ) || ! is_array( $entry['archives'] ) ) {
			$entry['archives'] = array();
		}

		$entry['title']               = isset( $asset_context['name'] ) ? $asset_context['name'] : '';
		$entry['slug']                = isset( $asset_context['slug'] ) ? $asset_context['slug'] : '';
		$entry['package_slug']        = isset( $asset_context['package_slug'] ) ? $asset_context['package_slug'] : '';
		$entry['current_version']     = isset( $asset_context['current_version'] ) ? $asset_context['current_version'] : '';
		$entry['is_wordpress_org']    = ! empty( $asset_context['is_wordpress_org'] );
		$entry['wordpress_org_slug']  = isset( $asset_context['wordpress_org_slug'] ) ? $asset_context['wordpress_org_slug'] : '';
		$entry['asset_type']          = $asset_type;
		$entry['asset_key']           = $asset_key;
		$entry['archives'][ $archive_meta['version'] ] = $archive_meta;
		$entry['updated_at']          = time();

		$this->helper->set_catalog_entry( $asset_type, $asset_key, $entry );
	}

	/**
	 * Get the current source path for an asset.
	 *
	 * @param array $asset_context Asset context.
	 * @return string|WP_Error
	 */
	private function get_source_path( $asset_context ) {
		if ( 'plugin' === $asset_context['asset_type'] ) {
			$plugin_file = WP_PLUGIN_DIR . '/' . $asset_context['asset_key'];

			if ( ! file_exists( $plugin_file ) ) {
				return new WP_Error(
					'asenha_rollback_plugin_missing',
					__( 'The installed plugin files could not be found for archiving.', 'admin-site-enhancements' )
				);
			}

			$plugin_directory = dirname( $plugin_file );

			if ( '.' === dirname( $asset_context['asset_key'] ) ) {
				return new WP_Error(
					'asenha_rollback_single_file_plugin_unsupported',
					__( 'Single-file plugins are not currently supported for local rollback archives.', 'admin-site-enhancements' )
				);
			}

			return $plugin_directory;
		}

		$theme_directory = get_theme_root( $asset_context['asset_key'] ) . '/' . $asset_context['asset_key'];

		if ( ! file_exists( $theme_directory ) ) {
			return new WP_Error(
				'asenha_rollback_theme_missing',
				__( 'The installed theme files could not be found for archiving.', 'admin-site-enhancements' )
			);
		}

		return $theme_directory;
	}

	/**
	 * Get the archive root name stored inside the zip.
	 *
	 * @param array  $asset_context Asset context.
	 * @param string $source_path   Source path.
	 * @return string
	 */
	private function get_archive_root_name( $asset_context, $source_path ) {
		if ( 'plugin' === $asset_context['asset_type'] ) {
			return basename( $source_path );
		}

		return $asset_context['asset_key'];
	}

	/**
	 * Create a zip archive for a directory.
	 *
	 * @param string $source_path        Source path.
	 * @param string $archive_path       Archive path.
	 * @param string $archive_root_name  Root folder name inside the archive.
	 * @return true|WP_Error
	 */
	private function create_zip_archive( $source_path, $archive_path, $archive_root_name ) {
		if ( class_exists( 'ZipArchive' ) ) {
			$result = $this->create_zip_archive_with_ziparchive( $source_path, $archive_path, $archive_root_name );

			if ( true === $result ) {
				return true;
			}
		}

		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';

		return $this->create_zip_archive_with_pclzip( $source_path, $archive_path );
	}

	/**
	 * Create a zip archive using ZipArchive.
	 *
	 * @param string $source_path       Source path.
	 * @param string $archive_path      Archive path.
	 * @param string $archive_root_name Archive root name.
	 * @return true|WP_Error
	 */
	private function create_zip_archive_with_ziparchive( $source_path, $archive_path, $archive_root_name ) {
		$zip_archive = new ZipArchive();
		$open_result = $zip_archive->open( $archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		if ( true !== $open_result ) {
			return new WP_Error(
				'asenha_rollback_ziparchive_open_failed',
				__( 'The rollback archive could not be created.', 'admin-site-enhancements' )
			);
		}

		$source_path = wp_normalize_path( $source_path );
		$iterator    = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $source_path, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $file_info ) {
			$absolute_file = wp_normalize_path( $file_info->getPathname() );
			$relative_file = ltrim( str_replace( $source_path, '', $absolute_file ), '/' );
			$archive_file  = trailingslashit( $archive_root_name ) . $relative_file;

			if ( $file_info->isDir() ) {
				$zip_archive->addEmptyDir( trailingslashit( $archive_root_name ) . $relative_file );
			} elseif ( $file_info->isFile() ) {
				$zip_archive->addFile( $absolute_file, $archive_file );
			}
		}

		$zip_archive->close();

		return true;
	}

	/**
	 * Create a zip archive using PclZip.
	 *
	 * @param string $source_path  Source path.
	 * @param string $archive_path Archive path.
	 * @return true|WP_Error
	 */
	private function create_zip_archive_with_pclzip( $source_path, $archive_path ) {
		$archive = new PclZip( $archive_path );
		$result  = $archive->create(
			$source_path,
			PCLZIP_OPT_REMOVE_PATH,
			dirname( $source_path )
		);

		if ( 0 === $result ) {
			return new WP_Error(
				'asenha_rollback_pclzip_failed',
				$archive->errorInfo( true )
			);
		}

		return true;
	}
}
