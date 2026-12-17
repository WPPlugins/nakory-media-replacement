<?php
/**
 * Who may replace files.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Core;

use Nakory\MediaReplacement\Settings\Settings;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Grants the "nkmr_replace_media" capability to the roles chosen in the settings.
 * Nothing is written into the roles themselves, so nothing is left behind.
 */
final class Access implements Hookable {

	/** Replace files and roll back. */
	public const REPLACE = 'nkmr_replace_media';

	/** Change the settings of the plugin. */
	public const SETTINGS = 'manage_options';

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
		add_filter( 'user_has_cap', array( $this, 'grant' ), 10, 4 );
	}

	/**
	 * Adds the capability to users of the chosen roles. Administrators always have it.
	 *
	 * @param array<string, bool> $all  Capabilities of the user.
	 * @param string[]            $caps Required primitive capabilities.
	 * @param array<int, mixed>   $args Requested capability, user ID and so on.
	 * @param WP_User             $user User.
	 * @return array<string, bool>
	 */
	public function grant( $all, $caps, $args, $user ) {
		if ( ! in_array( self::REPLACE, (array) $caps, true ) ) {
			return $all;
		}

		$allowed = ! empty( $all[ self::SETTINGS ] ) || array_intersect( (array) $user->roles, $this->settings->roles() );

		if ( $allowed && ! empty( $all['upload_files'] ) ) {
			$all[ self::REPLACE ] = true;
		} else {
			unset( $all[ self::REPLACE ] );
		}

		return $all;
	}

	/**
	 * Whether the current user may replace the file of an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function can_replace( int $attachment_id ): bool {
		return 'attachment' === get_post_type( $attachment_id )
			&& current_user_can( self::REPLACE )
			&& current_user_can( 'upload_files' )
			&& current_user_can( 'edit_post', $attachment_id );
	}
}
