<?php
/**
 * Reads and writes what the plugin knows about an order, and its options.
 * The only place that turns a WC_Order into the engine's plain arrays.
 *
 * @package Tadrik_Payment_Recovery
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order facts, meta and options.
 */
final class Tadrik_Payment_Recovery_Store {

	const SETTINGS  = 'tadrik_payment_recovery_settings';
	const STATS     = 'tadrik_payment_recovery_stats';
	const ACTIVATED = 'tadrik_payment_recovery_activated';
	const SECRET    = 'tadrik_payment_recovery_secret';

	const META_SENT      = '_tadrik_pr_sent';
	const META_STOPPED   = '_tadrik_pr_stopped';
	const META_CLICKED   = '_tadrik_pr_clicked';
	const META_RECOVERED = '_tadrik_pr_recovered';
	const META_KEPT      = '_tadrik_pr_kept';
	const META_ERRORS    = '_tadrik_pr_errors';
	const META_COUPON    = '_tadrik_pr_coupon';
	const META_KIND      = '_tadrik_pr_kind';
	const META_EVENTS    = '_tadrik_pr_events';

	const PAID_OR_HELD = array( 'processing', 'completed', 'on-hold' );

	/**
	 * Saved settings, cleaned.
	 *
	 * @return array
	 */
	public static function settings() {
		return Tadrik_Payment_Recovery_Settings::sanitize( get_option( self::SETTINGS, array() ) );
	}

	/**
	 * Reminders this build allows: 1 in the free plugin; Pro raises it.
	 *
	 * @return int
	 */
	public static function max_steps() {
		return max( 1, min( 3, (int) apply_filters( 'tadrik_payment_recovery_max_steps', 1 ) ) );
	}

	/**
	 * When the plugin was activated. Set now if it never was (activated another way, e.g. a must-use copy).
	 *
	 * @return int
	 */
	public static function activated() {
		$at = (int) get_option( self::ACTIVATED, 0 );
		if ( $at <= 0 ) {
			$at = time();
			update_option( self::ACTIVATED, $at, false );
		}
		return $at;
	}

	/**
	 * The secret the email links are signed with.
	 *
	 * @return string
	 */
	public static function secret() {
		$secret = (string) get_option( self::SECRET, '' );
		if ( '' === $secret ) {
			$secret = wp_generate_password( 64, true, true );
			update_option( self::SECRET, $secret, false );
		}
		return $secret;
	}

