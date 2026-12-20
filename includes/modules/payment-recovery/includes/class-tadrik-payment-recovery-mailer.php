<?php
/**
 * Builds the reminder from the engine and sends it in the store's WooCommerce email look.
 *
 * @package Tadrik_Payment_Recovery
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reminder email.
 */
final class Tadrik_Payment_Recovery_Mailer {

	/**
	 * The default texts, translated. Placeholders: {first_name}, {site_title}, {order_number}, {order_total}.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'subject_pending' => __( 'Your order at {site_title} is waiting for payment', 'tadrik-safe-updates' ),
			'subject_failed'  => __( 'Your payment didn\'t go through, but your order is saved', 'tadrik-safe-updates' ),
			'subject_later'   => __( 'Your order at {site_title} is still waiting for you', 'tadrik-safe-updates' ),
			'heading_pending' => __( 'Your order is waiting for payment', 'tadrik-safe-updates' ),
			'heading_failed'  => __( 'Your payment didn\'t go through', 'tadrik-safe-updates' ),
			'intro_pending'   => __( "Hi {first_name},\n\nYou placed order #{order_number} at {site_title}, but the payment wasn't finished. Your order is saved, so you can complete it in one click.", 'tadrik-safe-updates' ),
			'intro_failed'    => __( "Hi {first_name},\n\nThe payment for order #{order_number} at {site_title} didn't go through. That often happens because of a bank check or a card limit. Your order is saved, so you can try again in one click, with the same card or another way to pay.", 'tadrik-safe-updates' ),
		);
	}

	/**
	 * Send reminder number $step for an order.
	 *
	 * @param WC_Order $order    Order.
	 * @param int      $step     1..3.
	 * @param array    $settings Sanitized settings.
	 * @return bool Whether wp_mail accepted it.
	 */
	public static function send_reminder( WC_Order $order, $step, array $settings ) {
		$mail = self::build( self::data( $order, $step, $settings ) );
		return self::send( $order->get_billing_email(), $mail );
	}

	/**
	 * Send a sample reminder (made-up order, links to the shop) to check how it looks.
	 *
	 * @param string $to       Address.
	 * @param array  $settings Sanitized settings.
	 * @param string $kind     pending | failed.
	 * @return bool
	 */
	public static function send_test( $to, array $settings, $kind = 'pending' ) {
		$texts    = self::texts( $settings, 'failed' === $kind ? 'failed' : 'pending', 1 );
		$currency = get_woocommerce_currency();
		$shop     = wc_get_page_permalink( 'shop' );
		$data     = array_merge(
			$texts,
			array(
				'first_name'   => __( 'Ann', 'tadrik-safe-updates' ),
				'site_title'   => self::site_title(),
				'order_number' => '1234',
				'order_total'  => Tadrik_Payment_Recovery_Store::money( 49, $currency ),
				'items'        => array(
					array(
						'name'  => __( 'Sample product', 'tadrik-safe-updates' ),
						'qty'   => 2,
						'total' => Tadrik_Payment_Recovery_Store::money( 49, $currency ),
					),
				),
				'pay_url'      => $shop,
				'cancel_url'   => $shop,
			)
		);
		$mail            = self::build( $data );
		$mail['subject'] = '[' . __( 'Test', 'tadrik-safe-updates' ) . '] ' . $mail['subject'];
		return self::send( $to, $mail );
	}

	/**
	 * Everything the engine needs for one order's reminder.
	 *
	 * @param WC_Order $order    Order.
	 * @param int      $step     1..3.
	 * @param array    $settings Sanitized settings.
	 * @return array
	 */
	public static function data( WC_Order $order, $step, array $settings ) {
		$kind     = 'failed' === $order->get_status() ? 'failed' : 'pending';
		$currency = $order->get_currency();
		$incl_tax = 'incl' === get_option( 'woocommerce_tax_display_cart' );

		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'name'  => $item->get_name(),
				'qty'   => (int) $item->get_quantity(),
				'total' => Tadrik_Payment_Recovery_Store::money( $order->get_line_subtotal( $item, $incl_tax ), $currency ),
			);
		}

		$data = array_merge(
			self::texts( $settings, $kind, $step ),
			array(
				'kind'         => $kind,
				'step'         => (int) $step,
				'first_name'   => $order->get_billing_first_name(),
				'site_title'   => self::site_title(),
				'order_number' => $order->get_order_number(),
				'order_total'  => Tadrik_Payment_Recovery_Store::money( $order->get_total(), $currency ),
				'items'        => $items,
				'pay_url'      => Tadrik_Payment_Recovery_Links::url( $order, 'pay' ),
				'cancel_url'   => Tadrik_Payment_Recovery_Links::url( $order, 'cancel' ),
			)
		);

		/**
		 * Filters the reminder before it is built (Pro adds other payment methods and the discount).
		 *
		 * @param array    $data     Email data (see SPEC.md).
		 * @param WC_Order $order    Order.
		 * @param int      $step     Reminder number.
		 * @param array    $settings Settings.
		 */
		return (array) apply_filters( 'tadrik_payment_recovery_email_data', $data, $order, (int) $step, $settings );
	}

	/**
	 * Subject, heading, intro and labels for a kind of order and step.
	 *
	 * @param array  $settings Sanitized settings.
	 * @param string $kind     pending | failed.
	 * @param int    $step     1..3.
	 * @return array
	 */
	private static function texts( array $settings, $kind, $step ) {
		$defaults = self::defaults();
		$subject  = '' !== $settings[ 'subject_' . $kind ] ? $settings[ 'subject_' . $kind ] : ( $step > 1 ? $defaults['subject_later'] : $defaults[ 'subject_' . $kind ] );
		$base     = get_option( 'woocommerce_email_base_color', '#720eec' );
		return array(
			'subject'       => $subject,
			'heading'       => $defaults[ 'heading_' . $kind ],
			'intro'         => '' !== $settings[ 'intro_' . $kind ] ? $settings[ 'intro_' . $kind ] : $defaults[ 'intro_' . $kind ],
			'total_label'   => __( 'Total', 'tadrik-safe-updates' ),
			'button'        => __( 'Complete your payment', 'tadrik-safe-updates' ),
			'cancel_text'   => __( 'Not going ahead? Cancel this order', 'tadrik-safe-updates' ),
			'alt_text'      => '',
			'discount_text' => '',
			'color'         => is_string( $base ) ? $base : '',
			'color_text'    => function_exists( 'wc_light_or_dark' ) && is_string( $base ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $base ) ? wc_light_or_dark( $base, '#202020', '#ffffff' ) : '#ffffff',
		);
	}

	/**
	 * Run the engine.
	 *
	 * @param array $data Email data.
	 * @return array subject, heading, html, text.
	 */
	public static function build( array $data ) {
		return Tadrik_Payment_Recovery_Email::build( $data );
	}

	/**
	 * Wrap in the store's email header and footer and send through WooCommerce.
	 *
	 * @param string $to   Address.
	 * @param array  $mail Built email.
	 * @return bool
	 */
	private static function send( $to, array $mail ) {
		if ( ! is_email( $to ) || ! function_exists( 'WC' ) ) {
			return false;
		}
		$mailer = WC()->mailer();
		$body   = $mailer->wrap_message( $mail['heading'], $mail['html'] );
		return (bool) $mailer->send( $to, wp_specialchars_decode( $mail['subject'], ENT_QUOTES ), $body );
	}

	/**
	 * The store's name as WooCommerce emails show it.
	 *
	 * @return string
	 */
	private static function site_title() {
		return wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );
	}
}
