<?php
/**
 * The plugin's saved settings and state: options, last test runs, update log, blocked versions.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings and stored state.
 */
final class Tadrik_Safe_Updates_Settings {

	const OPTION  = 'tadrik_safe_updates_settings';
	const STATE   = 'tadrik_safe_updates_state';
	const LOG     = 'tadrik_safe_updates_log';
	const BLOCKED = 'tadrik_safe_updates_blocked';

	/**
	 * Oldest stored test run that may serve as the "before" when a fresh one can't be made (seconds).
	 */
	const BASELINE_MAX_AGE = 7 * DAY_IN_SECONDS;

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'               => 1,
			'emails'                => '',
			'cancel_without_backup' => 1,
			// Off for a new install: the daily test email stays off until the checkout-guard service is live.
			// A store that already saved its settings keeps what it chose (array_merge in get()).
			'daily'                 => 0,
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Clean and save settings from a form.
	 *
	 * @param array $input Raw input.
	 * @return array Saved settings.
	 */
	public static function save( array $input ) {
		$emails = array();
		$raw    = isset( $input['emails'] ) ? (string) $input['emails'] : '';
		foreach ( preg_split( '/[\s,;]+/', $raw ) as $email ) {
			$email = sanitize_email( $email );
			if ( '' !== $email && is_email( $email ) ) {
				$emails[] = $email;
			}
		}
		$settings = array(
			'enabled'               => empty( $input['enabled'] ) ? 0 : 1,
			'emails'                => implode( ', ', array_unique( $emails ) ),
			'cancel_without_backup' => empty( $input['cancel_without_backup'] ) ? 0 : 1,
			'daily'                 => empty( $input['daily'] ) ? 0 : 1,
		);
		// More options add their own fields (for example Pro team alerts).
		$settings = apply_filters( 'tadrik_safe_updates_save_settings', $settings, $input );
		update_option( self::OPTION, $settings );
		return $settings;
	}

	/**
	 * Who gets the alerts: the saved addresses, else the site admin email.
	 *
	 * @return array
	 */
	public static function recipients() {
		$settings = self::get();
		$out      = array();
		foreach ( explode( ',', (string) $settings['emails'] ) as $email ) {
			$email = trim( $email );
			if ( '' !== $email && is_email( $email ) ) {
				$out[] = $email;
			}
		}
		if ( empty( $out ) ) {
			$out[] = (string) get_option( 'admin_email' );
		}
		return $out;
	}

	/**
	 * Stored state (baseline, last run, alert flags).
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Change one key of the stored state.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value; null removes the key.
	 */
	public static function set_state( $key, $value ) {
		$state = self::state();
		if ( null === $value ) {
			unset( $state[ $key ] );
		} else {
			$state[ $key ] = $value;
		}
		update_option( self::STATE, $state, false );
	}

	/**
	 * The stored "before" run, or null.
	 *
	 * @return array|null
	 */
	public static function baseline() {
		$state = self::state();
		return isset( $state['baseline'] ) && is_array( $state['baseline'] ) ? $state['baseline'] : null;
	}

	/**
	 * The stored "before" run when it is recent enough to compare against, else null.
	 *
	 * @return array|null
	 */
	public static function usable_baseline() {
		$baseline = self::baseline();
		return Tadrik_Safe_Updates_Verdict::usable_baseline( $baseline, time(), self::BASELINE_MAX_AGE ) ? $baseline : null;
	}

	/**
	 * Update log, newest first.
	 *
	 * @return array
	 */
	public static function log() {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Add an entry to the update log.
	 *
	 * @param array $entry Entry.
	 */
	public static function add_log( array $entry ) {
		update_option( self::LOG, Tadrik_Safe_Updates_Policy::log( self::log(), $entry, 30 ), false );
	}

	/**
	 * Versions that broke checkout and are not offered again.
	 *
	 * @return array
	 */
	public static function blocked() {
		$blocked = get_option( self::BLOCKED, array() );
		return is_array( $blocked ) ? $blocked : array();
	}

	/**
	 * Save the blocked versions.
	 *
	 * @param array $blocked Blocked list.
	 */
	public static function save_blocked( array $blocked ) {
		update_option( self::BLOCKED, $blocked, false );
	}

	/**
	 * Human name of a check.
	 *
	 * @param string $check Check name.
	 * @return string
	 */
	public static function label( $check ) {
		$labels = array(
			'site'            => __( 'Store answers', 'tadrik-safe-updates' ),
			'home'            => __( 'Home page', 'tadrik-safe-updates' ),
			'add_to_cart'     => __( 'Add to cart', 'tadrik-safe-updates' ),
			'checkout_page'   => __( 'Checkout page loads', 'tadrik-safe-updates' ),
			'checkout_form'   => __( 'Checkout form shows', 'tadrik-safe-updates' ),
			'cart_api'        => __( 'Cart (block checkout)', 'tadrik-safe-updates' ),
			'place_order'     => __( 'Test order goes through', 'tadrik-safe-updates' ),
			'payment_methods' => __( 'Payment methods still offered', 'tadrik-safe-updates' ),
		);
		return isset( $labels[ $check ] ) ? $labels[ $check ] : (string) $check;
	}
}
