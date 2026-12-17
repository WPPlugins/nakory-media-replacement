<?php
/**
 * Registers the files built by Vite.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Core;

use Nakory\MediaReplacement\Admin\Strings;
use Nakory\MediaReplacement\Rest\Controller;
use Nakory\MediaReplacement\Security\FileTypes;
use Nakory\MediaReplacement\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Asset manager. The bundles are classic scripts, not ES modules: the replacement window
 * opens inside other editors (Elementor, Divi), which print classic scripts only.
 */
final class Assets implements Hookable {

	/** Replacement window. */
	public const REPLACE = 'nkmr-replace';

	/** Version marks in the media window. */
	public const MEDIA = 'nkmr-media';

	/** Settings and log screens. */
	public const ADMIN = 'nkmr-admin';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct(
		private readonly Settings $settings,
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		// Wherever WordPress opens the media library, in any editor, also on the front end.
		add_action( 'wp_enqueue_media', array( $this, 'enqueue_media' ) );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue_replace' ) );
	}

	/**
	 * Loads the version marks, also for users who may not replace files.
	 */
	public function enqueue_media(): void {
		$this->enqueue( self::MEDIA, 'media', array( 'media-views' ) );
	}

	/**
	 * Loads the replacement window for users who may use it.
	 */
	public function enqueue_replace(): void {
		if ( ! current_user_can( Access::REPLACE ) || wp_script_is( self::REPLACE ) ) {
			return;
		}

		$this->enqueue( self::REPLACE, 'replace' );

		wp_add_inline_script(
			self::REPLACE,
			'window.nkmrReplace = ' . wp_json_encode(
				array(
					'rest'     => esc_url_raw( rest_url( Controller::REST_NAMESPACE . '/' ) ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
					'accept'   => $this->accept(),
					'maxBytes' => $this->settings->max_bytes(),
					'i18n'     => Strings::all(),
				),
				JSON_HEX_TAG | JSON_UNESCAPED_SLASHES
			) . ';',
			'before'
		);
	}

	/**
	 * Loads the styles and the script of the plugin screens.
	 */
	public function enqueue_admin(): void {
		$this->enqueue( self::ADMIN, 'admin' );

		wp_add_inline_script(
			self::ADMIN,
			'window.nkmrAdmin = ' . wp_json_encode(
				array(
					'unsaved' => __( 'You have unsaved changes', 'nakory-media-replacement' ),
				),
				JSON_HEX_TAG
			) . ';',
			'before'
		);
	}

	/**
	 * Enqueues a bundle with its stylesheet.
	 *
	 * @param string   $handle Handle.
	 * @param string   $name   File name without extension.
	 * @param string[] $deps   Scripts it needs.
	 */
	private function enqueue( string $handle, string $name, array $deps = array() ): void {
		foreach ( array( 'js', 'css' ) as $type ) {
			$file = 'assets/dist/' . $name . '.' . $type;

			if ( ! is_readable( NKMR_PATH . $file ) ) {
				continue;
			}

			$version = NKMR_VERSION . '-' . filemtime( NKMR_PATH . $file );

			if ( 'js' === $type ) {
				wp_enqueue_script( $handle, NKMR_URL . $file, $deps, $version, true );
			} else {
				wp_enqueue_style( $handle, NKMR_URL . $file, array(), $version );
			}
		}
	}

	/**
	 * Allowed extensions by family, for the file picker.
	 *
	 * @return array<string, string>
	 */
	private function accept(): array {
		$accept = array();

		foreach ( $this->settings->types() as $type ) {
			foreach ( FileTypes::extensions( $type ) as $extension ) {
				$accept[ FileTypes::family( $type ) ][] = '.' . $extension;
			}
		}

		return array_map( static fn( array $extensions ): string => implode( ',', $extensions ), $accept );
	}
}
