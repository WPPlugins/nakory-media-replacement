<?php
/**
 * Plugin settings.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Settings;

use Nakory\MediaReplacement\Security\FileTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and validates the settings (one option).
 */
final class Settings {

	public const OPTION = 'nkmr_settings';

	/**
	 * Values in effect, per request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $values = null;

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		return array(
			'types'                    => FileTypes::defaults(),
			'max_size'                 => 0,
			'block_active_content'     => true,
			'roles'                    => array( 'administrator' ),
			'versions_limit'           => 5,
			'versions_days'            => 90,
			'delete_data_on_uninstall' => false,
		);
	}

	/**
	 * All settings.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		if ( null === $this->values ) {
			$stored       = get_option( self::OPTION, array() );
			$this->values = array_merge( $this->defaults(), self::upgrade( is_array( $stored ) ? $stored : array() ) );
		}

		return $this->values;
	}

	/**
	 * Values saved by older versions in the current form. Up to 1.0.2 SVG had its own
	 * switch ("svg_enabled") and was never in the list of types.
	 *
	 * @param array<string, mixed> $stored Saved values.
	 * @return array<string, mixed>
	 */
	private static function upgrade( array $stored ): array {
		if ( array_key_exists( 'svg_enabled', $stored ) ) {
			if ( ! empty( $stored['svg_enabled'] ) && is_array( $stored['types'] ?? null ) && ! in_array( 'svg', $stored['types'], true ) ) {
				$stored['types'][] = 'svg';
			}

			unset( $stored['svg_enabled'] );
		}

		return $stored;
	}

	/**
	 * Forgets the values read in this request.
	 */
	public function flush(): void {
		$this->values = null;
	}

	/**
	 * Types new files may have: the ones chosen in the settings; SVG only while the site
	 * itself allows SVG uploads.
	 *
	 * @return string[]
	 */
	public function types(): array {
		$types = array_values( array_intersect( FileTypes::keys(), array_map( 'strval', (array) $this->all()['types'] ) ) );

		if ( in_array( 'svg', $types, true ) && ! FileTypes::site_allows_svg() ) {
			$types = array_values( array_diff( $types, array( 'svg' ) ) );
		}

		return $types;
	}

	/**
	 * Largest file in bytes: the setting, never above the limit of the server.
	 */
	public function max_bytes(): int {
		$server = (int) wp_max_upload_size();
		$own    = (int) $this->all()['max_size'] * MB_IN_BYTES;

		return $own > 0 ? min( $own, $server ) : $server;
	}

	/**
	 * Whether documents with scripts or macros are refused.
	 */
	public function blocks_active_content(): bool {
		return (bool) $this->all()['block_active_content'];
	}

	/**
	 * Roles that may replace files.
	 *
	 * @return string[]
	 */
	public function roles(): array {
		return array_map( 'strval', (array) $this->all()['roles'] );
	}

	/**
	 * How many versions of a file are kept.
	 */
	public function versions_limit(): int {
		return max( 1, (int) $this->all()['versions_limit'] );
	}

	/**
	 * How many days a version is kept (0: no time limit).
	 */
	public function versions_days(): int {
		return max( 0, (int) $this->all()['versions_days'] );
	}

	/**
	 * Roles that can be chosen: the ones that may upload files.
	 *
	 * @return array<string, string> Role => name.
	 */
	public static function available_roles(): array {
		$roles = array();

		foreach ( wp_roles()->roles as $key => $role ) {
			if ( ! empty( $role['capabilities']['upload_files'] ) ) {
				$roles[ (string) $key ] = translate_user_role( $role['name'] );
			}
		}

		return $roles;
	}

	/**
	 * Validates the submitted form.
	 *
	 * @param mixed $input Submitted values.
	 * @return array<string, mixed>
	 */
	public function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$list  = static fn( string $key ): array => array_map( 'strval', array_filter( (array) ( $input[ $key ] ?? array() ), 'is_scalar' ) );
		$int   = static fn( string $key, int $min, int $max ): int => max( $min, min( $max, is_scalar( $input[ $key ] ?? null ) ? (int) $input[ $key ] : $min ) );

		return array(
			'types'                    => array_values( array_intersect( FileTypes::keys(), $list( 'types' ) ) ),
			'max_size'                 => $int( 'max_size', 0, 10240 ),
			'block_active_content'     => ! empty( $input['block_active_content'] ),
			// Administrators always have access.
			'roles'                    => array_values( array_unique( array_merge( array( 'administrator' ), array_intersect( array_keys( self::available_roles() ), $list( 'roles' ) ) ) ) ),
			'versions_limit'           => $int( 'versions_limit', 1, 100 ),
			'versions_days'            => $int( 'versions_days', 0, 3650 ),
			'delete_data_on_uninstall' => ! empty( $input['delete_data_on_uninstall'] ),
		);
	}
}
