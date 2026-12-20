<?php
/**
 * Signed links in the reminder email. Plain PHP, no WordPress.
 *
 * @package Tadrik_Payment_Recovery
 */

defined( 'ABSPATH' ) || exit;

/**
 * Link signatures.
 */
final class Tadrik_Payment_Recovery_Token {

	const TTL = 2592000;

	/**
	 * The signature for one action on one order.
	 *
	 * @param string $secret    Site secret.
	 * @param string $action    pay | cancel.
	 * @param int    $order_id  Order id.
	 * @param string $order_key WooCommerce order key.
	 * @param int    $expires   Unix time the link stops working.
	 * @return string 32 hex characters.
	 */
	public static function make( $secret, $action, $order_id, $order_key, $expires ) {
		$data = (string) $action . '|' . (int) $order_id . '|' . (string) $order_key . '|' . (int) $expires;
		return substr( hash_hmac( 'sha256', $data, (string) $secret ), 0, 32 );
	}

	/**
	 * Whether a signature is right and not expired.
	 *
	 * @param string $secret    Site secret.
	 * @param string $action    pay | cancel.
	 * @param int    $order_id  Order id.
	 * @param string $order_key WooCommerce order key.
	 * @param int    $expires   Unix time from the link.
	 * @param mixed  $token     Signature from the link.
	 * @param int    $now       Current time.
	 * @return bool
	 */
	public static function check( $secret, $action, $order_id, $order_key, $expires, $token, $now ) {
		if ( '' === (string) $secret || ! is_string( $token ) || '' === $token ) {
			return false;
		}
		if ( (int) $expires < (int) $now ) {
			return false;
		}
		return hash_equals( self::make( $secret, $action, $order_id, $order_key, $expires ), $token );
	}
}
