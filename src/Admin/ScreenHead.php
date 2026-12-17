<?php
/**
 * Header shared by the screens of the plugin.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Admin;

use Nakory\MediaReplacement\Core\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Screen header: brand, link to the dashboard, tabs.
 */
final class ScreenHead {

	/**
	 * Prints the header.
	 *
	 * @param string $title   Title of the screen.
	 * @param string $current "settings" or "log".
	 */
	public static function render( string $title, string $current ): void {
		$hub  = class_exists( '\Nakory_Hub' ) && current_user_can( (string) apply_filters( 'nakory_hub_capability', 'activate_plugins' ) ) // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of the Nakory dashboard, which other Nakory plugins bring.
			? admin_url( 'admin.php?page=' . \Nakory_Hub::SLUG )
			: '';
		$tabs = array( 'log' => array( __( 'Replacement log', 'nakory-media-replacement' ), LogPage::url() ) );

		if ( current_user_can( Access::SETTINGS ) ) {
			$tabs['settings'] = array( __( 'Settings', 'nakory-media-replacement' ), SettingsPage::url() );
		}
		?>
		<header class="nkmr-screen__head">
			<div class="nkmr-screen__brand">
				<img class="nkmr-screen__mark" src="<?php echo esc_url( NKMR_URL . 'assets/img/mark.png' ); ?>" alt="" width="34" height="31">
				<div>
					<h1 class="nkmr-screen__title"><?php echo esc_html( $title ); ?></h1>
					<p class="nkmr-screen__version"><?php echo esc_html( 'Nakory Media Replacement ' . NKMR_VERSION ); ?></p>
				</div>
			</div>

			<?php if ( '' !== $hub ) : ?>
				<a class="nkmr-screen__hub" href="<?php echo esc_url( $hub ); ?>"><?php esc_html_e( 'All Nakory plugins', 'nakory-media-replacement' ); ?></a>
			<?php endif; ?>

			<nav class="nkmr-screen__tabs" aria-label="<?php esc_attr_e( 'Plugin screens', 'nakory-media-replacement' ); ?>">
				<?php foreach ( $tabs as $key => list( $label, $url ) ) : ?>
					<a href="<?php echo esc_url( $url ); ?>" class="nkmr-screen__tab<?php echo $key === $current ? ' is-current' : ''; ?>" <?php echo $key === $current ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
		</header>

		<?php // WordPress moves its notices right after this marker. ?>
		<hr class="wp-header-end">
		<?php
	}
}
