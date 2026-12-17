<?php
/**
 * Company dashboard ("Nakory" menu): tells it what this plugin does and where its
 * settings are. The dashboard is not part of this plugin: other Nakory plugins bring it.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Admin;

use Nakory\MediaReplacement\Core\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Registration on the Nakory plugins dashboard.
 */
final class Hub implements Hookable {

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		// Not earlier than "init": the texts are translated.
		add_action( 'init', array( $this, 'register' ), 5 );
	}

	/**
	 * Describes the plugin for the dashboard.
	 */
	public function register(): void {
		if ( ! function_exists( 'nakory_hub_register_plugin' ) || ! is_admin() ) {
			return;
		}

		nakory_hub_register_plugin(
			NKMR_FILE,
			array(
				'description'  => __( 'Replaces a file of the media library with a new one: every link keeps working, and any replacement can be rolled back.', 'nakory-media-replacement' ),
				'features'     => array(
					__( 'The address of the file stays the same', 'nakory-media-replacement' ),
					__( 'Security check of the new file', 'nakory-media-replacement' ),
					__( 'Comparison and the list of places before the replacement', 'nakory-media-replacement' ),
					__( 'History of versions and rollback', 'nakory-media-replacement' ),
					__( 'Works with caching plugins and page builders', 'nakory-media-replacement' ),
				),
				'settings_url' => SettingsPage::url(),
				'icon'         => 'assets/img/icon.svg',
				'links'        => array(
					array(
						'label' => __( 'Replacement log', 'nakory-media-replacement' ),
						'url'   => LogPage::url(),
					),
				),
				'order'        => 5,
			)
		);
	}
}
