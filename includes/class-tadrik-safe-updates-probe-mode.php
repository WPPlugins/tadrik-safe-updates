<?php
/**
 * What changes for a checkout test request, and only for it.
 *
 * A test request carries the header X-Tadrik-Safe-Updates with a one-time token the runner
 * saved a moment before (it expires after 10 minutes and is deleted when the test ends).
 * Each run has its own token in its own option, so two runs at once (the daily test and an
 * update, say) can't overwrite each other's token.
 * Only such a request may buy the hidden test item, sees the test payment method, and sends
 * no email and no webhook. Every other request sees the store exactly as before: the test item
 * can't be bought and the test payment method doesn't exist.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Probe mode.
 */
final class Tadrik_Safe_Updates_Probe_Mode {

	const HEADER       = 'X-Tadrik-Safe-Updates';
	const SERVER_KEY   = 'HTTP_X_TADRIK_SAFE_UPDATES';
	const TOKEN_PREFIX = 'tadrik_safe_updates_probe_';
	const PRODUCT      = 'tadrik_safe_updates_product_id';
	const ORDER_META   = '_tadrik_safe_updates_test';
	const GATEWAY      = 'tadrik_safe_updates_test';

	/**
	 * Cached answer for this request.
	 *
	 * @var bool|null
	 */
	private static $active = null;

	/**
	 * Whether this request is a checkout test.
	 *
	 * @return bool
	 */
	public static function active() {
		if ( null !== self::$active ) {
			return self::$active;
		}
		self::$active = false;
		if ( empty( $_SERVER[ self::SERVER_KEY ] ) ) {
			return false;
		}
		$sent = sanitize_text_field( wp_unslash( $_SERVER[ self::SERVER_KEY ] ) );
		// Tokens are 40 letters and digits (wp_generate_password with no special characters).
		if ( ! preg_match( '/^[A-Za-z0-9]{40}$/', $sent ) ) {
			return false;
		}
		// Read straight from the table, not get_option(): a wrong token would otherwise add a
		// "missing option" entry to the persistent notoptions cache for every header value sent.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one lookup by exact name; get_option() would cache every miss.
		$expires = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::token_option( $sent ) ) );
		if ( null !== $expires && (int) $expires >= time() ) {
			self::$active = true;
		}
		return self::$active;
	}

	/**
	 * Option that holds a token's expiry time. The name comes from a hash of the token, so the
	 * token itself is never stored and a request can only match its own option.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function token_option( $token ) {
		return self::TOKEN_PREFIX . substr( hash( 'sha256', (string) $token ), 0, 32 );
	}

	/**
	 * Id of a test run, stored on its test orders so the run can delete everything it made.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function run_id( $token ) {
		return substr( hash( 'sha256', 'run:' . (string) $token ), 0, 16 );
	}

	/**
	 * The test item's product id (0 when not made yet).
	 *
	 * @return int
	 */
	public static function product_id() {
		return (int) get_option( self::PRODUCT, 0 );
	}

	/**
	 * Register hooks.
	 */
	public function init() {
		add_filter( 'woocommerce_is_purchasable', array( $this, 'purchasable' ), 999, 2 );

		if ( ! self::active() ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the shared constant page-cache plugins read.
		}
		add_action( 'send_headers', 'nocache_headers' );
		add_filter( 'woocommerce_payment_gateways', array( $this, 'add_gateway' ) );
		add_filter( 'pre_option_woocommerce_enable_guest_checkout', array( $this, 'yes' ) );
		add_filter( 'woocommerce_checkout_registration_required', '__return_false', 999 );
		add_filter( 'pre_wp_mail', array( $this, 'no_mail' ), 999 );
		add_filter( 'woocommerce_webhook_should_deliver', '__return_false', 999 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'tag_order' ), 1 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'tag_order' ), 1 );
		// After WooCommerce's add-to-cart handler (wp_loaded, 20): a failed add shows only as a notice on the page.
		add_action( 'wp_loaded', array( $this, 'report_notices' ), 99 );
	}

	/**
	 * Send WooCommerce's error notices of this request back to the runner in a header.
	 */
	public function report_notices() {
		if ( ! function_exists( 'wc_get_notices' ) || headers_sent() || ! WC()->session ) {
			return;
		}
		$texts = array();
		foreach ( (array) wc_get_notices( 'error' ) as $notice ) {
			$texts[] = is_array( $notice ) && isset( $notice['notice'] ) ? (string) $notice['notice'] : (string) $notice;
		}
		if ( $texts ) {
			$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( implode( ' | ', $texts ) ) ) );
			header( self::HEADER . '-Notice: ' . substr( $text, 0, 300 ) );
		}
	}

	/**
	 * The test item can only be bought by a test request; everything else is untouched.
	 *
	 * @param bool       $purchasable Current answer.
	 * @param WC_Product $product     Product.
	 * @return bool
	 */
	public function purchasable( $purchasable, $product ) {
		$id = self::product_id();
		if ( $id && is_object( $product ) && method_exists( $product, 'get_id' ) && (int) $product->get_id() === $id ) {
			return self::active();
		}
		return $purchasable;
	}

	/**
	 * Add the test payment method (test requests only).
	 *
	 * @param array $gateways Gateway class names or objects.
	 * @return array
	 */
	public function add_gateway( $gateways ) {
		require_once TADRIK_SAFE_UPDATES_DIR . 'includes/class-tadrik-safe-updates-gateway.php';
		$gateways[] = 'Tadrik_Safe_Updates_Gateway';
		return $gateways;
	}

	/**
	 * Option value "yes".
	 *
	 * @return string
	 */
	public function yes() {
		return 'yes';
	}

	/**
	 * Send no email while testing: the order is a test and is deleted seconds later.
	 *
	 * @return bool
	 */
	public function no_mail() {
		return false;
	}

	/**
	 * Mark the order as a test so it can always be found and deleted.
	 *
	 * @param WC_Order $order Order.
	 */
	public function tag_order( $order ) {
		if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) && ! empty( $_SERVER[ self::SERVER_KEY ] ) ) {
			$order->update_meta_data( self::ORDER_META, self::run_id( sanitize_text_field( wp_unslash( $_SERVER[ self::SERVER_KEY ] ) ) ) );
		}
	}
}
