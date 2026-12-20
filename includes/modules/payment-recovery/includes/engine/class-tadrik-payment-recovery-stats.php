<?php
/**
 * Monthly counts and recovered money. Plain PHP, no WordPress.
 *
 * @package Tadrik_Payment_Recovery
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stats ledger.
 */
final class Tadrik_Payment_Recovery_Stats {

	const KINDS      = array( 'sent', 'clicked', 'recovered' );
	const MAX_MONTHS = 24;

	/**
	 * The month an event belongs to, in store time.
	 *
	 * @param int $ts     Unix time.
	 * @param int $offset Store offset from UTC in seconds.
	 * @return string YYYY-MM.
	 */
	public static function month_key( $ts, $offset ) {
		return gmdate( 'Y-m', (int) $ts + (int) $offset );
	}

	/**
	 * Count one event.
	 *
	 * @param array  $ledger   Ledger.
	 * @param string $kind     sent | clicked | recovered.
	 * @param string $month    YYYY-MM.
	 * @param string $currency Currency code (recovered only).
	 * @param float  $amount   Order total (recovered only).
	 * @return array
	 */
	public static function add( array $ledger, $kind, $month, $currency = '', $amount = 0 ) {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return $ledger;
		}
		$month            = (string) $month;
		$row              = self::month( $ledger, $month );
		$row[ $kind ]     = $row[ $kind ] + 1;
		if ( 'recovered' === $kind ) {
			$code                   = strtoupper( (string) $currency );
			$row['amount'][ $code ] = round( ( isset( $row['amount'][ $code ] ) ? $row['amount'][ $code ] : 0 ) + round( (float) $amount, 2 ), 2 );
		}
		$ledger[ $month ] = $row;

		ksort( $ledger );
		while ( count( $ledger ) > self::MAX_MONTHS ) {
			reset( $ledger );
			unset( $ledger[ key( $ledger ) ] );
		}
		return $ledger;
	}

	/**
	 * One month, zeros when there is nothing.
	 *
	 * @param array  $ledger Ledger.
	 * @param string $month  YYYY-MM.
	 * @return array
	 */
	public static function month( array $ledger, $month ) {
		$row = array(
			'sent'      => 0,
			'clicked'   => 0,
			'recovered' => 0,
			'amount'    => array(),
		);
		if ( isset( $ledger[ $month ] ) && is_array( $ledger[ $month ] ) ) {
			foreach ( self::KINDS as $kind ) {
				$row[ $kind ] = isset( $ledger[ $month ][ $kind ] ) ? (int) $ledger[ $month ][ $kind ] : 0;
			}
			if ( isset( $ledger[ $month ]['amount'] ) && is_array( $ledger[ $month ]['amount'] ) ) {
				foreach ( $ledger[ $month ]['amount'] as $code => $value ) {
					$row['amount'][ (string) $code ] = (float) $value;
				}
			}
		}
		return $row;
	}

	/**
	 * Count and value of a list of orders, per currency.
	 *
	 * @param array $rows Rows with total and currency.
	 * @return array count, amount.
	 */
	public static function sum( array $rows ) {
		$amount = array();
		foreach ( $rows as $row ) {
			$code            = strtoupper( isset( $row['currency'] ) ? (string) $row['currency'] : '' );
			$amount[ $code ] = ( isset( $amount[ $code ] ) ? $amount[ $code ] : 0 ) + ( isset( $row['total'] ) ? (float) $row['total'] : 0 );
		}
		foreach ( $amount as $code => $value ) {
			$amount[ $code ] = round( $value, 2 );
		}
		ksort( $amount );
		return array(
			'count'  => count( $rows ),
			'amount' => $amount,
		);
	}
}
