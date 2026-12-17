<?php
/**
 * Contract for services that attach WordPress hooks.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Core;

defined( 'ABSPATH' ) || exit;

interface Hookable {

	/**
	 * Registers actions and filters.
	 */
	public function register_hooks(): void;
}