	/**
	 * The engine's facts for one order.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function facts( WC_Order $order ) {
		$created  = $order->get_date_created();
		$modified = $order->get_date_modified();
		$created  = $created ? $created->getTimestamp() : 0;
		$status   = $order->get_status();

		$facts = array(
			'id'             => $order->get_id(),
			'status'         => $status,
			'created_via'    => (string) $order->get_created_via(),
			'payment_method' => (string) $order->get_payment_method(),
			'total'          => (float) $order->get_total(),
			'email'          => (string) $order->get_billing_email(),
			'created'        => $created,
			'modified'       => $modified ? $modified->getTimestamp() : $created,
			'is_renewal'     => self::is_renewal( $order ),
			'transaction_id' => (string) $order->get_transaction_id(),
			'sent'           => self::sent( $order ),
			'stopped'        => (bool) $order->get_meta( self::META_STOPPED ),
			'paid_reorder'   => false,
			'newer_unpaid'   => false,
			'stock_ok'       => true,
			'activated'      => self::activated(),
		);

		// The queries only matter for an unpaid order with an address to write to.
		if ( in_array( $status, Tadrik_Payment_Recovery_Rules::UNPAID, true ) && '' !== $facts['email'] ) {
			$facts['paid_reorder'] = self::has_later_order( $order, self::PAID_OR_HELD );
			$facts['newer_unpaid'] = self::has_later_order( $order, Tadrik_Payment_Recovery_Rules::UNPAID );
			$facts['stock_ok']     = array() === self::short_items( $order );
		}

		/**
		 * Filters the facts the reminder rules see for one order.
		 *
		 * @param array    $facts Facts (see SPEC.md).
		 * @param WC_Order $order Order.
		 */
		return (array) apply_filters( 'tadrik_payment_recovery_facts', $facts, $order );
	}

	/**
	 * Times of the reminders sent for an order, oldest first.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function sent( WC_Order $order ) {
		$sent = $order->get_meta( self::META_SENT );
		$sent = is_array( $sent ) ? array_values( array_map( 'intval', $sent ) ) : array();
		sort( $sent );
		return $sent;
	}

	/**
	 * Processed failed-renewal event ids for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function events( WC_Order $order ) {
		$events = $order->get_meta( self::META_EVENTS );
		return is_array( $events ) ? Tadrik_Payment_Recovery_Rules::record_event( $events, '' ) : array();
	}

	/**
	 * A subscription renewal (WooCommerce Subscriptions retries those itself unless opt-in is enabled).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_renewal( WC_Order $order ) {
		if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
			return true;
		}
		return '' !== (string) $order->get_meta( '_subscription_renewal' )
			|| in_array( (string) $order->get_created_via(), Tadrik_Payment_Recovery_Rules::RENEWAL_VIA, true );
	}

	/**
	 * Whether the same email placed another order after this one, in one of the statuses.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $statuses Statuses.
	 * @return bool
	 */
	private static function has_later_order( WC_Order $order, array $statuses ) {
		$created = $order->get_date_created();
		if ( ! $created ) {
			return false;
		}
		$ids = wc_get_orders(
			array(
				'type'          => 'shop_order',
				'billing_email' => $order->get_billing_email(),
				'status'        => $statuses,
				'date_created'  => '>=' . $created->getTimestamp(),
				'limit'         => 6,
				'return'        => 'ids',
			)
		);
		// The order itself can be in the list; it is never later than itself. Same second: a higher id is later.
		foreach ( (array) $ids as $id ) {
			if ( (int) $id > $order->get_id() ) {
				return true;
			}
			$other = wc_get_order( $id );
			if ( $other && $other->get_date_created() && $other->get_date_created()->getTimestamp() > $created->getTimestamp() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Names of the order's items that can't be supplied now.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function short_items( WC_Order $order ) {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! is_callable( array( $item, 'get_product' ) ) ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product ) {
				continue;
			}
			$lines[] = array(
				'stock_id'   => (int) $product->get_stock_managed_by_id(),
				'name'       => $product->get_name(),
				'qty'        => (float) $item->get_quantity(),
				'in_stock'   => $product->is_in_stock(),
				'manage'     => $product->managing_stock(),
				'backorders' => $product->backorders_allowed(),
				'stock'      => $product->get_stock_quantity(),
				'held'       => function_exists( 'wc_get_held_stock_quantity' ) ? (float) wc_get_held_stock_quantity( $product, $order->get_id() ) : 0,
			);
		}
		return Tadrik_Payment_Recovery_Stock::short( $lines );
	}

	/**
	 * Count an event in the monthly ledger.
	 *
	 * @param string $kind     sent | clicked | recovered.
	 * @param string $currency Currency (recovered).
	 * @param float  $amount   Amount (recovered).
	 */
	public static function count( $kind, $currency = '', $amount = 0 ) {
		$ledger = get_option( self::STATS, array() );
		$ledger = Tadrik_Payment_Recovery_Stats::add( is_array( $ledger ) ? $ledger : array(), $kind, self::month(), $currency, $amount );
		update_option( self::STATS, $ledger, false );
	}

	/**
	 * One month of the ledger.
	 *
	 * @param string|null $month YYYY-MM, null for this month.
	 * @return array
	 */
	public static function month_stats( $month = null ) {
		$ledger = get_option( self::STATS, array() );
		return Tadrik_Payment_Recovery_Stats::month( is_array( $ledger ) ? $ledger : array(), null === $month ? self::month() : $month );
	}

	/**
	 * Orders recovered since the plugin was installed.
	 *
	 * @return int
	 */
	public static function recovered_total() {
		$ledger = get_option( self::STATS, array() );
		$total  = 0;
		foreach ( is_array( $ledger ) ? $ledger : array() as $row ) {
			$total += isset( $row['recovered'] ) ? (int) $row['recovered'] : 0;
		}
		return $total;
	}

	/**
	 * This month (or the month of a time) in store time.
	 *
	 * @param int|null $ts Unix time, null for now.
	 * @return string YYYY-MM.
	 */
	public static function month( $ts = null ) {
		return Tadrik_Payment_Recovery_Stats::month_key( null === $ts ? time() : (int) $ts, (int) wc_timezone_offset() );
	}

	/**
	 * Money as plain text in the order's currency (no HTML, no entities).
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function money( $amount, $currency ) {
		$html = wc_price( (float) $amount, array( 'currency' => (string) $currency ) );
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
	}
}
