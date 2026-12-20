<?php
/**
 * "No orders in N hours" email (More options > Rules; off by default). Checks once an hour with a
 * single query for the newest order. Nothing is scheduled while it is off, and nothing runs on
 * the storefront.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Quiet-store alert.
 */
final class Tadrik_Safe_Updates_Quiet {

	const CRON = 'tadrik_safe_updates_quiet';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( self::CRON, array( $this, 'check' ) );
		add_action( 'tadrik_safe_updates_more_options', array( $this, 'render' ), 5 );
		add_filter( 'tadrik_safe_updates_save_settings', array( $this, 'save' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'keep_scheduled' ) );
	}

	/**
	 * Chosen hours; 0 is off.
	 *
	 * @return int
	 */
	private static function hours() {
		$settings = Tadrik_Safe_Updates_Settings::get();
		return isset( $settings['no_orders_hours'] ) ? Tadrik_Safe_Updates_Silence::hours( $settings['no_orders_hours'] ) : 0;
	}

	/**
	 * Put the hourly check back after the plugin was deactivated and activated again.
	 */
	public function keep_scheduled() {
		if ( self::hours() > 0 && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON );
		}
	}

	/**
	 * Save the field, and start or stop the hourly check.
	 *
	 * @param array $settings Settings about to be saved.
	 * @param array $input    Raw form input.
	 * @return array
	 */
	public function save( $settings, $input ) {
		$hours                       = Tadrik_Safe_Updates_Silence::hours( isset( $input['no_orders_hours'] ) ? $input['no_orders_hours'] : 0 );
		$settings['no_orders_hours'] = $hours;

		if ( 0 === $hours ) {
			wp_clear_scheduled_hook( self::CRON );
			Tadrik_Safe_Updates_Settings::set_state( 'quiet_watching', null );
			Tadrik_Safe_Updates_Settings::set_state( 'quiet_alerted', null );
			return $settings;
		}
		$state = Tadrik_Safe_Updates_Settings::state();
		if ( empty( $state['quiet_watching'] ) ) {
			Tadrik_Safe_Updates_Settings::set_state( 'quiet_watching', time() );
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON );
		}
		return $settings;
	}

	/**
	 * The hourly check.
	 */
	public function check() {
		$hours = self::hours();
		if ( 0 === $hours || ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$state    = Tadrik_Safe_Updates_Settings::state();
		$watching = isset( $state['quiet_watching'] ) ? (int) $state['quiet_watching'] : 0;
		if ( 0 === $watching ) {
			Tadrik_Safe_Updates_Settings::set_state( 'quiet_watching', time() );
			return;
		}
		$last  = self::last_order_time();
		$since = Tadrik_Safe_Updates_Silence::since( $last, $watching );
		if ( ! Tadrik_Safe_Updates_Silence::due( $hours, time(), $since, isset( $state['quiet_alerted'] ) ? (int) $state['quiet_alerted'] : 0 ) ) {
			return;
		}
		if ( Tadrik_Safe_Updates_Notifier::no_orders( $hours, $last ) ) {
			Tadrik_Safe_Updates_Settings::set_state( 'quiet_alerted', time() );
		}
	}

	/**
	 * When the newest real order was placed. Unpaid, failed and cancelled orders do not count:
	 * a broken payment method produces exactly those.
	 *
	 * @return int Unix time, 0 when there is none.
	 */
	private static function last_order_time() {
		$statuses = array_merge( wc_get_is_paid_statuses(), array( 'on-hold', 'refunded' ) );
		$orders   = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'status'  => array_values( array_unique( $statuses ) ),
				'limit'   => 1,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);
		$order = is_array( $orders ) && ! empty( $orders ) ? reset( $orders ) : null;
		return $order && $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
	}

	/**
	 * The field, inside More options.
	 */
	public function render() {
		$hours = self::hours();
		echo '<h3>' . esc_html__( 'Rules', 'tadrik-safe-updates' ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="tsu-quiet">' . esc_html__( 'No orders alert', 'tadrik-safe-updates' ) . '</label></th><td>';
		echo '<input type="number" class="small-text" id="tsu-quiet" name="tsu[no_orders_hours]" min="0" max="' . esc_attr( (string) Tadrik_Safe_Updates_Silence::MAX_HOURS ) . '" step="1" value="' . esc_attr( $hours ? (string) $hours : '' ) . '" placeholder="' . esc_attr__( 'Off', 'tadrik-safe-updates' ) . '"> ' . esc_html__( 'hours', 'tadrik-safe-updates' );
		echo '<p class="description">' . esc_html__( 'Email the alert addresses when no order arrives for this long. One email per quiet spell. Pick more than your usual overnight gap. Empty: off.', 'tadrik-safe-updates' ) . '</p>';
		echo '</td></tr></tbody></table>';
	}
}
