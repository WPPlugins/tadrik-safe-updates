<?php
/**
 * Which unpaid order gets a reminder, when, and how long it stays payable. Plain PHP, no WordPress.
 *
 * @package Tadrik_Payment_Recovery
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reminder rules.
 */
final class Tadrik_Payment_Recovery_Rules {

	const MAX_AGE    = 604800;
	const QUIET      = 600;
	const MIN_GAP    = 3600;
	const MAX_EVENTS = 50;

	/**
	 * Statuses a reminder is for.
	 */
	const UNPAID = array( 'pending', 'failed' );

	/**
	 * Where a customer-placed order comes from: classic checkout and the block checkout.
	 */
	const CHECKOUT = array( 'checkout', 'store-api' );

	/**
	 * Where a subscription renewal order comes from.
	 */
	const RENEWAL_VIA = array( 'subscription' );

	/**
	 * The stable identity of one failed-renewal sequence: the renewal order it happened on.
	 * Native hooks and scans that look at the same renewal resolve to the same key, so the
	 * reminder sequence is one and the same for a replayed or rescheduled run.
	 *
	 * @param array $order Order facts (see SPEC.md).
	 * @return string renewal:<order id>
	 */
	public static function renewal_key( array $order ) {
		return 'renewal:' . (string) self::get( $order, 'id', 0 );
	}

	/**
	 * What to do with one order now.
	 *
	 * @param array $order     Order facts (see SPEC.md).
	 * @param array $settings  Sanitized settings.
	 * @param int   $now       Current time.
	 * @param int   $max_steps Reminders this build allows (1 free, 3 Pro).
	 * @return array action (send|wait|skip|done), reason, step, at.
	 */
	public static function decide( array $order, array $settings, $now, $max_steps ) {
		$now   = (int) $now;
		$sent  = self::sent( $order );
		$step  = count( $sent ) + 1;
		$steps = self::steps( $settings, $max_steps );

		$early = self::check_eligibility( $order, $settings, $now, $step, $steps, $sent, false );
		if ( null !== $early ) {
			return $early;
		}

		$created = (int) self::get( $order, 'created', 0 );
		$delays  = self::delays( $settings );
		$due     = $created + $delays[ $step - 1 ] * 60;
		if ( $step > 1 ) {
			$due = max( $due, (int) end( $sent ) + self::MIN_GAP );
		}
		if ( $now < $due ) {
			return self::result( 'wait', 'not_due', $step, $due );
		}

		$modified = (int) self::get( $order, 'modified', $created );
		if ( $now - $modified < self::QUIET ) {
			return self::result( 'wait', 'customer_active', $step, $modified + self::QUIET );
		}
		if ( array_key_exists( 'stock_ok', $order ) && ! $order['stock_ok'] ) {
			return self::result( 'skip', 'out_of_stock', $step );
		}
		return self::result( 'send', 'due', $step );
	}

	/**
	 * What to do when an explicit failed-renewal event arrives.
	 *
	 * Sends step 1 immediately when eligible and not already deduplicated; enforces MIN_GAP
	 * for any follow-up step and skips duplicate event IDs.
	 *
	 * @param array  $order            Order facts.
	 * @param array  $settings         Sanitized settings.
	 * @param int    $now              Current time.
	 * @param int    $max_steps        Reminders this build allows (1 free, 3 Pro).
	 * @param string $event_id         Optional external/webhook event id for deduplication.
	 * @param array  $processed_events Previously processed event ids for this order.
	 * @return array action (send|wait|skip|done), reason, step, at.
	 */
	public static function decide_renewal_event( array $order, array $settings, $now, $max_steps, $event_id = '', array $processed_events = array() ) {
		$now   = (int) $now;
		$sent  = self::sent( $order );
		$step  = count( $sent ) + 1;
		$steps = self::steps( $settings, $max_steps );

		$event_id = is_string( $event_id ) || is_numeric( $event_id ) ? trim( (string) $event_id ) : '';
		if ( '' !== $event_id && in_array( $event_id, $processed_events, true ) ) {
			return self::result( 'skip', 'duplicate_event', $step );
		}

		$early = self::check_eligibility( $order, $settings, $now, $step, $steps, $sent, true );
		if ( null !== $early ) {
			return $early;
		}

		if ( $step > 1 ) {
			$due = (int) end( $sent ) + self::MIN_GAP;
			if ( $now < $due ) {
				return self::result( 'wait', 'min_gap', $step, $due );
			}
		}

		if ( array_key_exists( 'stock_ok', $order ) && ! $order['stock_ok'] ) {
			return self::result( 'skip', 'out_of_stock', $step );
		}
		return self::result( 'send', 'failed_renewal_event', $step );
	}

