<?php
/**
 * Settings: defaults and sanitizing. Plain PHP, no WordPress.
 *
 * @package Tadrik_Payment_Recovery
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings rules.
 */
final class Tadrik_Payment_Recovery_Settings {

	const MIN_DELAY = 15;
	const MAX_DELAY = 20160;

	/**
	 * Integer ranges: key => array( min, max ).
	 */
	const RANGES = array(
		'steps'            => array( 1, 3 ),
		'keep_days'        => array( 1, 30 ),
		'discount_percent' => array( 0, 50 ),
		'discount_days'    => array( 1, 30 ),
	);

	/**
	 * Text fields and their longest length.
	 */
	const TEXTS = array(
		'subject_pending' => 200,
		'subject_failed'  => 200,
		'intro_pending'   => 1000,
		'intro_failed'    => 1000,
	);

	const BOOLS = array( 'enabled', 'alt_methods', 'weekly_report' );

	/**
	 * The defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'           => true,
			'delays'            => array( 60, 1440, 4320 ),
			'steps'             => 3,
			'keep_days'         => 3,
			'excluded_gateways' => array( 'bacs', 'cheque', 'cod' ),
			'subject_pending'   => '',
			'subject_failed'    => '',
			'intro_pending'     => '',
			'intro_failed'      => '',
			'alt_methods'       => true,
			'discount_percent'  => 0,
			'discount_days'     => 3,
			'weekly_report'     => false,
			'report_email'      => '',
		);
	}

	/**
	 * Whether failed subscription renewals are included (opt-in, false by default).
	 *
	 * @param array $settings Sanitized or partial settings.
	 * @return bool
	 */
	public static function include_renewals( array $settings ) {
		return ! empty( $settings['include_renewals'] );
	}

	/**
	 * Clean saved or submitted settings.
	 *
	 * @param mixed $input Raw settings.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$defaults = self::defaults();
		if ( ! is_array( $input ) ) {
			return $defaults;
		}
		$out = $defaults;

		foreach ( self::BOOLS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$out[ $key ] = self::to_bool( $input[ $key ] );
			}
		}

		if ( array_key_exists( 'include_renewals', $input ) ) {
			$out['include_renewals'] = self::to_bool( $input['include_renewals'] );
		}

		foreach ( self::RANGES as $key => $range ) {
			if ( array_key_exists( $key, $input ) && is_numeric( $input[ $key ] ) ) {
				$out[ $key ] = max( $range[0], min( $range[1], (int) $input[ $key ] ) );
			}
		}

		if ( array_key_exists( 'delays', $input ) ) {
			$out['delays'] = self::delays( $input['delays'] );
		}

		if ( array_key_exists( 'excluded_gateways', $input ) ) {
			$out['excluded_gateways'] = self::gateways( $input['excluded_gateways'] );
		}

		foreach ( self::TEXTS as $key => $max ) {
			if ( array_key_exists( $key, $input ) ) {
				$out[ $key ] = self::text( $input[ $key ], $max );
			}
		}

		if ( array_key_exists( 'report_email', $input ) ) {
			$email               = is_string( $input['report_email'] ) ? strtolower( trim( $input['report_email'] ) ) : '';
			$out['report_email'] = false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : '';
		}

		return $out;
	}

	/**
	 * Truthy values from forms and options.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function to_bool( $value ) {
		if ( true === $value || 1 === $value ) {
			return true;
		}
		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), array( '1', 'yes', 'on', 'true' ), true );
		}
		return false;
	}

	/**
	 * Three delays in minutes, each in range and at least an hour after the one before.
	 *
	 * @param mixed $value Raw delays.
	 * @return array
	 */
	private static function delays( $value ) {
		$defaults = self::defaults();
		$defaults = $defaults['delays'];
		if ( ! is_array( $value ) ) {
			return $defaults;
		}
		$value = array_values( $value );
		$out   = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$delay = ( isset( $value[ $i ] ) && is_numeric( $value[ $i ] ) ) ? (int) $value[ $i ] : $defaults[ $i ];
			$delay = max( self::MIN_DELAY, min( self::MAX_DELAY, $delay ) );
			if ( $i > 0 ) {
				$delay = max( $delay, $out[ $i - 1 ] + 60 );
			}
			$out[] = $delay;
		}
		return $out;
	}

	/**
	 * Gateway ids from an array or a comma-separated string.
	 *
	 * @param mixed $value Raw list.
	 * @return array
	 */
	private static function gateways( $value ) {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $id ) {
			if ( ! is_string( $id ) ) {
				continue;
			}
			$id = strtolower( trim( $id ) );
			if ( preg_match( '/^[a-z0-9_\-]{1,64}$/', $id ) && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Plain text, cut to a length.
	 *
	 * @param mixed $value Raw text.
	 * @param int   $max   Longest length in characters.
	 * @return string
	 */
	private static function text( $value, $max ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		// Tags out (script and style with their content), the way wp_strip_all_tags() does it.
		$value = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $value );
		$value = trim( preg_replace( '/<[^>]*>/', '', (string) $value ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}
}
