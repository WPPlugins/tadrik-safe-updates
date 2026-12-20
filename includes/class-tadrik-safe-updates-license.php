<?php
/**
 * Licence state. The plugin only reads it; Pro code is not in the free build at all.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Licence helpers.
 */
final class Tadrik_Safe_Updates_License {

	/**
	 * The Freemius object, or false.
	 *
	 * @return object|false
	 */
	private static function fs() {
		return function_exists( 'tadrik_safe_updates_fs' ) ? tadrik_safe_updates_fs() : false;
	}

	/**
	 * True when this site may use Pro code.
	 *
	 * @return bool
	 */
	public static function is_pro() {
		try {
			$fs = self::fs();
			if ( $fs && method_exists( $fs, 'can_use_premium_code' ) ) {
				return (bool) $fs->can_use_premium_code();
			}
		} catch ( \Throwable $e ) {
			return false;
		}
		return false;
	}

	/**
	 * Where "See Pro" goes (checkout is Freemius; prices are shown excl. VAT where applicable).
	 *
	 * @return string
	 */
	public static function upgrade_url() {
		try {
			$fs = self::fs();
			if ( $fs && method_exists( $fs, 'get_upgrade_url' ) ) {
				return (string) $fs->get_upgrade_url( 'monthly' );
			}
		} catch ( \Throwable $e ) {
			return 'https://tadrik.com/safe-updates/';
		}
		return 'https://tadrik.com/safe-updates/';
	}

	/**
	 * True when Pro can be bought from here (Freemius is set up). Until then nothing about Pro is shown.
	 *
	 * @return bool
	 */
	public static function can_buy() {
		return (bool) self::fs();
	}
}
