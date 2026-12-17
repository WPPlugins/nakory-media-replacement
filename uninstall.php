<?php
/**
 * Uninstall routine. Scheduled jobs are always removed; old versions, the log, redirects
 * and settings only when this is switched on in the settings. Current files always stay.
 *
 * @package Nakory\MediaReplacement
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Cleans the current site.
 */
function nkmr_uninstall_site(): void {
	global $wpdb;

	wp_unschedule_hook( 'nkmr_cleanup' );
	wp_unschedule_hook( 'nkmr_resume' );
	delete_transient( 'nkmr_install_failed' );

	$settings = get_option( 'nkmr_settings', array() );

	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	$vault = (string) get_option( 'nkmr_vault', '' );

	// Only a folder with a name the plugin itself gives.
	if ( preg_match( '/^nkmr-[a-f0-9]{32}$/', $vault ) ) {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$path = apply_filters( 'nkmr_vault_dir', wp_get_upload_dir()['basedir'] . '/' . $vault );

		if ( is_string( $path ) && basename( $path ) === $vault && is_dir( $path ) && WP_Filesystem() ) {
			$GLOBALS['wp_filesystem']->delete( $path, true );
		}
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Own tables, names are built from the prefix.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}nkmr_operations" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}nkmr_versions" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}nkmr_files" );
	// phpcs:enable

	foreach ( array( 'nkmr_settings', 'nkmr_db_version', 'nkmr_vault', 'nkmr_has_files' ) as $nkmr_option ) {
		delete_option( $nkmr_option );
	}
}

if ( is_multisite() ) {
	$nkmr_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $nkmr_sites as $nkmr_site ) {
		switch_to_blog( (int) $nkmr_site );
		nkmr_uninstall_site();
		restore_current_blog();
	}
} else {
	nkmr_uninstall_site();
}
