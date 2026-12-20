<?php
/**
 * Runs one checkout test against the store itself, the way a shopper would:
 * home page, add the test item to the cart, the checkout page, the cart as the checkout block
 * reads it, then a test order through the Store API (what the checkout block posts).
 *
 * Every step is a separate HTTP request to the store, so the test sees the code that is on disk
 * now (the freshly updated plugin), not the code loaded in the request that ran the update.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checkout test runner.
 */
final class Tadrik_Safe_Updates_Runner {

	/**
	 * Seconds for one request.
	 */
	const TIMEOUT = 15;

	/**
	 * Seconds for the whole test; later steps are skipped after that (an update request has a time limit too).
	 */
	const BUDGET = 50;

	/**
	 * Cookies of the test shopper.
	 *
	 * @var array
	 */
	private $cookies = array();

	/**
	 * Store API nonce of the test shopper.
	 *
	 * @var string
	 */
	private $nonce = '';

	/**
	 * One-time token for this test.
	 *
	 * @var string
	 */
	private $token = '';

	/**
	 * Start time.
	 *
	 * @var float
	 */
	private $started = 0.0;

	/**
	 * Run one checkout test.
	 *
	 * @return array A test run (see Tadrik_Safe_Updates_Verdict).
	 */
	public static function run() {
		$runner = new self();
		return $runner->test();
	}

