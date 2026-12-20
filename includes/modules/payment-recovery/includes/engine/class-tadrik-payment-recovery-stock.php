<?php
/**
 * Can the order's items still be supplied? WooCommerce's own check for failed orders,
 * used for pending orders kept past their stock hold. Plain PHP, no WordPress.
 *
 * @package Tadrik_Payment_Recovery
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stock check.
 */
final class Tadrik_Payment_Recovery_Stock {

	/**
	 * Names of the items that can't be supplied.
	 *
	 * @param array $lines Order lines (see SPEC.md).
	 * @return array Unique names, in line order.
	 */
	public static function short( array $lines ) {
		$needed = array();
		foreach ( $lines as $line ) {
			$id            = isset( $line['stock_id'] ) ? (int) $line['stock_id'] : 0;
			$needed[ $id ] = ( isset( $needed[ $id ] ) ? $needed[ $id ] : 0 ) + ( isset( $line['qty'] ) ? (float) $line['qty'] : 0 );
		}

		$short = array();
		foreach ( $lines as $line ) {
			$name = isset( $line['name'] ) ? (string) $line['name'] : '';
			$id   = isset( $line['stock_id'] ) ? (int) $line['stock_id'] : 0;
			$out  = empty( $line['in_stock'] );
			if ( ! $out && ! empty( $line['manage'] ) && empty( $line['backorders'] ) ) {
				$stock = isset( $line['stock'] ) ? (float) $line['stock'] : 0;
				$held  = isset( $line['held'] ) ? (float) $line['held'] : 0;
				$out   = $stock < $held + $needed[ $id ];
			}
			if ( $out && ! in_array( $name, $short, true ) ) {
				$short[] = $name;
			}
		}
		return $short;
	}
}
