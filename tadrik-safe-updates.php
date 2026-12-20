<?php
/**
 * Plugin Name:          Tadrik Monitor
 * Description:          Keeps your checkout running: tests checkout after every plugin and theme update and rolls the update back if it breaks, and (optional) emails customers a link to finish a failed or unfinished payment.
 * Version:              1.2.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Tadrik
 * Author URI:           https://tadrik.com/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          tadrik-safe-updates
 * Domain Path:          /languages
 * WC requires at least: 8.6
 * WC tested up to:      11.2
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

// A second copy of this plugin (for example the free and the Pro folder both active) does nothing.
if ( defined( 'TADRIK_SAFE_UPDATES_VERSION' ) ) {
	return;
}

define( 'TADRIK_SAFE_UPDATES_VERSION', '1.2.0' );
define( 'TADRIK_SAFE_UPDATES_FILE', __FILE__ );
define( 'TADRIK_SAFE_UPDATES_DIR', plugin_dir_path( __FILE__ ) );
define( 'TADRIK_SAFE_UPDATES_URL', plugin_dir_url( __FILE__ ) );

// Freemius first, before anything else runs. Works with or without the freemius/ folder.
require_once TADRIK_SAFE_UPDATES_DIR . 'includes/freemius.php';
require_once TADRIK_SAFE_UPDATES_DIR . 'includes/class-tadrik-safe-updates-uninstall.php';

/*
 * Clean-up when the plugin is deleted. With Freemius active it runs on Freemius's own
 * "after_uninstall" event (Freemius needs that slot, so there is no uninstall.php).
 * Without it, WordPress's uninstall hook does the same.
 */
if ( function_exists( 'tadrik_safe_updates_fs' ) && tadrik_safe_updates_fs() ) {
	tadrik_safe_updates_fs()->add_action( 'after_uninstall', array( 'Tadrik_Safe_Updates_Uninstall', 'run' ) );
} else {
	register_uninstall_hook( __FILE__, array( 'Tadrik_Safe_Updates_Uninstall', 'run' ) );
}

register_activation_hook( __FILE__, 'tadrik_safe_updates_activate' );
register_deactivation_hook( __FILE__, 'tadrik_safe_updates_deactivate' );

/**
 * Schedule the daily test, and a first test in a few seconds (the "before" for the first update).
 */
function tadrik_safe_updates_activate() {
	if ( ! wp_next_scheduled( 'tadrik_safe_updates_daily' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'tadrik_safe_updates_daily' );
	}
	if ( ! wp_next_scheduled( 'tadrik_safe_updates_baseline' ) ) {
		wp_schedule_single_event( time() + 5, 'tadrik_safe_updates_baseline' );
	}
}

/**
 * Remove the scheduled tests.
 */
function tadrik_safe_updates_deactivate() {
	wp_clear_scheduled_hook( 'tadrik_safe_updates_daily' );
	wp_clear_scheduled_hook( 'tadrik_safe_updates_baseline' );
	wp_clear_scheduled_hook( 'tadrik_safe_updates_quiet' );
	// The Payment Recovery module's schedules, unless the separate Payment Recovery plugin is running and owns them.
	if ( ! defined( 'TADRIK_PAYMENT_RECOVERY_VERSION' ) ) {
		wp_clear_scheduled_hook( 'tadrik_payment_recovery_scan' );
		wp_clear_scheduled_hook( 'tadrik_payment_recovery_weekly' );
	}
}

add_action( 'before_woocommerce_init', 'tadrik_safe_updates_declare_compatibility' );

/**
 * Tell WooCommerce this plugin works with order storage in its own tables (HPOS)
 * and with the block cart and checkout.
 */
function tadrik_safe_updates_declare_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TADRIK_SAFE_UPDATES_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TADRIK_SAFE_UPDATES_FILE, true );
	}
}

add_action( 'plugins_loaded', 'tadrik_safe_updates_boot' );

/**
 * Load the plugin once WooCommerce is available.
 */
function tadrik_safe_updates_boot() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'tadrik_safe_updates_missing_woocommerce_notice' );
		return;
	}

	require_once TADRIK_SAFE_UPDATES_DIR . 'includes/class-tadrik-safe-updates.php';

	Tadrik_Safe_Updates::instance()->init();
}

/**
 * Shown when WooCommerce is missing, on the Plugins screen only (guideline 11). The plugin then loads nothing else.
 */
function tadrik_safe_updates_missing_woocommerce_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'Tadrik Monitor needs WooCommerce. Install and activate WooCommerce to use it.', 'tadrik-safe-updates' );
	echo '</p></div>';
}
