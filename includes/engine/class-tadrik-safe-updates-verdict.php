<?php
/**
 * Compares a checkout test run after an update with the run before it.
 *
 * A check only counts when it passed before the update. Stores differ (no guest checkout,
 * a required custom field, a host that blocks its own pages), so an absolute judgement
 * would roll back good updates; "it worked before and doesn't now" is what an update broke.
 *
 * A test run ("result") is an array:
 *   'reached'         bool   at least one request got an HTTP answer
 *   'checks'          array  name => array( 'ok' => bool, 'detail' => string )
 *   'payment_methods' array  ids of the payment methods offered to the test cart
 *   'time'            int    Unix time of the run
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Before/after verdict.
 */
final class Tadrik_Safe_Updates_Verdict {

	const PASS         = 'pass';
	const FAIL         = 'fail';
	const INCONCLUSIVE = 'inconclusive';

	/**
	 * Compare the run after an update with the run before it.
	 *
	 * @param array|null $before Run before the update (the baseline), or null when there is none.
	 * @param array      $after  Run after the update.
	 * @return array 'status' (pass|fail|inconclusive), 'broken' (list of array( 'check', 'detail' )),
	 *               'compared' (checks that passed before), 'reason' (why inconclusive, else '').
	 */
	public static function compare( $before, array $after ) {
		$out = array(
			'status'   => self::INCONCLUSIVE,
			'broken'   => array(),
			'compared' => 0,
			'reason'   => '',
		);

		if ( ! is_array( $before ) || empty( $before['reached'] ) ) {
			$out['reason'] = 'no_baseline';
			return $out;
		}

		$passed = self::passed( $before );
		if ( empty( $passed ) ) {
			$out['reason'] = 'nothing_passed_before';
			return $out;
		}
		$out['compared'] = count( $passed );

		if ( empty( $after['reached'] ) ) {
			// The store answered before the update and doesn't answer now.
			$out['status']   = self::FAIL;
			$out['broken'][] = array(
				'check'  => 'site',
				'detail' => self::first_detail( $after ),
			);
			return $out;
		}

		$now = isset( $after['checks'] ) && is_array( $after['checks'] ) ? $after['checks'] : array();
		foreach ( $passed as $name ) {
			if ( ! isset( $now[ $name ] ) || empty( $now[ $name ]['ok'] ) ) {
				$out['broken'][] = array(
					'check'  => $name,
					'detail' => isset( $now[ $name ]['detail'] ) ? (string) $now[ $name ]['detail'] : 'not run',
				);
			}
		}

		// Payment methods are only compared when the cart could be read both times.
		if ( in_array( 'cart_api', $passed, true ) && ! empty( $now['cart_api']['ok'] ) ) {
			$lost = self::lost_payment_methods( $before, $after );
			if ( ! empty( $lost ) ) {
				$out['broken'][] = array(
					'check'  => 'payment_methods',
					'detail' => implode( ', ', $lost ),
				);
			}
		}

		$out['status'] = empty( $out['broken'] ) ? self::PASS : self::FAIL;
		return $out;
	}

	/**
	 * Names of the checks that passed in a run, in run order.
	 *
	 * @param array $result A test run.
	 * @return array
	 */
	public static function passed( array $result ) {
		$names = array();
		if ( empty( $result['checks'] ) || ! is_array( $result['checks'] ) ) {
			return $names;
		}
		foreach ( $result['checks'] as $name => $check ) {
			if ( is_array( $check ) && ! empty( $check['ok'] ) ) {
				$names[] = (string) $name;
			}
		}
		return $names;
	}

	/**
	 * Payment methods offered before and missing after.
	 *
	 * @param array $before Run before.
	 * @param array $after  Run after.
	 * @return array Ids, sorted.
	 */
	public static function lost_payment_methods( array $before, array $after ) {
		$was  = isset( $before['payment_methods'] ) && is_array( $before['payment_methods'] ) ? $before['payment_methods'] : array();
		$now  = isset( $after['payment_methods'] ) && is_array( $after['payment_methods'] ) ? $after['payment_methods'] : array();
		$lost = array_values( array_diff( array_map( 'strval', $was ), array_map( 'strval', $now ) ) );
		sort( $lost );
		return $lost;
	}

	/**
	 * Whether a stored run can serve as the baseline at $now.
	 *
	 * @param array|null $result  Stored run.
	 * @param int        $now     Unix time.
	 * @param int        $max_age Oldest usable age in seconds.
	 * @return bool
	 */
	public static function usable_baseline( $result, $now, $max_age ) {
		if ( ! is_array( $result ) || empty( $result['reached'] ) || empty( $result['time'] ) ) {
			return false;
		}
		if ( empty( self::passed( $result ) ) ) {
			return false;
		}
		$age = (int) $now - (int) $result['time'];
		return $age >= 0 && $age <= (int) $max_age;
	}

	/**
	 * The first failure detail of a run, for messages.
	 *
	 * @param array $result A test run.
	 * @return string
	 */
	private static function first_detail( array $result ) {
		if ( ! empty( $result['checks'] ) && is_array( $result['checks'] ) ) {
			foreach ( $result['checks'] as $check ) {
				if ( is_array( $check ) && empty( $check['ok'] ) && ! empty( $check['detail'] ) ) {
					return (string) $check['detail'];
				}
			}
		}
		return 'no response';
	}
}
