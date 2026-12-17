<?php
/**
 * Plugin Name:       Nakory Media Replacement
 * Description:       Replaces a file of the media library with a new one: every link keeps working, the new file is checked before it is accepted, and any replacement can be rolled back.
 * Version:           1.0.2
 * Requires at least: 7.0
 * Requires PHP:      8.3
 * Author:            Nakory
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nakory-media-replacement
 * Domain Path:       /languages
 *
 * @package Nakory\MediaReplacement
 */

defined( 'ABSPATH' ) || exit;

define( 'NKMR_VERSION', '1.0.2' );
define( 'NKMR_FILE', __FILE__ );
define( 'NKMR_PATH', plugin_dir_path( __FILE__ ) );
define( 'NKMR_URL', plugin_dir_url( __FILE__ ) );

/*
 * This file must stay parseable by old PHP versions: the guard below shows a
 * friendly notice instead of a fatal error on PHP < 8.3.
 */
if ( PHP_VERSION_ID < 80300 ) {
	add_action(
		'admin_notices',
		static function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: current PHP version. */
						__( 'Nakory Media Replacement requires PHP 8.3 or newer. Your server runs PHP %s.', 'nakory-media-replacement' ),
						PHP_VERSION
					)
				)
			);
		}
	);
	return;
}

require_once NKMR_PATH . 'src/Autoloader.php';

\Nakory\MediaReplacement\Autoloader::register( 'Nakory\\MediaReplacement\\Vendor\\SvgSanitize\\', NKMR_PATH . 'lib/svg-sanitize/src/' );
\Nakory\MediaReplacement\Autoloader::register( 'Nakory\\MediaReplacement\\', NKMR_PATH . 'src/' );

register_activation_hook( __FILE__, array( \Nakory\MediaReplacement\Core\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Nakory\MediaReplacement\Core\Installer::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\Nakory\MediaReplacement\Plugin::instance()->boot();
	}
);