	/**
	 * Record a processed event id without duplicates, bounded to MAX_EVENTS newest items.
	 *
	 * @param array  $processed_events Existing processed event ids.
	 * @param string $event_id         Event id.
	 * @return array
	 */
	public static function record_event( array $processed_events, $event_id ) {
		$out = array();
		foreach ( $processed_events as $id ) {
			if ( is_string( $id ) || is_numeric( $id ) ) {
				$clean = trim( (string) $id );
				if ( '' !== $clean && ! in_array( $clean, $out, true ) ) {
					$out[] = $clean;
				}
			}
		}
		$event_id = is_string( $event_id ) || is_numeric( $event_id ) ? trim( (string) $event_id ) : '';
		if ( '' !== $event_id && ! in_array( $event_id, $out, true ) ) {
			$out[] = $event_id;
		}
		if ( count( $out ) > self::MAX_EVENTS ) {
			$out = array_slice( $out, -self::MAX_EVENTS );
		}
		return $out;
	}

	/**
	 * Shared eligibility checks for both scheduled scans and failed-renewal events.
	 *
	 * @param array $order            Order facts.
	 * @param array $settings         Sanitized settings.
	 * @param int   $now              Current time.
	 * @param int   $step             Next reminder step.
	 * @param int   $steps            Max allowed steps.
	 * @param array $sent             Timestamps of reminders already sent.
	 * @param bool  $require_renewal  True for failed-renewal event entry point.
	 * @return array|null Decision array if ineligible/done, null if eligible to proceed.
	 */
	private static function check_eligibility( array $order, array $settings, $now, $step, $steps, array $sent, $require_renewal ) {
		if ( empty( $settings['enabled'] ) ) {
			return self::result( 'skip', 'disabled', $step );
		}
		$status = (string) self::get( $order, 'status', '' );
		if ( ! in_array( $status, self::UNPAID, true ) ) {
			return self::result( 'done', 'not_unpaid', $step );
		}
		if ( ! empty( $order['stopped'] ) ) {
			return self::result( 'done', 'stopped', $step );
		}
		// A pending order with a transaction id was paid and its status didn't follow (e.g. a broken webhook).
		if ( 'pending' === $status && '' !== (string) self::get( $order, 'transaction_id', '' ) ) {
			return self::result( 'skip', 'has_transaction', $step );
		}

		$include_renewals = Tadrik_Payment_Recovery_Settings::include_renewals( $settings );
		$created_via      = (string) self::get( $order, 'created_via', '' );
		$is_renewal       = ! empty( $order['is_renewal'] );
		$is_sub_via       = in_array( $created_via, self::RENEWAL_VIA, true );
		$is_sub_renewal   = $is_renewal || $is_sub_via;

		if ( $require_renewal ) {
			if ( ! $include_renewals ) {
				return self::result( 'skip', 'renewal', $step );
			}
			if ( ! $is_sub_renewal ) {
				return self::result( 'skip', 'not_renewal', $step );
			}
			if ( 'failed' !== $status ) {
				return self::result( 'skip', 'not_failed_renewal', $step );
			}
		} elseif ( ! $include_renewals ) {
			if ( ! in_array( $created_via, self::CHECKOUT, true ) ) {
				return self::result( 'skip', 'not_checkout', $step );
			}
			if ( $is_renewal ) {
				return self::result( 'skip', 'renewal', $step );
			}
		} elseif ( $is_sub_renewal ) {
			if ( 'failed' !== $status ) {
				return self::result( 'skip', 'not_failed_renewal', $step );
			}
		} elseif ( ! in_array( $created_via, self::CHECKOUT, true ) ) {
			return self::result( 'skip', 'not_checkout', $step );
		}

		$gateway = (string) self::get( $order, 'payment_method', '' );
		if ( '' === $gateway ) {
			return self::result( 'skip', 'no_gateway', $step );
		}
		$excluded = isset( $settings['excluded_gateways'] ) && is_array( $settings['excluded_gateways'] ) ? $settings['excluded_gateways'] : array();
		if ( in_array( $gateway, $excluded, true ) ) {
			return self::result( 'skip', 'excluded_gateway', $step );
		}
		if ( (float) self::get( $order, 'total', 0 ) <= 0 ) {
			return self::result( 'skip', 'zero_total', $step );
		}
		if ( false === filter_var( (string) self::get( $order, 'email', '' ), FILTER_VALIDATE_EMAIL ) ) {
			return self::result( 'skip', 'no_email', $step );
		}
		$created = (int) self::get( $order, 'created', 0 );
		if ( $created < (int) self::get( $order, 'activated', 0 ) ) {
			return self::result( 'skip', 'before_activation', $step );
		}
		if ( $now - $created > self::MAX_AGE ) {
			return self::result( 'done', 'too_old', $step );
		}
		if ( ! empty( $order['paid_reorder'] ) ) {
			return self::result( 'done', 'reordered', $step );
		}
		if ( ! empty( $order['newer_unpaid'] ) ) {
			return self::result( 'skip', 'newer_order', $step );
		}
		if ( count( $sent ) >= $steps ) {
			return self::result( 'done', 'sequence_done', $step );
		}
		return null;
	}

