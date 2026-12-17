<?php
/**
 * Activation, upgrades and the scheduled jobs.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Installer. Tables are created per site on the first request, so every site of a
 * network gets its own, however the plugin was activated.
 */
final class Installer implements Hookable {

	public const CLEANUP_HOOK = 'nkmr_cleanup';

	public const RESUME_HOOK = 'nkmr_resume';

	/**
	 * Activation hook.
	 */
	public static function activate(): void {
		Schema::install();
	}

	/**
	 * Deactivation hook.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		wp_unschedule_hook( self::RESUME_HOOK );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'maybe_upgrade' ), 1 );
		add_filter( 'wpmu_drop_tables', array( Schema::class, 'site_tables' ) );
	}

	/**
	 * Creates the tables when they are missing and keeps the clean-up scheduled.
	 */
	public function maybe_upgrade(): void {
		if ( ! Schema::is_current() && false === get_transient( 'nkmr_install_failed' ) && ! Schema::install() ) {
			// Not on every request when the database user may not create tables.
			set_transient( 'nkmr_install_failed', 1, 10 * MINUTE_IN_SECONDS );
		}

		if ( ( is_admin() || wp_doing_cron() ) && ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}
}
