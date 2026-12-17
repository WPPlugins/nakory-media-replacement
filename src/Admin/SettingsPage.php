<?php
/**
 * Settings screen.
 *
 * @package Nakory\MediaReplacement
 */

declare( strict_types=1 );

namespace Nakory\MediaReplacement\Admin;

use Nakory\MediaReplacement\Core\Access;
use Nakory\MediaReplacement\Core\Assets;
use Nakory\MediaReplacement\Core\Hookable;
use Nakory\MediaReplacement\Plugin;
use Nakory\MediaReplacement\Security\FileTypes;
use Nakory\MediaReplacement\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Settings page, under "Settings" or, when another plugin brings it, the Nakory menu.
 */
final class SettingsPage implements Hookable {

	public const SLUG = 'nkmr-settings';

	private const GROUP = 'nkmr_settings_group';

	/**
	 * Hook suffix of the screen.
	 *
	 * @var string
	 */
	private string $hook = '';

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
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( NKMR_FILE ), array( $this, 'action_links' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
	}

	/**
	 * Address of the screen.
	 */
	public static function url(): string {
		return admin_url( ( class_exists( '\Nakory_Hub' ) ? 'admin.php' : 'options-general.php' ) . '?page=' . self::SLUG );
	}

	/**
	 * Adds the screen.
	 */
	public function menu(): void {
		$this->hook = (string) add_submenu_page(
			class_exists( '\Nakory_Hub' ) ? \Nakory_Hub::SLUG : 'options-general.php',
			__( 'Media replacement settings', 'nakory-media-replacement' ),
			__( 'Media Replacement', 'nakory-media-replacement' ),
			Access::SETTINGS,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Registers the option.
	 */
	public function register_setting(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->settings, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public function action_links( $links ): array {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'nakory-media-replacement' ) ) );

		return $links;
	}

