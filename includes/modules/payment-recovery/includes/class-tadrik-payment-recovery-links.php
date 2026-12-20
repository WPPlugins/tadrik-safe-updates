<?php
/**
 * The two links in the reminder: pay (straight to WooCommerce's order-pay page, without the
 * email-verification step) and cancel (a confirm page first, so mail scanners that open links
 * can't cancel orders).
 *
 * @package Tadrik_Payment_Recovery
 */

defined( 'ABSPATH' ) || exit;

/**
 * Link handler.
 */
final class Tadrik_Payment_Recovery_Links {

	const ARG = 'tadrik-pr';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'template_redirect', array( $this, 'handle' ), 5 );
		add_filter( 'woocommerce_order_email_verification_required', array( $this, 'verified_by_link' ), 10, 3 );
	}

	/**
	 * A signed link for an order.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $action pay | cancel.
	 * @return string
	 */
	public static function url( WC_Order $order, $action ) {
		$expires = time() + Tadrik_Payment_Recovery_Token::TTL;
		return add_query_arg(
			array(
				self::ARG => $action,
				'order'   => $order->get_id(),
				'exp'     => $expires,
				'sig'     => Tadrik_Payment_Recovery_Token::make( Tadrik_Payment_Recovery_Store::secret(), $action, $order->get_id(), $order->get_order_key(), $expires ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Handle a click on a reminder link.
	 */
	public function handle() {
		// Signed links: the signature, not a nonce, is what makes them safe (they arrive by email).
		// phpcs:disable WordPress.Security.NonceVerification
		if ( ! isset( $_GET[ self::ARG ] ) ) {
			return;
		}
		nocache_headers();

		$action   = sanitize_key( wp_unslash( $_GET[ self::ARG ] ) );
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		$expires  = isset( $_GET['exp'] ) ? absint( $_GET['exp'] ) : 0;
		$sig      = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : '';
		// phpcs:enable

		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! in_array( $action, array( 'pay', 'cancel' ), true ) || ! $order instanceof WC_Order
			|| ! Tadrik_Payment_Recovery_Token::check( Tadrik_Payment_Recovery_Store::secret(), $action, $order->get_id(), $order->get_order_key(), $expires, $sig, time() ) ) {
			self::page(
				__( 'This link has expired', 'tadrik-safe-updates' ),
				__( 'This payment link is no longer valid. Please contact us if you still want your order.', 'tadrik-safe-updates' ),
				403
			);
		}

		if ( 'cancel' === $action ) {
			$this->cancel( $order );
		}
		$this->pay( $order );
	}

	/**
	 * Pay link: check the order can still be paid, count the click, go to the order-pay page.
	 *
	 * @param WC_Order $order Order.
	 */
	private function pay( WC_Order $order ) {
		if ( ! $order->needs_payment() ) {
			if ( $order->is_paid() || $order->has_status( array( 'on-hold' ) ) ) {
				self::page( __( 'Already done', 'tadrik-safe-updates' ), __( 'This order has already been paid or is being processed. Thank you.', 'tadrik-safe-updates' ) );
			}
			self::page( __( 'This order is closed', 'tadrik-safe-updates' ), __( 'This order can no longer be paid for. Please contact us if you still want it.', 'tadrik-safe-updates' ) );
		}

		if ( $order->has_status( 'pending' ) ) {
			$short = Tadrik_Payment_Recovery_Store::short_items( $order );
			if ( $short ) {
				self::page(
					__( 'Sorry, this is sold out', 'tadrik-safe-updates' ),
					/* translators: %s: product names. */
					sprintf( __( 'Sorry, %s is no longer in stock, so this order can\'t be paid for. Please contact us.', 'tadrik-safe-updates' ), implode( ', ', $short ) )
				);
			}
		}

		if ( ! $order->get_meta( Tadrik_Payment_Recovery_Store::META_CLICKED ) ) {
			$order->update_meta_data( Tadrik_Payment_Recovery_Store::META_CLICKED, time() );
			$order->save();
			Tadrik_Payment_Recovery_Store::count( 'clicked' );
		}

		/**
		 * Runs before the customer goes to the order-pay page from a reminder (Pro applies the discount here).
		 *
		 * @param WC_Order $order Order.
		 */
		do_action( 'tadrik_payment_recovery_before_pay_redirect', $order );

		// A guest who opened the link proved they read that address: treat them as WooCommerce treats
		// the browser that placed the order, so the order-pay and thank-you pages don't ask for the email.
		if ( ! is_user_logged_in() && ! $order->get_customer_id() && WC()->session && WC()->customer ) {
			WC()->session->set_customer_session_cookie( true );
			WC()->customer->set_billing_email( $order->get_billing_email() );
			WC()->customer->save();
		}

		$expires = time() + DAY_IN_SECONDS;
		$target  = add_query_arg(
			array(
				'tpr'     => Tadrik_Payment_Recovery_Token::make( Tadrik_Payment_Recovery_Store::secret(), 'verify', $order->get_id(), $order->get_order_key(), $expires ),
				'tpr_exp' => $expires,
			),
			$order->get_checkout_payment_url()
		);
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Cancel link: GET shows the question, POST cancels.
	 *
	 * @param WC_Order $order Order.
	 */
	private function cancel( WC_Order $order ) {
		$name = $order->get_order_number();
		if ( ! $order->has_status( Tadrik_Payment_Recovery_Rules::UNPAID ) ) {
			self::page( __( 'This order is closed', 'tadrik-safe-updates' ), __( 'This order has already been paid, cancelled or closed, so there is nothing to cancel.', 'tadrik-safe-updates' ) );
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		// The signed link was checked above; the form posts back to the same signed URL.
		if ( 'POST' === $method && isset( $_POST['tadrik_pr_confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$order->update_meta_data( Tadrik_Payment_Recovery_Store::META_STOPPED, time() );
			$order->update_status( 'cancelled', __( 'Cancelled by the customer from the payment reminder (Tadrik Payment Recovery).', 'tadrik-safe-updates' ) );
			self::page(
				__( 'Your order is cancelled', 'tadrik-safe-updates' ),
				/* translators: %s: order number. */
				sprintf( __( 'Order #%s is cancelled. You won\'t get any more emails about it.', 'tadrik-safe-updates' ), $name )
			);
		}

		$pay  = self::url( $order, 'pay' );
		$body = '<p>' . esc_html(
			sprintf(
				/* translators: 1: order number, 2: order total. */
				__( 'Do you want to cancel order #%1$s (%2$s)? You won\'t get any more emails about it.', 'tadrik-safe-updates' ),
				$name,
				Tadrik_Payment_Recovery_Store::money( $order->get_total(), $order->get_currency() )
			)
		) . '</p>';
		$body .= '<form method="post"><input type="hidden" name="tadrik_pr_confirm" value="1">';
		$body .= '<p><button type="submit" class="button">' . esc_html__( 'Yes, cancel my order', 'tadrik-safe-updates' ) . '</button></p></form>';
		$body .= '<p><a href="' . esc_url( $pay ) . '">' . esc_html__( 'No, I want to pay for it', 'tadrik-safe-updates' ) . '</a></p>';
		self::page( __( 'Cancel your order?', 'tadrik-safe-updates' ), $body, 200, true );
	}

	/**
	 * Skip WooCommerce's "confirm your email" step on the order-pay page when the visitor came from a reminder.
	 *
	 * @param bool     $required Whether WooCommerce wants the email first.
	 * @param WC_Order $order    Order.
	 * @param string   $context  order-pay | order-received.
	 * @return bool
	 */
	public function verified_by_link( $required, $order = null, $context = '' ) {
		if ( ! $required || 'order-pay' !== $context || ! $order instanceof WC_Order ) {
			return $required;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a signed link, see handle().
		$sig     = isset( $_GET['tpr'] ) ? sanitize_text_field( wp_unslash( $_GET['tpr'] ) ) : '';
		$expires = isset( $_GET['tpr_exp'] ) ? absint( $_GET['tpr_exp'] ) : 0;
		// phpcs:enable
		if ( '' !== $sig && Tadrik_Payment_Recovery_Token::check( Tadrik_Payment_Recovery_Store::secret(), 'verify', $order->get_id(), $order->get_order_key(), $expires, $sig, time() ) ) {
			return false;
		}
		return $required;
	}

	/**
	 * A small page with the store's name, then stop.
	 *
	 * @param string $title   Title.
	 * @param string $message Plain text, or HTML when $is_html.
	 * @param int    $status  HTTP status.
	 * @param bool   $is_html Whether $message is already HTML.
	 */
	private static function page( $title, $message, $status = 200, $is_html = false ) {
		$body  = '<h1>' . esc_html( $title ) . '</h1>';
		$body .= $is_html ? wp_kses( $message, self::allowed_html() ) : '<p>' . esc_html( $message ) . '</p>';
		$body .= '<p><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( get_bloginfo( 'name' ) ) . '</a></p>';
		wp_die( wp_kses( $body, self::allowed_html() ), esc_html( $title ), array( 'response' => (int) $status ) );
	}

	/**
	 * Tags the small pages use.
	 *
	 * @return array
	 */
	private static function allowed_html() {
		return array(
			'h1'     => array(),
			'p'      => array(),
			'a'      => array( 'href' => true ),
			'form'   => array( 'method' => true ),
			'input'  => array(
				'type'  => true,
				'name'  => true,
				'value' => true,
			),
			'button' => array(
				'type'  => true,
				'class' => true,
			),
		);
	}
}
