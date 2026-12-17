<?php
/**
 * Protected folder for uploads that wait for confirmation and for old versions.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Storage;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Plain files in a folder of the plugin.
// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- Failures are checked.

/**
 * Vault. Files are protected three times: the folder has a random name, web servers
 * that read .htaccess or web.config refuse access, and every file has a random name
 * with the extension ".bin", so it is never run or shown even if it is reached.
 */
final class Vault {

	private const OPTION = 'nkmr_vault';

	private const STAGING = 'staging';

	/**
	 * Absolute path of the folder, created when needed.
	 *
	 * @throws RuntimeException When the folder cannot be created.
	 */
	public function path(): string {
		$name = (string) get_option( self::OPTION, '' );

		if ( ! preg_match( '/^nkmr-[a-f0-9]{32}$/', $name ) ) {
			$name = 'nkmr-' . bin2hex( random_bytes( 16 ) );
			update_option( self::OPTION, $name, false );
		}

		/**
		 * Filters the folder for old versions. A folder outside of the public part of
		 * the server is the safest choice. Existing versions are not moved.
		 *
		 * @param string $path Absolute path, without a slash at the end.
		 */
		$path = untrailingslashit( (string) apply_filters( 'nkmr_vault_dir', wp_get_upload_dir()['basedir'] . '/' . $name ) );

		if ( ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
			throw new RuntimeException( esc_html__( 'The folder for old versions could not be created in the uploads folder.', 'nakory-media-replacement' ) );
		}

		$this->protect( $path );

		return $path;
	}

	/**
	 * Copies an upload into the vault.
	 *
	 * @param string $file File to take over.
	 * @return string Name inside the vault.
	 * @throws RuntimeException When the file cannot be stored.
	 */
	public function stage( string $file ): string {
		$name = self::STAGING . '/' . bin2hex( random_bytes( 16 ) ) . '.bin';

		$this->make( self::STAGING );
		Disk::copy( $file, $this->path() . '/' . $name );

		return $name;
	}

	/**
	 * New folder for a version.
	 *
	 * @return string Name of the folder.
	 * @throws RuntimeException When it cannot be created.
	 */
	public function folder(): string {
		$folder = bin2hex( random_bytes( 16 ) );
		$this->make( $folder );

		return $folder;
	}

	/**
	 * Stores a copy of a file in a version.
	 *
	 * @param string $folder Folder of the version.
	 * @param string $file   File to copy.
	 * @return array{name: string, size: int, hash: string}
	 * @throws RuntimeException When the copy is not identical.
	 */
	public function store( string $folder, string $file ): array {
		$name = $folder . '/' . bin2hex( random_bytes( 8 ) ) . '.bin';
		$path = $this->path() . '/' . $name;
		$hash = Disk::hash( $file );

		Disk::copy( $file, $path );

		if ( '' === $hash || Disk::hash( $path ) !== $hash ) {
			throw new RuntimeException( esc_html__( 'The backup copy of the old file is damaged. Nothing was changed.', 'nakory-media-replacement' ) );
		}

		return array(
			'name' => $name,
			'size' => (int) filesize( $path ),
			'hash' => $hash,
		);
	}

	/**
	 * Absolute path of a stored file.
	 *
	 * @param string $name Name inside the vault.
	 * @throws RuntimeException When the name is not one of the vault.
	 */
	public function file( string $name ): string {
		if ( ! preg_match( '~^(?:staging|[a-f0-9]{32})/[a-f0-9]{16,32}\.bin$~', $name ) ) {
			throw new RuntimeException( esc_html__( 'The stored file was not found.', 'nakory-media-replacement' ) );
		}

		return $this->path() . '/' . $name;
	}

	/**
	 * Deletes a stored file.
	 *
	 * @param string $name Name inside the vault.
	 */
	public function delete( string $name ): void {
		if ( '' !== $name ) {
			Disk::delete( $this->file( $name ) );
		}
	}

	/**
	 * Deletes a version folder with its files.
	 *
	 * @param string $folder Folder of the version.
	 */
	public function delete_folder( string $folder ): void {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $folder ) ) {
			return;
		}

		$path = $this->path() . '/' . $folder;

		foreach ( (array) glob( $path . '/*' ) as $file ) {
			Disk::delete( (string) $file );
		}

		@unlink( $path . '/index.php' );
		@rmdir( $path );
	}

	/**
	 * Deletes uploads nobody confirmed.
	 *
	 * @param int $age Age in seconds.
	 */
	public function sweep( int $age ): void {
		foreach ( (array) glob( $this->path() . '/' . self::STAGING . '/*.bin' ) as $file ) {
			if ( (int) @filemtime( (string) $file ) < time() - $age ) {
				Disk::delete( (string) $file );
			}
		}
	}

	/**
	 * Creates a folder inside the vault.
	 *
	 * @param string $name Folder.
	 * @throws RuntimeException When it cannot be created.
	 */
	private function make( string $name ): void {
		$path = $this->path() . '/' . $name;

		if ( ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
			throw new RuntimeException( esc_html__( 'The folder for old versions could not be created in the uploads folder.', 'nakory-media-replacement' ) );
		}
	}

	/**
	 * Writes the files that keep visitors out.
	 *
	 * @param string $path Folder.
	 */
	private function protect( string $path ): void {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><requestFiltering><fileExtensions><add fileExtension=\".bin\" allowed=\"false\" /></fileExtensions></requestFiltering></security></system.webServer></configuration>\n",
		);

		foreach ( $files as $name => $content ) {
			if ( ! is_file( $path . '/' . $name ) ) {
				@file_put_contents( $path . '/' . $name, $content );
			}
		}
	}
}
