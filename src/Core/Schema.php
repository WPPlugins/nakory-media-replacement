<?php
/**
 * Custom database tables: operations (the log), versions (backups) and files
 * (names the plugin looks after: current files, their aliases and old addresses).
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Table names and schema installation.
 */
final class Schema {

	public const VERSION = '1';

	public const VERSION_OPTION = 'nkmr_db_version';

	/**
	 * Replacements and rollbacks, one row each.
	 */
	public static function operations(): string {
		global $wpdb;

		return $wpdb->prefix . 'nkmr_operations';
	}

	/**
	 * Saved versions of files.
	 */
	public static function versions(): string {
		global $wpdb;

		return $wpdb->prefix . 'nkmr_versions';
	}

	/**
	 * File names of replaced attachments.
	 */
	public static function files(): string {
		global $wpdb;

		return $wpdb->prefix . 'nkmr_files';
	}

	/**
	 * All tables of the current site.
	 *
	 * @return string[]
	 */
	public static function tables(): array {
		return array( self::operations(), self::versions(), self::files() );
	}

	/**
	 * Whether the tables of the current site are up to date.
	 */
	public static function is_current(): bool {
		return self::VERSION === (string) get_option( self::VERSION_OPTION, '' );
	}

	/**
	 * Whether the tables really exist (dbDelta fails silently, e.g. without the
	 * CREATE privilege).
	 */
	public static function exists(): bool {
		global $wpdb;

		foreach ( self::tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check.
			$found = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

			// With lower_case_table_names MySQL gives the name in lower case.
			if ( 0 !== strcasecmp( $found, $table ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Creates or updates the tables of the current site.
	 *
	 * @return bool False when the tables could not be created.
	 */
	public static function install(): bool {
		global $wpdb;

		// dbDelta() lives in an admin file that is not loaded on activation via WP-CLI or REST.
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$charset    = $wpdb->get_charset_collate();
		$operations = self::operations();
		$versions   = self::versions();
		$files      = self::files();

		dbDelta(
			"CREATE TABLE {$operations} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  attachment_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  type varchar(10) NOT NULL DEFAULT 'replace',
  status varchar(12) NOT NULL DEFAULT 'staged',
  stage varchar(20) NOT NULL DEFAULT '',
  mode varchar(10) NOT NULL DEFAULT 'overwrite',
  version_id bigint(20) unsigned NOT NULL DEFAULT 0,
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  old_name varchar(255) NOT NULL DEFAULT '',
  new_name varchar(255) NOT NULL DEFAULT '',
  old_mime varchar(100) NOT NULL DEFAULT '',
  new_mime varchar(100) NOT NULL DEFAULT '',
  old_size bigint(20) unsigned NOT NULL DEFAULT 0,
  new_size bigint(20) unsigned NOT NULL DEFAULT 0,
  links int(10) unsigned NOT NULL DEFAULT 0,
  state longtext NOT NULL,
  error text NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY attachment_id (attachment_id),
  KEY status_updated (status,updated_at),
  KEY user_id (user_id)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$versions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  attachment_id bigint(20) unsigned NOT NULL,
  folder varchar(64) NOT NULL DEFAULT '',
  file_name varchar(255) NOT NULL DEFAULT '',
  mime varchar(100) NOT NULL DEFAULT '',
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  width int(10) unsigned NOT NULL DEFAULT 0,
  height int(10) unsigned NOT NULL DEFAULT 0,
  manifest longtext NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY attachment_id (attachment_id),
  KEY created_at (created_at)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$files} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  path_hash char(32) NOT NULL DEFAULT '',
  path text NOT NULL,
  attachment_id bigint(20) unsigned NOT NULL,
  size_key varchar(100) NOT NULL DEFAULT '',
  kind varchar(10) NOT NULL DEFAULT 'live',
  target text NOT NULL,
  stamp int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY path_hash (path_hash),
  KEY attachment_id (attachment_id)
) {$charset};"
		);

		// The version is stored only when the tables are really there: otherwise the
		// installation is retried.
		if ( ! self::exists() ) {
			return false;
		}

		update_option( self::VERSION_OPTION, self::VERSION, true );

		return true;
	}

	/**
	 * Tables to drop when a site of a network is deleted.
	 *
	 * @param string[] $tables Tables of the site.
	 * @return string[]
	 */
	public static function site_tables( $tables ): array {
		return array_merge( (array) $tables, self::tables() );
	}
}
