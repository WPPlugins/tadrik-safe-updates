<?php
/**
 * Address book for the Payment Recovery module's screens inside the Monitor page.
 *
 * The module has no menu of its own: its screens are tabs of the Monitor page.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Where the module's tabs live.
 */
final class Tadrik_Payment_Recovery_Menu {

	const CAPABILITY = 'manage_woocommerce';
	const SLUG       = 'tadrik-safe-updates';

	const TAB_OVERVIEW  = 'recovery';
	const TAB_SETTINGS  = 'recovery-settings';
	const TAB_BREAKDOWN = 'recovery-breakdown';

	/**
	 * Tab slug of a screen name used inside the module: 'main', 'settings' or 'breakdown'.
	 *
	 * @param string $screen Screen name.
	 * @return string
	 */
	public static function tab_for( $screen ) {
		if ( 'settings' === $screen ) {
			return self::TAB_SETTINGS;
		}
		if ( 'breakdown' === $screen ) {
			return self::TAB_BREAKDOWN;
		}
		return self::TAB_OVERVIEW;
	}

	/**
	 * Address of one screen.
	 *
	 * @param string $tab Screen name.
	 * @return string
	 */
	public static function url( $tab = 'main' ) {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'tab'  => self::tab_for( $tab ),
			),
			admin_url( 'admin.php' )
		);
	}
}
