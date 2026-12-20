<?php
/**
 * The 15-minute scan that sends the reminders, the filter that keeps reminded orders payable,
 * the recovered count, and the stock check before a kept order is paid.
 *
 * @package Tadrik_Payment_Recovery
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scanner.
 */
final class Tadrik_Payment_Recovery_Scanner {

	const HOOK       = 'tadrik_payment_recovery_scan';
	const LOCK       = 'tadrik_payment_recovery_lock';
	const LOCK_TTL   = 600;
	const BATCH      = 200;
	const MAX_ERRORS = 3;

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'keep_open' ), 20, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'status_changed' ), 10, 4 );
		add_action( 'woocommerce_before_pay_action', array( $this, 'check_stock_before_pay' ) );
		add_action( 'woocommerce_subscription_renewal_payment_failed', array( $this, 'on_subscription_renewal_failed' ), 10, 2 );
		add_action( 'tadrik_payment_recovery_failed_renewal', array( $this, 'handle_failed_renewal' ), 10, 2 );
	}

	/**
	 * Put the scan back on the schedule if something removed it.
	 */
	public function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'tadrik_payment_recovery_15min', self::HOOK );
		}
	}

	/**
	 * Look at recent unpaid orders and send the reminders that are due.
	 *
	 * @param int|string|null $now Current time (tests). WP-Cron passes '' here.
	 * @return array Counts by action, for logs and tests.
	 */
	public function run( $now = null ) {
		$now    = is_numeric( $now ) && (int) $now > 0 ? (int) $now : time();
		$counts = array(
			'send'   => 0,
			'sent'   => 0,
			'failed' => 0,
			'wait'   => 0,
			'skip'   => 0,
			'done'   => 0,
		);
		if ( ! $this->lock( $now ) ) {
			return $counts;
		}
		try {
			$settings = Tadrik_Payment_Recovery_Store::settings();
			if ( empty( $settings['enabled'] ) ) {
				return $counts;
			}
			$since  = max( Tadrik_Payment_Recovery_Store::activated(), $now - Tadrik_Payment_Recovery_Rules::MAX_AGE );
			$orders = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => Tadrik_Payment_Recovery_Rules::UNPAID,
					'date_created' => '>=' . $since,
					'limit'        => self::BATCH,
					'orderby'      => 'date',
					'order'        => 'ASC',
				)
			);
			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order ) {
					continue;
				}
				$result = $this->process( $order, $settings, $now );
				++$counts[ $result ];
			}
		} finally {
			$this->unlock();
		}
		return $counts;
	}

	/**
	 * WooCommerce Subscriptions hook adapter for failed renewal payments.
	 *
	 * The native hook passes the subscription and the last renewal order but no payment event id, so the
	 * adapter derives the failed-renewal event id from that subscription + order pair: the same failed
	 * renewal always maps to the same id, which is what a replayed hook has to dedup on.
	 *
	 * @param object        $subscription Subscription object.
	 * @param WC_Order|null $order        Last renewal order.
	 * @return string sent | failed | wait | skip | done.
	 */
	public function on_subscription_renewal_failed( $subscription, $order = null ) {
		$order_id = 0;
		if ( $order instanceof WC_Order ) {
			$order_id = $order->get_id();
		} elseif ( is_numeric( $order ) ) {
			$order_id = (int) $order;
		} elseif ( is_object( $subscription ) && method_exists( $subscription, 'get_last_order' ) ) {
			$order_id = (int) $subscription->get_last_order( 'ids' );
		}
		if ( $order_id <= 0 ) {
			return 'skip';
		}
		return $this->handle_failed_renewal( $order_id, $this->renewal_event_id( $subscription, $order_id ) );
	}

	/**
	 * The event id of one failed renewal: subscription and order when the subscription is known.
	 *
	 * @param object|null $subscription Subscription object, when the caller has it.
	 * @param int         $order_id        The renewal order that failed.
	 * @return string Event id, stable for the same failed renewal.
	 */
	private function renewal_event_id( $subscription, $order_id ) {
		$subscription_id = 0;
		if ( is_object( $subscription ) && method_exists( $subscription, 'get_id' ) ) {
			$subscription_id = (int) $subscription->get_id();
		}
		if ( $subscription_id > 0 ) {
			return 'sub:' . $subscription_id . ':' . (int) $order_id;
		}
		return 'order:' . (int) $order_id;
	}

	/**
	 * Handle a failed-renewal event once per event_id and order caps.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $event_id Optional external/webhook event id for deduplication.
	 * @param int|null $now      Current time (tests).
	 * @return string sent | failed | wait | skip | done.
	 */
	public function handle_failed_renewal( $order_id, $event_id = '', $now = null ) {
		$now      = is_numeric( $now ) && (int) $now > 0 ? (int) $now : time();
		$event_id = is_string( $event_id ) || is_numeric( $event_id ) ? substr( trim( (string) $event_id ), 0, 128 ) : '';
		$order    = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order ) {
			return 'skip';
		}
		if ( '' === $event_id ) {
			// No provider event id: key the failed-renewal sequence on the stable renewal order identity.
			$event_id = Tadrik_Payment_Recovery_Rules::renewal_key( Tadrik_Payment_Recovery_Store::facts( $order ) );
		}
		if ( (int) $order->get_meta( Tadrik_Payment_Recovery_Store::META_ERRORS ) >= self::MAX_ERRORS ) {
			return 'skip';
		}
		$settings  = Tadrik_Payment_Recovery_Store::settings();
		$max_steps = Tadrik_Payment_Recovery_Store::max_steps();
		$decision  = Tadrik_Payment_Recovery_Rules::decide_renewal_event(
			Tadrik_Payment_Recovery_Store::facts( $order ),
			$settings,
			$now,
			$max_steps,
			$event_id,
			Tadrik_Payment_Recovery_Store::events( $order )
		);
		if ( 'send' !== $decision['action'] ) {
			return $decision['action'];
		}
		if ( ! $this->lock( $now ) ) {
			return 'wait';
		}
		try {
			$fresh = wc_get_order( $order->get_id() );
			if ( ! $fresh instanceof WC_Order ) {
				return 'skip';
			}
			$recheck = Tadrik_Payment_Recovery_Rules::decide_renewal_event(
				Tadrik_Payment_Recovery_Store::facts( $fresh ),
				$settings,
				$now,
				$max_steps,
				$event_id,
				Tadrik_Payment_Recovery_Store::events( $fresh )
			);
			if ( 'send' !== $recheck['action'] ) {
				return $recheck['action'];
			}
			return $this->send_step( $fresh, $settings, $now, (int) $recheck['step'], $event_id );
		} finally {
			$this->unlock();
		}
	}

	/**
	 * Decide for one order and send when due.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $settings Sanitized settings.
	 * @param int      $now      Current time.
	 * @return string sent | failed | wait | skip | done.
	 */
	private function process( WC_Order $order, array $settings, $now ) {
		if ( (int) $order->get_meta( Tadrik_Payment_Recovery_Store::META_ERRORS ) >= self::MAX_ERRORS ) {
			return 'skip';
		}
		$decision = Tadrik_Payment_Recovery_Rules::decide( Tadrik_Payment_Recovery_Store::facts( $order ), $settings, $now, Tadrik_Payment_Recovery_Store::max_steps() );
		if ( 'send' !== $decision['action'] ) {
			return $decision['action'];
		}

		// Read the order again right before sending: another run may have sent this step already.
		$order = wc_get_order( $order->get_id() );
		if ( ! $order instanceof WC_Order || count( Tadrik_Payment_Recovery_Store::sent( $order ) ) >= $decision['step'] ) {
			return 'skip';
		}

		return $this->send_step( $order, $settings, $now, (int) $decision['step'] );
	}

	/**
	 * Send one reminder step, claim it, record metadata/event_id, and update the ledger.
	 *
	 * The claim is written before the send and kept or rolled back by the send's result, so an interruption
	 * between sending and saving replays as a duplicate event or a taken step instead of sending twice.
	 *
	 * @param WC_Order $order    Fresh order instance.
	 * @param array    $settings Sanitized settings.
	 * @param int      $now      Current time.
	 * @param int      $step     Reminder step (1..3).
	 * @param string   $event_id Optional event id to record on send.
	 * @return string sent | failed.
	 */
	private function send_step( WC_Order $order, array $settings, $now, $step, $event_id = '' ) {
		$events = Tadrik_Payment_Recovery_Store::events( $order );
		if ( '' !== $event_id ) {
			// Claim the event before the send, so a replay after an interruption cannot send again.
			$order->update_meta_data( Tadrik_Payment_Recovery_Store::META_EVENTS, Tadrik_Payment_Recovery_Rules::record_event( $events, $event_id ) );
			$order->save();
		}

		$prev_sent = Tadrik_Payment_Recovery_Store::sent( $order );
		$sent       = $prev_sent;
		$sent[]     = $now; // Claim the step before the send; roll back when the send does not go out.
		$order->update_meta_data( Tadrik_Payment_Recovery_Store::META_SENT, $sent );
		$order->save();

		if ( Tadrik_Payment_Recovery_Mailer::send_reminder( $order, $step, $settings ) ) {
			if ( 1 === count( $sent ) ) {
				// Pending (not finished) or failed (declined) when the first reminder went: the breakdown needs it after payment.
				$order->update_meta_data( Tadrik_Payment_Recovery_Store::META_KIND, $order->get_status() );
			}
			$order->add_order_note(
				sprintf(
					/* translators: 1: reminder number, 2: email address. */
					__( 'Payment reminder %1$d sent to %2$s (Tadrik Payment Recovery).', 'tadrik-safe-updates' ),
					$step,
					$order->get_billing_email()
				)
			);
			$order->save();
			Tadrik_Payment_Recovery_Store::count( 'sent' );

			/**
			 * Runs after a reminder was sent.
			 *
			 * @param WC_Order $order Order.
			 * @param int      $step  Reminder number.
			 */
			do_action( 'tadrik_payment_recovery_sent', $order, $step );
			return 'sent';
		}

		// The send did not go out: give the claimed event and step back, so a later attempt can take them.
		if ( '' !== $event_id ) {
			$order->update_meta_data( Tadrik_Payment_Recovery_Store::META_EVENTS, $events );
			$order->save();
		}
		$order->update_meta_data( Tadrik_Payment_Recovery_Store::META_SENT, $prev_sent );
		$order->save();
		$errors = (int) $order->get_meta( Tadrik_Payment_Recovery_Store::META_ERRORS ) + 1;
		$order->update_meta_data( Tadrik_Payment_Recovery_Store::META_ERRORS, $errors );
		if ( self::MAX_ERRORS === $errors ) {
			$order->add_order_note( __( 'The payment reminder could not be sent (the site\'s email did not accept it). Tadrik Payment Recovery stopped trying for this order.', 'tadrik-safe-updates' ) );
		}
		$order->save();
		return 'failed';
	}

	/**
	 * WooCommerce wants to cancel an unpaid order: keep it payable while it is in its reminder window.
	 *
	 * @param bool     $cancel Whether WooCommerce will cancel it.
	 * @param WC_Order $order  Order.
	 * @return bool
	 */
	public function keep_open( $cancel, $order = null ) {
		if ( ! $cancel || ! $order instanceof WC_Order ) {
			return $cancel;
		}
		$settings = Tadrik_Payment_Recovery_Store::settings();
		$facts    = Tadrik_Payment_Recovery_Store::facts( $order );
		$steps    = Tadrik_Payment_Recovery_Store::max_steps();
		if ( ! Tadrik_Payment_Recovery_Rules::keep_open( $facts, $settings, time(), $steps ) ) {
			return $cancel;
		}
		if ( ! $order->get_meta( Tadrik_Payment_Recovery_Store::META_KEPT ) ) {
			$until = Tadrik_Payment_Recovery_Rules::keep_until( $facts, $settings, $steps );
			$order->update_meta_data( Tadrik_Payment_Recovery_Store::META_KEPT, $until );
			$order->add_order_note(
				sprintf(
					/* translators: %s: date and time. */
					__( 'Kept open for payment until %s instead of being cancelled now (Tadrik Payment Recovery).', 'tadrik-safe-updates' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $until )
				)
			);
			$order->save();
		}
		return false;
	}

	/**
	 * An order reached a paid status after a reminder: count it as recovered, once.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Old status.
	 * @param string   $to       New status.
	 * @param WC_Order $order    Order.
	 */
	public function status_changed( $order_id, $from, $to, $order = null ) {
		if ( ! in_array( $to, wc_get_is_paid_statuses(), true ) ) {
			return;
		}
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order || ! Tadrik_Payment_Recovery_Store::sent( $order ) || $order->get_meta( Tadrik_Payment_Recovery_Store::META_RECOVERED ) ) {
			return;
		}
		$now = time();
		$order->update_meta_data( Tadrik_Payment_Recovery_Store::META_RECOVERED, $now );
		if ( ! $order->get_meta( Tadrik_Payment_Recovery_Store::META_STOPPED ) ) {
			$order->update_meta_data( Tadrik_Payment_Recovery_Store::META_STOPPED, $now );
		}
		$order->add_order_note( __( 'Paid after a payment reminder: recovered by Tadrik Payment Recovery.', 'tadrik-safe-updates' ) );
		$order->save();
		Tadrik_Payment_Recovery_Store::count( 'recovered', $order->get_currency(), (float) $order->get_total() );

		/**
		 * Runs when an order is counted as recovered.
		 *
		 * @param WC_Order $order Order.
		 */
		do_action( 'tadrik_payment_recovery_recovered', $order );
	}

	/**
	 * A pending order kept past its stock hold: check stock again before taking the payment.
	 *
	 * @param WC_Order $order Order.
	 */
	public function check_stock_before_pay( $order ) {
		if ( ! $order instanceof WC_Order || ! $order->has_status( 'pending' ) || ! Tadrik_Payment_Recovery_Store::sent( $order ) ) {
			return;
		}
		$short = Tadrik_Payment_Recovery_Store::short_items( $order );
		if ( $short ) {
			wc_add_notice(
				/* translators: %s: product names. */
				sprintf( __( 'Sorry, %s is no longer in stock, so this order can\'t be paid for. Please contact us.', 'tadrik-safe-updates' ), implode( ', ', $short ) ),
				'error'
			);
		}
	}

	/**
	 * Take the run lock. A lock older than LOCK_TTL is stale (a run that died) and is taken over.
	 *
	 * @param int $now Current time.
	 * @return bool
	 */
	private function lock( $now ) {
		if ( add_option( self::LOCK, $now, '', false ) ) {
			return true;
		}
		$held = (int) get_option( self::LOCK, 0 );
		if ( $held > 0 && $now - $held < self::LOCK_TTL ) {
			return false;
		}
		update_option( self::LOCK, $now, false );
		return true;
	}

	/**
	 * Release the run lock.
	 */
	private function unlock() {
		delete_option( self::LOCK );
	}
}