	/**
	 * Loads styles and the script on this screen only.
	 *
	 * @param string $hook Screen.
	 */
	public function enqueue( $hook ): void {
		if ( '' !== $this->hook && $this->hook === $hook ) {
			Plugin::instance()->get( Assets::class )->enqueue_admin();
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
		if ( ! current_user_can( Access::SETTINGS ) ) {
			return;
		}

		$sections = array(
			'types'    => array( __( 'File types', 'nakory-media-replacement' ), __( 'Which files may be uploaded as a replacement. A file is replaced only by a file of the same kind.', 'nakory-media-replacement' ), $this->types( ... ) ),
			'security' => array( __( 'Security', 'nakory-media-replacement' ), __( 'Every file is checked by its name and its content. Files with program code are always refused.', 'nakory-media-replacement' ), $this->security( ... ) ),
			'access'   => array( __( 'Access', 'nakory-media-replacement' ), __( 'Users also need the right to edit the file itself: authors can only replace their own files.', 'nakory-media-replacement' ), $this->access( ... ) ),
			'history'  => array( __( 'History', 'nakory-media-replacement' ), __( 'Old versions are kept in a protected folder and take up disk space.', 'nakory-media-replacement' ), $this->history( ... ) ),
			'data'     => array( __( 'Data', 'nakory-media-replacement' ), '', $this->data( ... ) ),
		);
		?>
		<div class="wrap nkmr-screen">
			<?php
			ScreenHead::render( __( 'Media replacement settings', 'nakory-media-replacement' ), 'settings' );
			settings_errors();
			?>

			<div class="nkmr-screen__layout">
				<form method="post" action="options.php" class="nkmr-screen__form" id="nkmr-settings-form" data-nkmr-form>
					<?php settings_fields( self::GROUP ); ?>

					<?php foreach ( $sections as $id => list( $title, $lead, $render ) ) : ?>
						<section class="nkmr-section" id="nkmr-section-<?php echo esc_attr( $id ); ?>" aria-labelledby="nkmr-title-<?php echo esc_attr( $id ); ?>">
							<header class="nkmr-section__head">
								<h2 class="nkmr-section__title" id="nkmr-title-<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $title ); ?></h2>
								<?php if ( '' !== $lead ) : ?>
									<p class="nkmr-section__lead"><?php echo esc_html( $lead ); ?></p>
								<?php endif; ?>
							</header>
							<div class="nkmr-section__body"><?php $render(); ?></div>
						</section>
					<?php endforeach; ?>
				</form>

				<aside class="nkmr-screen__rail">
					<ul class="nkmr-index" data-nkmr-index>
						<?php foreach ( $sections as $id => list( $title ) ) : ?>
							<li><a href="#nkmr-section-<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $title ); ?></a></li>
						<?php endforeach; ?>
					</ul>
					<div class="nkmr-save">
						<button type="submit" form="nkmr-settings-form" class="nkmr-save__button"><?php esc_html_e( 'Save changes', 'nakory-media-replacement' ); ?></button>
						<p class="nkmr-save__state" data-nkmr-save-state role="status"></p>
					</div>
				</aside>
			</div>
		</div>
		<?php
	}

	/**
	 * Section: file types.
	 */
	private function types(): void {
		$names    = array(
			'image'    => __( 'Images', 'nakory-media-replacement' ),
			'document' => __( 'Documents', 'nakory-media-replacement' ),
			'audio'    => __( 'Audio', 'nakory-media-replacement' ),
			'video'    => __( 'Video', 'nakory-media-replacement' ),
			'archive'  => __( 'Archives', 'nakory-media-replacement' ),
		);
		$help     = array(
			'image'   => __( 'SVG works only where the site already allows uploading SVG files, for example with an SVG plugin. Every SVG is cleaned: scripts, event handlers and links to other sites are removed.', 'nakory-media-replacement' )
				. ( FileTypes::site_allows_svg() ? '' : ' ' . __( 'This site does not allow SVG now.', 'nakory-media-replacement' ) ),
			'archive' => __( 'The files inside an archive are not checked.', 'nakory-media-replacement' ),
		);
		$selected = (array) $this->settings->all()['types'];

		foreach ( FileTypes::by_family() as $family => $types ) {
			$this->row( $names[ $family ], fn() => $this->chips( 'types', $names[ $family ], array_combine( $types, array_map( 'strtoupper', $types ) ), $selected ), $help[ $family ] ?? '' );
		}
	}

	/**
	 * Section: security.
	 */
	private function security(): void {
		$this->toggle( 'block_active_content', __( 'Refuse documents with scripts and macros', 'nakory-media-replacement' ), __( 'PDF files with JavaScript and office documents with macros. Switch it off only if you replace interactive PDF forms.', 'nakory-media-replacement' ) );
		$this->number(
			'max_size',
			__( 'Largest file, MB', 'nakory-media-replacement' ),
			0,
			10240,
			/* translators: %s: size, e.g. "64 MB". */
			sprintf( __( '0 means the limit of the server: %s.', 'nakory-media-replacement' ), (string) size_format( wp_max_upload_size() ) )
		);
	}

	/**
	 * Section: access.
	 */
	private function access(): void {
		$roles = Settings::available_roles();
		$label = __( 'Who may replace files and roll back', 'nakory-media-replacement' );

		$this->row( $label, fn() => $this->chips( 'roles', $label, $roles, array_merge( array( 'administrator' ), $this->settings->roles() ), array( 'administrator' ) ), __( 'Administrators always have access.', 'nakory-media-replacement' ) );
	}

	/**
	 * Section: history.
	 */
	private function history(): void {
		$this->number( 'versions_limit', __( 'Versions of one file', 'nakory-media-replacement' ), 1, 100, __( 'When there are more, the oldest one is deleted.', 'nakory-media-replacement' ) );
		$this->number( 'versions_days', __( 'Keep versions, days', 'nakory-media-replacement' ), 0, 3650, __( '0 means without a time limit.', 'nakory-media-replacement' ) );
	}

	/**
	 * Section: data.
	 */
	private function data(): void {
		$this->toggle( 'delete_data_on_uninstall', __( 'Delete all data together with the plugin', 'nakory-media-replacement' ), __( 'Old versions, the log, redirects of old addresses and these settings. The current files stay.', 'nakory-media-replacement' ) );
	}

	/**
	 * A row: what the option is on the left, its control on the right.
	 *
	 * @param string   $label   Label.
	 * @param callable $control Prints the control.
	 * @param string   $help    Explanation.
	 * @param string   $target  ID of the control ('' for a group).
	 */
	private function row( string $label, callable $control, string $help = '', string $target = '' ): void {
		echo '<div class="nkmr-row"><div class="nkmr-row__label">';

		if ( '' !== $target ) {
			printf( '<label class="nkmr-row__title" for="%s">%s</label>', esc_attr( $target ), esc_html( $label ) );
		} else {
			printf( '<span class="nkmr-row__title">%s</span>', esc_html( $label ) );
		}

		if ( '' !== $help ) {
			printf( '<p class="nkmr-row__help" id="%s">%s</p>', esc_attr( '' !== $target ? $target . '-help' : wp_unique_id( 'nkmr-help-' ) ), esc_html( $help ) );
		}

		echo '</div><div class="nkmr-row__control">';
		$control();
		echo '</div></div>';
	}

	/**
	 * A row with a switch.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param string $help  Explanation.
	 */
	private function toggle( string $key, string $label, string $help ): void {
		$id = 'nkmr-' . str_replace( '_', '-', $key );

		$this->row(
			$label,
			fn() => printf(
				'<span class="nkmr-switch"><input type="checkbox" role="switch" id="%1$s" name="%2$s[%3$s]" value="1" aria-describedby="%1$s-help" %4$s><span class="nkmr-switch__track" aria-hidden="true"></span></span>',
				esc_attr( $id ),
				esc_attr( Settings::OPTION ),
				esc_attr( $key ),
				checked( ! empty( $this->settings->all()[ $key ] ), true, false )
			),
			$help,
			$id
		);
	}

	/**
	 * A row with a number.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param int    $min   Smallest value.
	 * @param int    $max   Largest value.
	 * @param string $help  Explanation.
	 */
	private function number( string $key, string $label, int $min, int $max, string $help ): void {
		$id = 'nkmr-' . str_replace( '_', '-', $key );

		$this->row(
			$label,
			fn() => printf(
				'<input type="number" class="small-text" id="%1$s" name="%2$s[%3$s]" value="%4$d" min="%5$d" max="%6$d" aria-describedby="%1$s-help">',
				esc_attr( $id ),
				esc_attr( Settings::OPTION ),
				esc_attr( $key ),
				(int) $this->settings->all()[ $key ],
				(int) $min,
				(int) $max
			),
			$help,
			$id
		);
	}

	/**
	 * A few choices in one line.
	 *
	 * @param string                $key      Setting.
	 * @param string                $legend   Name of the group.
	 * @param array<string, string> $options  Value => text.
	 * @param string[]              $selected Chosen values.
	 * @param string[]              $locked   Values that cannot be changed.
	 */
	private function chips( string $key, string $legend, array $options, array $selected, array $locked = array() ): void {
		printf( '<fieldset class="nkmr-chips"><legend class="screen-reader-text">%s</legend>', esc_html( $legend ) );

		foreach ( $options as $value => $text ) {
			printf(
				'<label class="nkmr-chip"><input type="checkbox" name="%1$s[%2$s][]" value="%3$s" %4$s %5$s><span>%6$s</span></label>',
				esc_attr( Settings::OPTION ),
				esc_attr( $key ),
				esc_attr( (string) $value ),
				checked( in_array( (string) $value, $selected, true ), true, false ),
				disabled( in_array( (string) $value, $locked, true ), true, false ),
				esc_html( $text )
			);
		}

		echo '</fieldset>';
	}
}