	/**
	 * The test item, made on first use: private, hidden, virtual, and never buyable by a shopper.
	 *
	 * @return int Product id, 0 when it can't be made.
	 */
	public static function ensure_product() {
		$id = Tadrik_Safe_Updates_Probe_Mode::product_id();
		if ( $id ) {
			$product = wc_get_product( $id );
			if ( $product && 'trash' !== $product->get_status() ) {
				return $id;
			}
		}
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			return 0;
		}
		$product = new WC_Product_Simple();
		$product->set_name( __( 'Safe Updates test item', 'tadrik-safe-updates' ) );
		$product->set_status( 'private' );
		$product->set_catalog_visibility( 'hidden' );
		$product->set_virtual( true );
		$product->set_regular_price( '1.00' );
		$product->set_sold_individually( true );
		$product->set_tax_status( 'none' );
		$product->set_reviews_allowed( false );
		$product->set_short_description( __( 'Used by Tadrik Safe Updates to test your checkout after updates. Shoppers can never buy it. If you delete it, it is made again before the next test.', 'tadrik-safe-updates' ) );
		$id = (int) $product->save();
		update_option( Tadrik_Safe_Updates_Probe_Mode::PRODUCT, $id, false );
		return $id;
	}

	/**
	 * Delete test orders left behind (a test that timed out, a draft the checkout made).
	 *
	 * @param int    $min_age Only orders at least this many seconds old (ignored with $run_id).
	 * @param string $run_id  Only the orders of this test run, any age.
	 * @return int Orders deleted.
	 */
	public static function sweep_orders( $min_age = 600, $run_id = '' ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$statuses = array_keys( wc_get_order_statuses() );
		$statuses[] = 'wc-checkout-draft';
		// meta_key / meta_value work with both order stores; meta_query only works with the newer one.
		$query = array(
			'limit'    => 50,
			'status'   => $statuses,
			'return'   => 'ids',
			'meta_key' => Tadrik_Safe_Updates_Probe_Mode::ORDER_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		);
		if ( '' !== (string) $run_id ) {
			$query['meta_value'] = (string) $run_id; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		} else {
			$query['meta_compare'] = 'EXISTS';
			$query['date_created'] = '<' . ( time() - (int) $min_age );
		}
		$ids = wc_get_orders( $query );
		$deleted = 0;
		foreach ( (array) $ids as $id ) {
			if ( self::delete_order( (int) $id ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * Delete one test order, only if it carries the test mark.
	 *
	 * @param int $order_id Order id.
	 * @return bool
	 */
	public static function delete_order( $order_id ) {
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order || '' === (string) $order->get_meta( Tadrik_Safe_Updates_Probe_Mode::ORDER_META ) ) {
			return false;
		}
		return (bool) $order->delete( true );
	}

	/**
	 * The test.
	 *
	 * @return array
	 */
	private function test() {
		$this->started = microtime( true );
		$checks        = array();
		$methods       = array();
		$reached       = false;
		$order_id      = 0;

		$product_id = self::ensure_product();
		$this->token = wp_generate_password( 40, false );
		update_option( Tadrik_Safe_Updates_Probe_Mode::token_option( $this->token ), time() + 10 * MINUTE_IN_SECONDS, false );

		try {
			// 1. Home page.
			$r               = $this->request( 'GET', home_url( '/' ) );
			$reached         = $reached || $r['code'] > 0;
			$checks['home']  = Tadrik_Safe_Updates_Page_Check::page( $r['code'], $r['body'], $r['error'] );

			// 2. Add the test item to a cart (the classic add-to-cart link every theme supports).
			if ( $product_id && $this->time_left() ) {
				$r                     = $this->request( 'GET', add_query_arg( 'add-to-cart', $product_id, home_url( '/' ) ) );
				$reached               = $reached || $r['code'] > 0;
				$checks['add_to_cart'] = Tadrik_Safe_Updates_Page_Check::page( $r['code'], $r['body'], $r['error'] );
				if ( $checks['add_to_cart']['ok'] && '' !== $r['notice'] ) {
					$checks['add_to_cart'] = array(
						'ok'     => false,
						'detail' => 'WooCommerce: ' . $r['notice'],
					);
				}
			}

			// 3. The checkout page with that cart: it loads, and it shows a checkout form.
			$checkout_id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;
			if ( $checkout_id > 0 && $this->time_left() ) {
				$url = get_permalink( $checkout_id );
				if ( $url ) {
					$r                       = $this->request( 'GET', $url );
					$reached                 = $reached || $r['code'] > 0;
					$checks['checkout_page'] = Tadrik_Safe_Updates_Page_Check::page( $r['code'], $r['body'], $r['error'] );
					$checks['checkout_form'] = Tadrik_Safe_Updates_Page_Check::checkout_form( $r['code'], $r['body'] );
				}
			}

			// 4. The cart as the checkout block reads it: the item is in it, and which payment methods are offered.
			if ( $this->time_left() ) {
				$r       = $this->request( 'GET', $this->store_api( 'cart' ) );
				$reached = $reached || $r['code'] > 0;
				$api     = Tadrik_Safe_Updates_Page_Check::api( $r['code'], $r['body'], $r['error'], array( 200 ) );
				if ( $api['ok'] && $product_id && ! $this->cart_has( $api['data'], $product_id ) ) {
					$api['ok']     = false;
					$api['detail'] = 'the test item is not in the cart';
				}
				$checks['cart_api'] = array(
					'ok'     => $api['ok'],
					'detail' => $api['detail'],
				);
				if ( $api['ok'] ) {
					$methods = $this->payment_methods( $api['data'] );
				}
			}

			// 5. A test order through the Store API, paid with the test method (no money moves).
			if ( $this->time_left() && '' !== $this->nonce && ! empty( $checks['cart_api']['ok'] ) ) {
				$address = $this->address();
				$body    = wp_json_encode(
					array(
						'billing_address'  => $address,
						'shipping_address' => $this->without_contact( $address ),
						'payment_method'   => Tadrik_Safe_Updates_Probe_Mode::GATEWAY,
						'payment_data'     => array(),
						'customer_note'    => 'Tadrik Safe Updates checkout test',
					)
				);
				$r       = $this->request(
					'POST',
					$this->store_api( 'checkout' ),
					$body,
					array(
						'Content-Type' => 'application/json',
						'Nonce'        => $this->nonce,
					)
				);
				$api     = Tadrik_Safe_Updates_Page_Check::api( $r['code'], $r['body'], $r['error'], array( 200 ) );
				if ( isset( $api['data']['order_id'] ) ) {
					$order_id = (int) $api['data']['order_id'];
				}
				if ( $api['ok'] && $order_id <= 0 ) {
					$api['ok']     = false;
					$api['detail'] = 'no order was created';
				}
				$checks['place_order'] = array(
					'ok'     => $api['ok'],
					'detail' => $api['ok'] ? 'order created' : $api['detail'],
				);
			} elseif ( isset( $checks['cart_api'] ) ) {
				$checks['place_order'] = array(
					'ok'     => false,
					'detail' => '' === $this->nonce ? 'no Store API nonce' : 'skipped: the cart could not be read',
				);
			}
		} finally {
			delete_option( Tadrik_Safe_Updates_Probe_Mode::token_option( $this->token ) );
			if ( $order_id > 0 ) {
				self::delete_order( $order_id );
			}
			// Everything this run made (a failed checkout leaves a draft), then old leftovers of runs
			// that died. Not newer ones: those may belong to a test running right now.
			self::sweep_orders( 0, Tadrik_Safe_Updates_Probe_Mode::run_id( $this->token ) );
			self::sweep_orders( 10 * MINUTE_IN_SECONDS );
		}

		return array(
			'reached'         => $reached,
			'checks'          => $checks,
			'payment_methods' => $methods,
			'time'            => time(),
			'seconds'         => round( microtime( true ) - $this->started, 1 ),
		);
	}

	/**
	 * One request as the test shopper. Redirects are not followed.
	 *
	 * @param string      $method  GET or POST.
	 * @param string      $url     Address.
	 * @param string|null $body    Body.
	 * @param array       $headers Extra headers.
	 * @return array 'code', 'body', 'error'.
	 */
	private function request( $method, $url, $body = null, array $headers = array() ) {
		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'cookies'     => $this->cookies,
			'headers'     => array_merge(
				array(
					Tadrik_Safe_Updates_Probe_Mode::HEADER => $this->token,
					'Cache-Control'                        => 'no-cache',
				),
				$headers
			),
			// The store calls itself, like WordPress's own Site Health loopback test.
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		// A unique query string keeps page caches out of the way.
		$url      = add_query_arg( 'tadrik-su', wp_rand( 100000, 999999 ), $url );
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'code'   => 0,
				'body'   => '',
				'error'  => $response->get_error_message(),
				'notice' => '',
			);
		}
		foreach ( wp_remote_retrieve_cookies( $response ) as $cookie ) {
			if ( '' === $cookie->value || 'deleted' === $cookie->value ) {
				unset( $this->cookies[ $cookie->name ] );
			} else {
				$this->cookies[ $cookie->name ] = $cookie->value;
			}
		}
		$nonce = wp_remote_retrieve_header( $response, 'nonce' );
		if ( is_string( $nonce ) && '' !== $nonce ) {
			$this->nonce = $nonce;
		}
		$notice = wp_remote_retrieve_header( $response, strtolower( Tadrik_Safe_Updates_Probe_Mode::HEADER ) . '-notice' );
		return array(
			'code'   => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
			'error'  => '',
			'notice' => is_string( $notice ) ? $notice : '',
		);
	}

	/**
	 * Store API address; works with and without pretty permalinks.
	 *
	 * @param string $route Route after /wc/store/v1/.
	 * @return string
	 */
	private function store_api( $route ) {
		return add_query_arg( 'rest_route', '/wc/store/v1/' . $route, home_url( '/' ) );
	}

	/**
	 * Whether time is left for another step.
	 *
	 * @return bool
	 */
	private function time_left() {
		return ( microtime( true ) - $this->started ) < self::BUDGET;
	}

	/**
	 * Whether the Store API cart holds the product.
	 *
	 * @param array $cart       Decoded cart.
	 * @param int   $product_id Product id.
	 * @return bool
	 */
	private function cart_has( array $cart, $product_id ) {
		foreach ( (array) ( isset( $cart['items'] ) ? $cart['items'] : array() ) as $item ) {
			if ( isset( $item['id'] ) && (int) $item['id'] === (int) $product_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Payment method ids the cart offers, without our own test method, sorted.
	 *
	 * @param array $cart Decoded cart.
	 * @return array
	 */
	private function payment_methods( array $cart ) {
		$out = array();
		foreach ( (array) ( isset( $cart['payment_methods'] ) ? $cart['payment_methods'] : array() ) as $id ) {
			if ( is_string( $id ) && Tadrik_Safe_Updates_Probe_Mode::GATEWAY !== $id ) {
				$out[] = $id;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * The test buyer: the store's own address, so shipping and tax rules see a normal local buyer.
	 *
	 * @return array
	 */
	private function address() {
		$countries = WC()->countries;
		$country   = $countries ? (string) $countries->get_base_country() : '';
		return array(
			'first_name' => 'Safe',
			'last_name'  => 'Updates Test',
			'company'    => '',
			'address_1'  => $countries && '' !== (string) $countries->get_base_address() ? (string) $countries->get_base_address() : '1 Test Street',
			'address_2'  => '',
			'city'       => $countries && '' !== (string) $countries->get_base_city() ? (string) $countries->get_base_city() : 'Test City',
			'state'      => $countries ? (string) $countries->get_base_state() : '',
			'postcode'   => $countries ? (string) $countries->get_base_postcode() : '',
			'country'    => '' !== $country ? $country : 'US',
			'email'      => 'safe-updates-test@example.com',
			'phone'      => '0000000000',
		);
	}

	/**
	 * A shipping address has no email.
	 *
	 * @param array $address Billing address.
	 * @return array
	 */
	private function without_contact( array $address ) {
		unset( $address['email'] );
		return $address;
	}
}
