<?php
/**
 * Plugin composition root.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement;

use Nakory\MediaReplacement\Admin\Hub;
use Nakory\MediaReplacement\Admin\ImageMarks;
use Nakory\MediaReplacement\Admin\LogPage;
use Nakory\MediaReplacement\Admin\MediaScreens;
use Nakory\MediaReplacement\Admin\SettingsPage;
use Nakory\MediaReplacement\Cache\Purger;
use Nakory\MediaReplacement\Cli\Command;
use Nakory\MediaReplacement\Core\Access;
use Nakory\MediaReplacement\Core\Assets;
use Nakory\MediaReplacement\Core\Hookable;
use Nakory\MediaReplacement\Core\Installer;
use Nakory\MediaReplacement\Frontend\Redirects;
use Nakory\MediaReplacement\Frontend\Stamps;
use Nakory\MediaReplacement\Links\LinkUpdater;
use Nakory\MediaReplacement\Links\Tables;
use Nakory\MediaReplacement\Links\Usage;
use Nakory\MediaReplacement\Media\FileIndex;
use Nakory\MediaReplacement\Media\Library;
use Nakory\MediaReplacement\Media\Lifecycle;
use Nakory\MediaReplacement\Replace\Names;
use Nakory\MediaReplacement\Replace\OperationRepository;
use Nakory\MediaReplacement\Replace\Runner;
use Nakory\MediaReplacement\Replace\Service;
use Nakory\MediaReplacement\Rest\Controller;
use Nakory\MediaReplacement\Security\FileValidator;
use Nakory\MediaReplacement\Settings\Settings;
use Nakory\MediaReplacement\Storage\Vault;
use Nakory\MediaReplacement\Storage\VersionRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class (singleton composition root).
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Registered services, keyed by class name.
	 *
	 * @var array<class-string, object>
	 */
	private array $services = array();

	/**
	 * Returns the singleton.
	 */
	public static function instance(): Plugin {
		self::$instance ??= new self();

		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {}

	/**
	 * Wires all services and registers their hooks.
	 */
	public function boot(): void {
		if ( $this->services ) {
			return;
		}

		$settings   = new Settings();
		$index      = new FileIndex();
		$library    = new Library( $index );
		$vault      = new Vault();
		$versions   = new VersionRepository( $vault, $library, $settings );
		$operations = new OperationRepository();
		$tables     = new Tables();
		$validator  = new FileValidator( $settings );
		$runner     = new Runner( $operations, $versions, $vault, $library, $index, new Names( $index ), new LinkUpdater( $tables ), new Purger() );
		$service    = new Service( $operations, $versions, $vault, $library, $validator, $runner );
		$assets     = new Assets( $settings );
		$stamps     = new Stamps( $index );

		$this->services = array(
			Settings::class            => $settings,
			FileIndex::class           => $index,
			Library::class             => $library,
			Vault::class               => $vault,
			VersionRepository::class   => $versions,
			OperationRepository::class => $operations,
			FileValidator::class       => $validator,
			Service::class             => $service,
			Installer::class           => new Installer(),
			Access::class              => new Access( $settings ),
			Assets::class              => $assets,
			Lifecycle::class           => new Lifecycle( $library, $index, $versions, $operations ),
			Stamps::class              => $stamps,
			Redirects::class           => new Redirects( $index ),
			Usage::class               => new Usage( $tables, $library ),
			Hub::class                 => new Hub(),
			SettingsPage::class        => new SettingsPage( $settings ),
			LogPage::class             => new LogPage( $operations, $versions ),
			MediaScreens::class        => new MediaScreens(),
			ImageMarks::class          => new ImageMarks( $index, $stamps ),
		);

		$this->services[ Controller::class ] = new Controller( $service, $operations, $versions, $library, $this->services[ Usage::class ] );

		// Per-request values follow the option and the current site of a network.
		foreach ( array( 'update_option_', 'add_option_', 'delete_option_' ) as $hook ) {
			add_action( $hook . Settings::OPTION, array( $settings, 'flush' ), 10, 0 );
		}

		add_action( 'switch_blog', array( $settings, 'flush' ), 10, 0 );

		foreach ( $this->services as $instance ) {
			if ( $instance instanceof Hookable ) {
				$instance->register_hooks();
			}
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'nakory-media', new Command( $service, $versions, $library ) );
		}
	}

	/**
	 * Returns a service by class name.
	 *
	 * @template T of object
	 * @param class-string<T> $class_name Service class name.
	 * @return T
	 */
	public function get( string $class_name ): object {
		return $this->services[ $class_name ];
	}
}