	/**
	 * Until when the order stays payable.
	 *
	 * @param array $order     Order facts.
	 * @param array $settings  Sanitized settings.
	 * @param int   $max_steps Reminders this build allows.
	 * @return int
	 */
	public static function keep_until( array $order, array $settings, $max_steps ) {
		$steps  = self::steps( $settings, $max_steps );
		$delays = self::delays( $settings );
		$days   = isset( $settings['keep_days'] ) ? max( 1, (int) $settings['keep_days'] ) : 3;
		return (int) self::get( $order, 'created', 0 ) + max( $days * 86400, $delays[ $steps - 1 ] * 60 + 86400 );
	}

	/**
	 * Whether WooCommerce's unpaid-order cancel should leave this order alone.
	 *
	 * @param array $order     Order facts.
	 * @param array $settings  Sanitized settings.
	 * @param int   $now       Current time.
	 * @param int   $max_steps Reminders this build allows.
	 * @return bool
	 */
	public static function keep_open( array $order, array $settings, $now, $max_steps ) {
		if ( (int) $now >= self::keep_until( $order, $settings, $max_steps ) ) {
			return false;
		}
		$d = self::decide( $order, $settings, $now, $max_steps );
		return 'send' === $d['action'] || 'wait' === $d['action'] || 'sequence_done' === $d['reason'];
	}

	/**
	 * Reminders the order may get: the settings, capped by the build and by 3.
	 *
	 * @param array $settings  Sanitized settings.
	 * @param int   $max_steps Reminders this build allows.
	 * @return int
	 */
	private static function steps( array $settings, $max_steps ) {
		$steps = isset( $settings['steps'] ) ? (int) $settings['steps'] : 1;
		return max( 1, min( 3, $steps, (int) $max_steps ) );
	}

	/**
	 * The three delays in minutes.
	 *
	 * @param array $settings Sanitized settings.
	 * @return array
	 */
	private static function delays( array $settings ) {
		$delays = isset( $settings['delays'] ) && is_array( $settings['delays'] ) ? array_values( $settings['delays'] ) : array();
		$out    = array( 60, 1440, 4320 );
		foreach ( $out as $i => $default ) {
			if ( isset( $delays[ $i ] ) ) {
				$out[ $i ] = (int) $delays[ $i ];
			}
		}
		return $out;
	}

	/**
	 * Times of the reminders already sent, oldest first.
	 *
	 * @param array $order Order facts.
	 * @return array
	 */
	private static function sent( array $order ) {
		$sent = isset( $order['sent'] ) && is_array( $order['sent'] ) ? array_map( 'intval', array_values( $order['sent'] ) ) : array();
		sort( $sent );
		return $sent;
	}

	/**
	 * One fact, or a default.
	 *
	 * @param array  $order   Order facts.
	 * @param string $key     Key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	private static function get( array $order, $key, $default ) {
		return isset( $order[ $key ] ) ? $order[ $key ] : $default;
	}

	/**
	 * A decision.
	 *
	 * @param string $action send | wait | skip | done.
	 * @param string $reason Why.
	 * @param int    $step   The next reminder's number.
	 * @param int    $at     When to look again (wait only).
	 * @return array
	 */
	private static function result( $action, $reason, $step, $at = 0 ) {
		return array(
			'action' => $action,
			'reason' => $reason,
			'step'   => (int) $step,
			'at'     => (int) $at,
		);
	}
}
