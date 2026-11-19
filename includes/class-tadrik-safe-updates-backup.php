<?php
/**
 * Copies of plugins and themes taken just before WordPress replaces them, and putting them back.
 *
 * Copies are zip files (a zip can't be run as PHP from the web) with an unguessable name, in
 * wp-content/tadrik-safe-updates/, which also gets an index.php and a deny-all .htaccess.
 * A copy is deleted once the update passes its test, or once it has been put back.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Backup and restore.
 */
final class Tadrik_Safe_Updates_Backup {

	/**
	 * Folder that holds the copies.
	 *
	 * @return string
	 */
	public static function dir() {
		return trailingslashit( WP_CONTENT_DIR ) . 'tadrik-safe-updates';
	}

	/**
	 * Whether copies can be made on this server.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( 'ZipArchive' );
	}

	/**
	 * Zip the current version of an item.
	 *
	 * @param array $item Updated item ('type', 'slug', 'dir', 'old_version').
	 * @return string|WP_Error Path of the zip.
	 */
	public static function make( array $item ) {
		if ( ! self::available() ) {
			return new WP_Error( 'tadrik_safe_updates_no_zip', __( 'this server has no ZipArchive', 'tadrik-safe-updates' ) );
		}
		$source = isset( $item['dir'] ) ? untrailingslashit( (string) $item['dir'] ) : '';
		if ( '' === $source || ! is_dir( $source ) ) {
			return new WP_Error( 'tadrik_safe_updates_no_source', __( 'the current version could not be found on disk', 'tadrik-safe-updates' ) );
		}
		$folder = self::ensure_dir();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}

		$file = trailingslashit( $folder ) . sanitize_file_name( $item['type'] . '-' . $item['slug'] . '-' . $item['old_version'] ) . '-' . wp_generate_password( 12, false ) . '.zip';
		$zip  = new ZipArchive();
		if ( true !== $zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'tadrik_safe_updates_zip_open', __( 'the copy could not be created', 'tadrik-safe-updates' ) );
		}

		$root  = basename( $source );
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);
		$zip->addEmptyDir( $root );
		foreach ( $files as $path => $info ) {
			$relative = $root . '/' . str_replace( '\\', '/', substr( $path, strlen( $source ) + 1 ) );
			if ( $info->isDir() ) {
				$zip->addEmptyDir( $relative );
			} elseif ( $info->isReadable() ) {
				$zip->addFile( $path, $relative );
			}
		}
		if ( ! $zip->close() || ! file_exists( $file ) || filesize( $file ) <= 0 ) {
			wp_delete_file( $file );
			return new WP_Error( 'tadrik_safe_updates_zip_close', __( 'the copy could not be written', 'tadrik-safe-updates' ) );
		}
		return $file;
	}

	/**
	 * Put a copy back in place of the current files.
	 *
	 * @param array $item Updated item with 'backup', 'type', 'slug', 'dir'.
	 * @return true|WP_Error
	 */
	public static function restore( array $item ) {
		global $wp_filesystem;

		if ( empty( $item['backup'] ) || ! file_exists( $item['backup'] ) ) {
			return new WP_Error( 'tadrik_safe_updates_no_backup', __( 'the copy is missing', 'tadrik-safe-updates' ) );
		}
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		if ( ! $wp_filesystem ) {
			return new WP_Error( 'tadrik_safe_updates_no_fs', __( 'WordPress could not get write access to the files', 'tadrik-safe-updates' ) );
		}

		$root   = 'theme' === $item['type'] ? $wp_filesystem->wp_themes_dir() : $wp_filesystem->wp_plugins_dir();
		$root   = trailingslashit( (string) $root );
		$target = $root . $item['slug'];
		if ( $wp_filesystem->is_dir( $target ) && ! $wp_filesystem->delete( $target, true ) ) {
			return new WP_Error( 'tadrik_safe_updates_delete', __( 'the new version could not be removed', 'tadrik-safe-updates' ) );
		}
		$result = unzip_file( $item['backup'], $root );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::flush( isset( $item['dir'] ) ? (string) $item['dir'] : '' );
		return true;
	}

	/**
	 * Delete one copy.
	 *
	 * @param string $file Zip path.
	 */
	public static function delete( $file ) {
		$file = (string) $file;
		if ( '' !== $file && 0 === strpos( wp_normalize_path( $file ), wp_normalize_path( self::dir() ) ) && file_exists( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Delete copies older than $max_age seconds (left behind by an update that never finished).
	 *
	 * @param int $max_age Seconds.
	 */
	public static function prune( $max_age ) {
		$files = glob( trailingslashit( self::dir() ) . '*.zip' );
		foreach ( (array) $files as $file ) {
			if ( filemtime( $file ) < time() - (int) $max_age ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Delete the whole folder (uninstall).
	 */
	public static function remove_all() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		// Not GLOB_BRACE: some systems (musl) don't have it.
		$files = array_merge( (array) glob( trailingslashit( $dir ) . '*' ), array( trailingslashit( $dir ) . '.htaccess' ) );
		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Make sure PHP sees the restored files, not cached old ones.
	 *
	 * @param string $dir Folder of the item.
	 */
	public static function flush( $dir ) {
		clearstatcache();
		if ( '' !== $dir && function_exists( 'wp_opcache_invalidate_directory' ) ) {
			wp_opcache_invalidate_directory( $dir );
		}
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( true );
		}
		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache();
		}
	}

	/**
	 * Create the copies folder with its guards.
	 *
	 * @return string|WP_Error
	 */
	private static function ensure_dir() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'tadrik_safe_updates_mkdir', __( 'the copies folder could not be created in wp-content', 'tadrik-safe-updates' ) );
		}
		$guards = array(
			'index.php' => "<?php\n// Silence is golden.\n",
			'.htaccess' => "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
		);
		foreach ( $guards as $name => $content ) {
			$path = trailingslashit( $dir ) . $name;
			if ( ! file_exists( $path ) ) {
				file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
		return $dir;
	}
}
