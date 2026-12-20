<?php
/**
 * What the value module (setup, dashboard summary) needs to know about this plugin.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tadrik-safe-updates-value.php';

/**
 * Value config.
 */
final class Tadrik_Safe_Updates_Value_Config {

	/**
	 * Start the value module.
	 */
	public static function init() {
		Tadrik_Safe_Updates_Value::init(
			array(
				'name'       => 'Tadrik Monitor',
				'file'       => TADRIK_SAFE_UPDATES_FILE,
				'screen'     => 'woocommerce_page_tadrik-safe-updates',
				'ask_rating' => false,
				'steps'      => array( __CLASS__, 'steps' ),
				'report'     => array( __CLASS__, 'report' ),
				'pro'        => array( __CLASS__, 'pro' ),
			)
		);
	}

	/**
	 * Whether Pro is active.
	 *
	 * @return bool
	 */
	public static function pro() {
		return class_exists( 'Tadrik_Safe_Updates_License' ) && Tadrik_Safe_Updates_License::is_pro();
	}

	/**
	 * Setup steps one and two. Step three is the same everywhere.
	 *
	 * @return array
	 */
	public static function steps() {
		return array(
			array(
				'title'  => __( 'Check the settings', 'tadrik-safe-updates' ),
				'text'   => __( 'Choose what is tested and where alerts go.', 'tadrik-safe-updates' ),
				'url'    => admin_url( 'admin.php?page=tadrik-safe-updates' ),
				'button' => __( 'Open Monitor', 'tadrik-safe-updates' ),
				'done'   => false !== get_option( 'tadrik_safe_updates_settings' ),
			),
			array(
				'title'  => __( 'Test your checkout', 'tadrik-safe-updates' ),
				'text'   => __( 'Run a first check, so you know your checkout works today.', 'tadrik-safe-updates' ),
				'url'    => admin_url( 'admin.php?page=tadrik-safe-updates' ),
				'button' => __( 'Open Monitor', 'tadrik-safe-updates' ),
				'done'   => (bool) Tadrik_Safe_Updates_Settings::log(),
			),
		);
	}

	/**
	 * Figures for a window.
	 *
	 * @param int $from Start time.
	 * @param int $to   End time.
	 * @return array
	 */
	public static function report( $from, $to ) {
		$tested = 0;
		$failed = 0;
		foreach ( Tadrik_Safe_Updates_Settings::log() as $entry ) {
			$status = isset( $entry['status'], $entry['time'] ) && $entry['time'] >= $from && $entry['time'] <= $to ? $entry['status'] : '';
			$tested += 'pass' === $status || 'fail' === $status ? 1 : 0;
			$failed += 'fail' === $status ? 1 : 0;
		}
		return array(
			'wins'   => $tested,
			'lines'  => array(
				/* translators: %s: number. */
				sprintf( __( 'Updates tested against your checkout: %s.', 'tadrik-safe-updates' ), number_format_i18n( $tested ) ),
				/* translators: %s: number. */
				sprintf( __( 'Updates that failed the test: %s.', 'tadrik-safe-updates' ), number_format_i18n( $failed ) ),
			),
			'method' => __( 'Counted from the update log, which keeps the latest 30 runs. No money figure is claimed.', 'tadrik-safe-updates' ),
		);
	}
}
