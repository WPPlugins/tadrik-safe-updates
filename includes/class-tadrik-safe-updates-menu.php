<?php
/**
 * The WooCommerce submenu page and its tabs.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Submenu and tab router.
 */
final class Tadrik_Safe_Updates_Menu {

	const SLUG       = 'tadrik-safe-updates';
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 60 );
	}

	/**
	 * Add the page under WooCommerce.
	 */
	public function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Safe Updates', 'tadrik-safe-updates' ),
			__( 'Safe Updates', 'tadrik-safe-updates' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Address of one tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	public static function url( $tab = 'main' ) {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'tab'  => sanitize_key( $tab ),
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Tabs as slug => label. The filter can add tabs (print them on the
	 * tadrik_safe_updates_render_tab_{slug} action); "More Tadrik tools" is always last.
	 *
	 * PRODUCT-SPECIFIC: the default tabs before "tools".
	 *
	 * @return array
	 */
	private function tabs() {
		$tabs = array(
			'main'     => __( 'Status', 'tadrik-safe-updates' ),
			'settings' => __( 'Settings', 'tadrik-safe-updates' ),
		);

		$filtered = apply_filters( 'tadrik_safe_updates_tabs', $tabs );
		$tabs     = array();
		if ( is_array( $filtered ) ) {
			foreach ( $filtered as $slug => $label ) {
				$slug = sanitize_key( $slug );
				if ( '' !== $slug && 'tools' !== $slug && is_string( $label ) ) {
					$tabs[ $slug ] = $label;
				}
			}
		}

		$tabs['tools'] = __( 'More Tadrik tools', 'tadrik-safe-updates' );
		return $tabs;
	}

	/**
	 * Print the page.
	 */
	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'tadrik-safe-updates' ), '', array( 'response' => 403 ) );
		}

		$tabs = $this->tabs();
		// A tab name only picks which of our own tabs to show; nothing is saved here.
		$current = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $tabs[ $current ] ) ) {
			reset( $tabs );
			$current = (string) key( $tabs );
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Safe Updates', 'tadrik-safe-updates' ) . '</h1>';
		echo '<p>' . esc_html__( 'Tests your checkout after every plugin and theme update and rolls the update back if checkout breaks.', 'tadrik-safe-updates' ) . '</p>';

		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Safe Updates', 'tadrik-safe-updates' ) . '">';
		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( self::url( $slug ) ),
				$slug === $current ? ' nav-tab-active' : '',
				$slug === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		echo '<div class="tadrik-tab tadrik-tab-' . esc_attr( $current ) . '">';
		$this->render_tab( $current );
		echo '</div>';

		// The "More Tadrik tools" box: under the first tab of this plugin's own page, nowhere else.
		$tab_slugs = array_keys( $tabs );
		if ( Tadrik_Safe_Updates_More_Tools::box_on_tab( $current, (string) $tab_slugs[0] ) ) {
			Tadrik_Safe_Updates_More_Tools::render_box();
		}
		echo '</div>';
	}

	/**
	 * Print one tab. PRODUCT-SPECIFIC: map the product's tabs to its screens.
	 *
	 * @param string $tab Tab slug.
	 */
	private function render_tab( $tab ) {
		if ( 'tools' === $tab ) {
			Tadrik_Safe_Updates_More_Tools::render();
			return;
		}
		if ( 'main' === $tab ) {
			$this->render_part( 'admin', 'render_status' );
			Tadrik_Safe_Updates_More_Tools::render_care_line();
			return;
		}
		if ( 'settings' === $tab ) {
			$this->render_part( 'admin', 'render_settings' );
			return;
		}
		do_action( 'tadrik_safe_updates_render_tab_' . $tab );
	}

	/**
	 * Call a part's screen, or say it isn't there yet.
	 *
	 * @param string $part   Part name in the main class, for example 'admin-page'.
	 * @param string $method Method to call.
	 */
	private function render_part( $part, $method ) {
		$object = Tadrik_Safe_Updates::instance()->part( $part );
		if ( is_object( $object ) && method_exists( $object, $method ) ) {
			$object->$method();
			return;
		}
		echo '<p>' . esc_html__( 'This screen is not available in this build.', 'tadrik-safe-updates' ) . '</p>';
	}
}
