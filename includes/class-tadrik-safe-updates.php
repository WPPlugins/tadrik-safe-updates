<?php
/**
 * Wires the plugin's parts together.
 *
 * Every part is optional: a file that isn't there, or a class that doesn't exist, is skipped.
 * That is what lets the free build (no `pro__premium_only/` folder) and a build with only
 * some parts written both load without a fatal error.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
final class Tadrik_Safe_Updates {

	/**
	 * Files to load, relative to includes/, in this order. PRODUCT-SPECIFIC.
	 */
	const FILES = array(
		'class-tadrik-safe-updates-settings.php',
		'class-tadrik-safe-updates-probe-mode.php',
		'class-tadrik-safe-updates-runner.php',
		'class-tadrik-safe-updates-backup.php',
		'class-tadrik-safe-updates-notifier.php',
		'class-tadrik-safe-updates-guard.php',
		'class-tadrik-safe-updates-quiet.php',
		'class-tadrik-safe-updates-admin.php',
		'class-tadrik-safe-updates-review-ask.php',
		'class-tadrik-safe-updates-survey.php',
		'class-tadrik-safe-updates-modules.php',
	);

	/**
	 * Folders of plain PHP (no WordPress calls) to load, relative to includes/.
	 * Within each: interface-*.php, then class-*.php, then conditions/ and actions/.
	 * PRODUCT-SPECIFIC.
	 */
	const PURE_DIRS = array( 'engine' );

	/**
	 * Parts to start, by name: 'always' on every request, 'admin' only in wp-admin.
	 * The class is Tadrik_Safe_Updates_ plus the name in Title_Case ('admin-page' becomes Admin_Page).
	 * A part's init() registers its hooks. PRODUCT-SPECIFIC.
	 */
	const PARTS = array(
		'probe-mode' => 'always',
		'guard'      => 'always',
		'quiet'      => 'always',
		'admin'      => 'admin',
		'review-ask' => 'admin',
		'survey'     => 'admin',
	);

	/**
	 * The one instance.
	 *
	 * @var Tadrik_Safe_Updates|null
	 */
	private static $instance = null;

	/**
	 * Started parts, by name.
	 *
	 * @var array
	 */
	private $parts = array();

	/**
	 * Get the one instance.
	 *
	 * @return Tadrik_Safe_Updates
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * A started part, or null when it isn't there (yet).
	 *
	 * @param string $name Part name, for example 'admin-page'.
	 * @return object|null
	 */
	public function part( $name ) {
		return isset( $this->parts[ $name ] ) ? $this->parts[ $name ] : null;
	}

	/**
	 * Load the files and register the hooks.
	 */
	public function init() {
		$this->load_files();
		$this->boot_pro();
		$this->start_parts();

		// Modules (Payment Recovery) start after the Pro loader has registered itself.
		if ( class_exists( 'Tadrik_Safe_Updates_Modules' ) ) {
			add_action( 'plugins_loaded', array( 'Tadrik_Safe_Updates_Modules', 'boot' ), 20 );
		}

		require_once TADRIK_SAFE_UPDATES_DIR . 'includes/class-tadrik-safe-updates-value-config.php';
		Tadrik_Safe_Updates_Value_Config::init();

		if ( is_admin() ) {
			require_once TADRIK_SAFE_UPDATES_DIR . 'includes/tadrik/class-tadrik-safe-updates-more-tools.php';
			require_once TADRIK_SAFE_UPDATES_DIR . 'includes/class-tadrik-safe-updates-menu.php';

			( new Tadrik_Safe_Updates_Menu() )->init();

			add_filter( 'plugin_action_links_' . plugin_basename( TADRIK_SAFE_UPDATES_FILE ), array( $this, 'action_links' ) );
		}
	}

	/**
	 * Add a link to the plugin's page on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$link = '<a href="' . esc_url( Tadrik_Safe_Updates_Menu::url() ) . '">' . esc_html__( 'Monitor', 'tadrik-safe-updates' ) . '</a>';
		array_unshift( $links, $link );
		return $links;
	}

	/**
	 * Require the product's files, then the Pro loader if it's in this build.
	 */
	private function load_files() {
		// The licence class is needed on every request (Pro check), not only in wp-admin.
		require_once TADRIK_SAFE_UPDATES_DIR . 'includes/class-tadrik-safe-updates-license.php';

		$dir = TADRIK_SAFE_UPDATES_DIR . 'includes/';

		foreach ( self::PURE_DIRS as $pure ) {
			$this->require_pure_dir( $dir . trailingslashit( $pure ) );
		}
		foreach ( self::FILES as $file ) {
			if ( file_exists( $dir . $file ) ) {
				require_once $dir . $file;
			}
		}

		// Pro code exists only in the Pro build. Its pure PHP folder follows the free one.
		$pro_dir = $dir . 'pro__premium_only/';
		if ( is_dir( $pro_dir ) ) {
			$this->require_pure_dir( $pro_dir . 'engine/' );
			$pro_files = glob( $pro_dir . 'class-*.php' );
			if ( $pro_files ) {
				sort( $pro_files );
				foreach ( $pro_files as $file ) {
					require_once $file;
				}
			}
		}
	}

	/**
	 * Load a folder of plain PHP in dependency order.
	 *
	 * @param string $base Folder path with a trailing slash.
	 */
	private function require_pure_dir( $base ) {
		if ( ! is_dir( $base ) ) {
			return;
		}
		foreach ( array( 'interface-*.php', 'class-*.php', 'conditions/*.php', 'actions/*.php' ) as $pattern ) {
			$files = glob( $base . $pattern );
			if ( ! $files ) {
				continue;
			}
			sort( $files );
			foreach ( $files as $file ) {
				require_once $file;
			}
		}
	}

	/**
	 * Let the Pro loader register itself (Pro build only).
	 */
	private function boot_pro() {
		if ( class_exists( 'Tadrik_Safe_Updates_Pro' ) && method_exists( 'Tadrik_Safe_Updates_Pro', 'boot' ) ) {
			Tadrik_Safe_Updates_Pro::boot();
		}
	}

	/**
	 * Create each part and let it register its hooks.
	 */
	private function start_parts() {
		foreach ( self::PARTS as $name => $where ) {
			if ( 'admin' === $where && ! is_admin() ) {
				continue;
			}
			$class = 'Tadrik_Safe_Updates_' . str_replace( ' ', '_', ucwords( str_replace( '-', ' ', $name ) ) );
			if ( ! class_exists( $class ) ) {
				continue;
			}
			$part = new $class();
			if ( method_exists( $part, 'init' ) ) {
				$part->init();
			}
			$this->parts[ $name ] = $part;
		}
	}
}
