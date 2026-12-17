<?php
/**
 * Clears the caches that may still show the old file.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Cache;

use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public purge hooks of other plugins.

/**
 * Cache purger. The file may be shown on any page, so all cached pages go. A cache plugin
 * that fails must not stop the replacement: every call stands on its own.
 */
final class Purger {

	/**
	 * Clears everything.
	 *
	 * @param int[]    $ids  Attachment IDs.
	 * @param string[] $urls Addresses whose content changed.
	 */
	public function purge( array $ids, array $urls ): void {
		foreach ( array_merge( $this->builders(), $this->pages() ) as $call ) {
			try {
				$call();
			} catch ( Throwable $error ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'Nakory Media Replacement, cache: ' . $error->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug mode only.
				}
			}
		}

		/**
		 * Fires when caches must drop a replaced file: hook your own cache (Varnish,
		 * nginx, CDN) here.
		 *
		 * @param string[] $urls Addresses whose content changed.
		 * @param int[]    $ids  Attachment IDs.
		 */
		do_action( 'nkmr_purge_urls', $urls, $ids );
	}

	/**
	 * Styles and fragments page builders generate from the content.
	 *
	 * @return array<int, callable(): mixed>
	 */
	private function builders(): array {
		return array(
			static fn() => class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) && \Elementor\Plugin::$instance->files_manager->clear_cache(),
			static fn() => class_exists( '\ET_Core_PageResource' ) && \ET_Core_PageResource::remove_static_resources( 'all', 'all' ), // Divi.
			static fn() => class_exists( '\FLBuilderModel' ) && is_callable( array( '\FLBuilderModel', 'delete_asset_cache_for_all_posts' ) ) && \FLBuilderModel::delete_asset_cache_for_all_posts(), // Beaver Builder.
		);
	}

	/**
	 * Page caches and CDN plugins.
	 *
	 * @return array<int, callable(): mixed>
	 */
	private function pages(): array {
		$function = static fn( string $name, mixed ...$args ): callable => static fn() => function_exists( $name ) && $name( ...$args );
		$method   = static fn( string $class_name, string $name ): callable => static fn() => is_callable( array( $class_name, $name ) ) && call_user_func( array( $class_name, $name ) );

		return array(
			static fn() => do_action( 'cache_enabler_clear_site_cache' ), // Cache Enabler.
			static fn() => do_action( 'litespeed_purge_all' ), // LiteSpeed Cache.
			static fn() => do_action( 'breeze_clear_all_cache' ), // Breeze.
			static fn() => do_action( 'wphb_clear_page_cache' ), // Hummingbird.
			static fn() => do_action( 'rt_nginx_helper_purge_all' ), // Nginx Helper.
			$function( 'rocket_clean_domain' ), // WP Rocket: pages.
			$function( 'rocket_clean_minify' ), // WP Rocket: combined styles.
			$function( 'w3tc_flush_all' ), // W3 Total Cache.
			$function( 'wp_cache_clear_cache', get_current_blog_id() ), // WP Super Cache.
			$function( 'wpfc_clear_all_cache', true ), // WP Fastest Cache.
			$function( 'sg_cachepress_purge_cache' ), // SiteGround Optimizer.
			$function( 'wpo_cache_flush' ), // WP-Optimize.
			$method( '\autoptimizeCache', 'clearall' ), // Autoptimize.
			$method( '\comet_cache', 'clear' ), // Comet Cache.
			$method( '\WpeCommon', 'purge_varnish_cache' ), // WP Engine.
			static function () {
				// Cloudflare: the files themselves are cached there, under the same address.
				if ( class_exists( '\CF\WordPress\Hooks' ) ) {
					( new \CF\WordPress\Hooks() )->purgeCacheEverything();
				}
			},
		);
	}
}
