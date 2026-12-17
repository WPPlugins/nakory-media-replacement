<?php
/**
 * Log of replacements, under the Media menu.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Admin;

use Nakory\MediaReplacement\Core\Access;
use Nakory\MediaReplacement\Core\Assets;
use Nakory\MediaReplacement\Core\Hookable;
use Nakory\MediaReplacement\Plugin;
use Nakory\MediaReplacement\Replace\OperationRepository;
use Nakory\MediaReplacement\Storage\VersionRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Log page.
 */
final class LogPage implements Hookable {

	public const SLUG = 'nkmr-log';

	/**
	 * Hook suffix of the screen.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Constructor.
	 *
	 * @param OperationRepository $operations Operations.
	 * @param VersionRepository   $versions   Old versions.
	 */
	public function __construct(
		private readonly OperationRepository $operations,
		private readonly VersionRepository $versions,
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
	}

	/**
	 * Address of the screen.
	 */
	public static function url(): string {
		return admin_url( 'upload.php?page=' . self::SLUG );
	}

	/**
	 * Adds the screen.
	 */
	public function menu(): void {
		$this->hook = (string) add_media_page(
			__( 'Replacement log', 'nakory-media-replacement' ),
			__( 'Replacement log', 'nakory-media-replacement' ),
			Access::REPLACE,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Loads styles and scripts on this screen only.
	 *
	 * @param string $hook Screen.
	 */
	public function enqueue( $hook ): void {
		if ( '' !== $this->hook && $this->hook === $hook ) {
			$assets = Plugin::instance()->get( Assets::class );
			$assets->enqueue_admin();
			$assets->enqueue_replace();
		}
	}

	/**
	 * Marks the screen, so its background can be styled.
	 *
	 * @param string $classes Classes.
	 * @return string
	 */
	public function body_class( $classes ) {
		$screen = get_current_screen();

		return $screen && '' !== $this->hook && $screen->id === $this->hook ? $classes . ' nkmr-admin-screen' : $classes;
	}

	/**
	 * Prints the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Access::REPLACE ) ) {
			return;
		}

		$table = new LogTable( $this->operations, $this->versions );
		$table->prepare_items();
		?>
		<div class="wrap nkmr-screen">
			<?php ScreenHead::render( __( 'Replacement log', 'nakory-media-replacement' ), 'log' ); ?>

			<form method="get" class="nkmr-log">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<?php
				$table->search_box( __( 'Search by file name', 'nakory-media-replacement' ), 'nkmr-log' );
				$table->display();
				?>
			</form>
		</div>
		<?php
	}
}
