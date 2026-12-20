<?php
/**
 * Clean-up when the plugin is deleted (not when it is only deactivated).
 *
 * Removes the plugin's own options. Orders are left exactly as they are: they are the
 * store's records.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uninstall.
 */
final class Tadrik_Safe_Updates_Uninstall {

	/**
	 * Options this plugin owns. PRODUCT-SPECIFIC: list every option the product saves.
	 */
	const OPTIONS = array(
		'tadrik_safe_updates_settings',
		'tadrik_safe_updates_state',
		'tadrik_safe_updates_log',
		'tadrik_safe_updates_blocked',
		'tadrik_safe_updates_product_id',
		'tadrik_safe_updates_review_ask',
		'tadrik_safe_updates_modules',
	);

	/**
	 * Options of the Payment Recovery module (the former separate plugin).
	 */
	const RECOVERY_OPTIONS = array(
		'tadrik_payment_recovery_settings',
		'tadrik_payment_recovery_stats',
		'tadrik_payment_recovery_activated',
		'tadrik_payment_recovery_secret',
		'tadrik_payment_recovery_lock',
		'tadrik_payment_recovery_weekly_sent',
	);

	/**
	 * Delete the plugin's options on this site, or on every site of a network.
	 */
	public static function run() {
		if ( is_multisite() ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
				switch_to_blog( $site_id );
				self::run_site();
				restore_current_blog();
			}
		} else {
			self::run_site();
		}
	}

	/**
	 * Delete the options on the current site.
	 */
	private static function run_site() {
		require_once __DIR__ . '/class-tadrik-safe-updates-value.php';
		Tadrik_Safe_Updates_Value::uninstall();

		// The hidden test item is the plugin's own, not the store's.
		$product_id = (int) get_option( 'tadrik_safe_updates_product_id', 0 );
		if ( $product_id > 0 && 'product' === get_post_type( $product_id ) ) {
			wp_delete_post( $product_id, true );
		}
		wp_clear_scheduled_hook( 'tadrik_safe_updates_daily' );
		wp_clear_scheduled_hook( 'tadrik_safe_updates_baseline' );
		wp_clear_scheduled_hook( 'tadrik_safe_updates_quiet' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test-run token options by prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'tadrik_safe_updates_probe_' ) . '%' ) );
		if ( ! class_exists( 'Tadrik_Safe_Updates_Backup' ) ) {
			require_once TADRIK_SAFE_UPDATES_DIR . 'includes/class-tadrik-safe-updates-backup.php';
		}
		Tadrik_Safe_Updates_Backup::remove_all();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}

		// The Payment Recovery module's data. A separate Payment Recovery plugin that is still installed keeps its own.
		if ( ! defined( 'TADRIK_PAYMENT_RECOVERY_VERSION' ) ) {
			foreach ( self::RECOVERY_OPTIONS as $option ) {
				delete_option( $option );
			}
			wp_clear_scheduled_hook( 'tadrik_payment_recovery_scan' );
			wp_clear_scheduled_hook( 'tadrik_payment_recovery_weekly' );
		}
	}
}
