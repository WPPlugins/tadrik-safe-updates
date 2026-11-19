<?php
/**
 * Judges one HTTP answer from the store: a page, or a Store API (block checkout) response.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Page and API answer checks. Plain PHP.
 */
final class Tadrik_Safe_Updates_Page_Check {

	/**
	 * Text that only shows up when PHP or WordPress failed while building the page.
	 */
	const FATAL_MARKERS = array(
		'There has been a critical error on this website',
		'<b>Fatal error</b>:',
		'PHP Fatal error:',
		'Fatal error: Uncaught',
		'<b>Parse error</b>:',
		'Parse error: syntax error',
	);

	/**
	 * Markup of a checkout form: the checkout block, or the classic shortcode form.
	 * Not "woocommerce-checkout": that is also a body class, present even when the form is gone.
	 */
	const CHECKOUT_MARKERS = array(
		'wp-block-woocommerce-checkout',
		'wc-block-checkout',
		'name="checkout"',
	);

	/**
	 * Judge a page. Redirects count as fine (a classic checkout with an empty cart redirects to the cart).
	 *
	 * @param int    $code  HTTP status, 0 when there was no answer.
	 * @param string $body  Response body.
	 * @param string $error Transport error, when there was no answer.
	 * @return array 'ok' bool, 'detail' string.
	 */
	public static function page( $code, $body, $error = '' ) {
		$code = (int) $code;
		if ( 0 === $code ) {
			return self::result( false, '' !== $error ? 'no answer: ' . $error : 'no answer' );
		}
		$fatal = self::fatal_excerpt( (string) $body );
		if ( '' !== $fatal ) {
			return self::result( false, 'PHP error on the page: ' . $fatal );
		}
		if ( $code >= 400 ) {
			return self::result( false, 'HTTP ' . $code );
		}
		return self::result( true, 'HTTP ' . $code );
	}

	/**
	 * Whether a 200 page shows a checkout form.
	 *
	 * @param int    $code HTTP status.
	 * @param string $body Response body.
	 * @return array 'ok' bool, 'detail' string.
	 */
	public static function checkout_form( $code, $body ) {
		if ( 200 !== (int) $code ) {
			return self::result( false, 'checkout page answered HTTP ' . (int) $code );
		}
		foreach ( self::CHECKOUT_MARKERS as $marker ) {
			if ( false !== strpos( (string) $body, $marker ) ) {
				return self::result( true, 'form found' );
			}
		}
		return self::result( false, 'no checkout form on the checkout page' );
	}

	/**
	 * Judge a Store API answer.
	 *
	 * @param int    $code     HTTP status.
	 * @param string $body     JSON body.
	 * @param string $error    Transport error.
	 * @param array  $statuses HTTP statuses that count as fine.
	 * @return array 'ok' bool, 'detail' string, 'data' decoded JSON (array, empty when not JSON).
	 */
	public static function api( $code, $body, $error = '', array $statuses = array( 200, 201 ) ) {
		$code = (int) $code;
		$data = json_decode( (string) $body, true );
		$data = is_array( $data ) ? $data : array();
		if ( 0 === $code ) {
			$out         = self::result( false, '' !== $error ? 'no answer: ' . $error : 'no answer' );
			$out['data'] = $data;
			return $out;
		}
		$fatal = self::fatal_excerpt( (string) $body );
		if ( '' !== $fatal ) {
			$out         = self::result( false, 'PHP error: ' . $fatal );
			$out['data'] = $data;
			return $out;
		}
		if ( ! in_array( $code, $statuses, true ) ) {
			$message = isset( $data['message'] ) && is_string( $data['message'] ) ? self::clean( $data['message'] ) : '';
			$out     = self::result( false, 'HTTP ' . $code . ( '' !== $message ? ': ' . $message : '' ) );
			$out['data'] = $data;
			return $out;
		}
		if ( empty( $data ) ) {
			$out         = self::result( false, 'HTTP ' . $code . ' but the answer is not JSON' );
			$out['data'] = $data;
			return $out;
		}
		$out         = self::result( true, 'HTTP ' . $code );
		$out['data'] = $data;
		return $out;
	}

	/**
	 * The first PHP error line in a body, cleaned and cut to 200 characters; '' when none.
	 *
	 * @param string $body Response body.
	 * @return string
	 */
	public static function fatal_excerpt( $body ) {
		foreach ( self::FATAL_MARKERS as $marker ) {
			$at = strpos( $body, $marker );
			if ( false === $at ) {
				continue;
			}
			$line = substr( $body, $at, 400 );
			$cut  = strpos( $line, "\n" );
			if ( false !== $cut && $cut > strlen( $marker ) ) {
				$line = substr( $line, 0, $cut );
			}
			return self::clean( $line );
		}
		return '';
	}

	/**
	 * Strip tags and extra space, cut to 200 characters.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function clean( $text ) {
		$text = (string) preg_replace( '/<[^>]*>/', '', (string) $text ); // Plain PHP: the engine has no WordPress.
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );
		if ( strlen( $text ) > 200 ) {
			$text = substr( $text, 0, 197 ) . '...';
		}
		return $text;
	}

	/**
	 * A check result.
	 *
	 * @param bool   $ok     Passed.
	 * @param string $detail What was seen.
	 * @return array
	 */
	private static function result( $ok, $detail ) {
		return array(
			'ok'     => (bool) $ok,
			'detail' => (string) $detail,
		);
	}
}
