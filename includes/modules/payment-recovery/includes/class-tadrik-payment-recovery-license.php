<?php
/**
 * Licence state for the Payment Recovery module: the Monitor plugin's own licence (Freemius).
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Licence helpers, forwarded to the host.
 */
final class Tadrik_Payment_Recovery_License {

	/**
	 * True when this site may use Pro code.
	 *
	 * @return bool
	 */
	public static function is_pro() {
		return Tadrik_Safe_Updates_License::is_pro();
	}

	/**
	 * Where the Pro link goes.
	 *
	 * @return string
	 */
	public static function upgrade_url() {
		return Tadrik_Safe_Updates_License::upgrade_url();
	}

	/**
	 * True when Pro can be bought from here.
	 *
	 * @return bool
	 */
	public static function can_buy() {
		return Tadrik_Safe_Updates_License::can_buy();
	}
}
