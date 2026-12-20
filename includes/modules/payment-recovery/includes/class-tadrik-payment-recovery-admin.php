<?php
/**
 * The plugin's screens: Overview (what came back, what was sent), Settings, the test email,
 * and the dashboard widget.
 *
 * @package Tadrik_Payment_Recovery
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens.
 */
final class Tadrik_Payment_Recovery_Admin {

	const CAPABILITY  = 'manage_woocommerce';
	const SAVE_ACTION = 'tadrik_payment_recovery_save';
	const TEST_ACTION = 'tadrik_payment_recovery_test';
	const DELAYS      = array( 30, 60, 120, 240, 720, 1440 );
	const KEEP_DAYS   = array( 1, 2, 3, 5, 7, 14 );

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'save' ) );
		add_action( 'admin_post_' . self::TEST_ACTION, array( $this, 'test' ) );
		add_action( 'wp_dashboard_setup', array( $this, 'dashboard_widget' ) );
		add_action( 'admin_init', array( $this, 'privacy_text' ) );
	}

	/**
	 * Suggested text for the site's privacy policy (Settings > Privacy).
	 */
	public function privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'If you place an order and the payment fails or is not finished, we may send you an email about that order with a link to complete the payment or to cancel the order. We record on the order when the email was sent and whether the link was opened. We do not use this information for anything else.', 'tadrik-safe-updates' ) . '</p>';
		wp_add_privacy_policy_content( 'Tadrik Payment Recovery', wp_kses_post( $text ) );
	}

	/**
	 * Money per currency as text: "€300.00", or "€300.00 + $40.00".
	 *
	 * @param array $amounts Currency => amount.
	 * @return string
	 */
	public static function amounts( array $amounts ) {
		if ( ! $amounts ) {
			return Tadrik_Payment_Recovery_Store::money( 0, get_woocommerce_currency() );
		}
		$parts = array();
		foreach ( $amounts as $code => $amount ) {
			$parts[] = Tadrik_Payment_Recovery_Store::money( $amount, $code );
		}
		return implode( ' + ', $parts );
	}

	/**
	 * The Overview tab.
	 */
	public function render_main_tab() {
		$this->styles();
		$this->notices();
		$settings = Tadrik_Payment_Recovery_Store::settings();
		$month    = Tadrik_Payment_Recovery_Store::month_stats();
		$last     = Tadrik_Payment_Recovery_Store::month_stats( gmdate( 'Y-m', strtotime( 'first day of last month', time() + (int) wc_timezone_offset() ) ) );
		$missed   = $this->unpaid_last_30_days( $settings );

		echo '<div class="tadrik-pr-cards">';
		$this->card(
			__( 'Recovered this month', 'tadrik-safe-updates' ),
			self::amounts( $month['amount'] ),
			sprintf(
				/* translators: %d: number of orders. */
				_n( '%d order paid after a reminder', '%d orders paid after a reminder', $month['recovered'], 'tadrik-safe-updates' ),
				$month['recovered']
			)
		);
		$this->card(
			__( 'Reminders this month', 'tadrik-safe-updates' ),
			number_format_i18n( $month['sent'] ),
			sprintf(
				/* translators: %d: number of orders. */
				_n( '%d link opened', '%d links opened', $month['clicked'], 'tadrik-safe-updates' ),
				$month['clicked']
			)
		);
		$this->card(
			__( 'Unpaid checkout orders, last 30 days', 'tadrik-safe-updates' ),
			self::amounts( $missed['amount'] ),
			sprintf(
				/* translators: %d: number of orders. */
				_n( '%d order: payment failed or not finished', '%d orders: payment failed or not finished', $missed['count'], 'tadrik-safe-updates' ),
				$missed['count']
			)
		);
		$this->card(
			__( 'Recovered last month', 'tadrik-safe-updates' ),
			self::amounts( $last['amount'] ),
			sprintf(
				/* translators: %d: number of orders. */
				_n( '%d order', '%d orders', $last['recovered'], 'tadrik-safe-updates' ),
				$last['recovered']
			)
		);
		echo '</div>';

		if ( empty( $settings['enabled'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Reminders are off. Turn them on in Settings.', 'tadrik-safe-updates' ) . '</p></div>';
		}

		$next = wp_next_scheduled( Tadrik_Payment_Recovery_Scanner::HOOK );
		echo '<p class="description">';
		echo esc_html__( 'Customers whose payment failed or was never finished get an email with a link that opens their order ready to pay. Orders placed before the plugin was activated never get one.', 'tadrik-safe-updates' );
		if ( $next ) {
			echo ' ' . esc_html(
				sprintf(
					/* translators: %s: time until the next check, e.g. "5 mins". */
					__( 'Next check in %s.', 'tadrik-safe-updates' ),
					human_time_diff( time(), max( time(), $next ) )
				)
			);
		}
		echo '</p>';

		/**
		 * Prints more on the Overview tab (Pro).
		 */
		do_action( 'tadrik_payment_recovery_after_overview' );

		// One quiet line, here and nowhere else, and only once Pro can be bought (Freemius set up) and this site has no licence.
		if ( ! Tadrik_Payment_Recovery_License::is_pro() && Tadrik_Payment_Recovery_License::can_buy() ) {
			echo '<p class="tadrik-pr-pro"><strong>' . esc_html__( 'Pro', 'tadrik-safe-updates' ) . ':</strong> ';
			echo esc_html__( 'up to 3 reminders, another way to pay after a declined card, an optional discount on the last reminder, why payments fail, and a weekly report (excl. VAT where applicable).', 'tadrik-safe-updates' );
			echo ' <a href="' . esc_url( Tadrik_Payment_Recovery_License::upgrade_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'See Pro', 'tadrik-safe-updates' ) . '</a></p>';
		}

		$this->recent_table();
	}

	/**
	 * The screen's few styles.
	 */
	private function styles() {
		wp_register_style( 'tadrik-payment-recovery-admin', false, array(), TADRIK_SAFE_UPDATES_VERSION );
		wp_enqueue_style( 'tadrik-payment-recovery-admin' );
		wp_add_inline_style(
			'tadrik-payment-recovery-admin',
			'.tadrik-pr-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:16px;margin:16px 0}'
			. '.tadrik-pr-card{margin:0;max-width:none;min-width:0}.tadrik-pr-card h2{margin:0 0 8px;font-size:14px}'
			. '.tadrik-pr-value{font-size:24px;line-height:1.3;font-weight:600;margin:0 0 4px;overflow-wrap:anywhere}'
		);
	}

	/**
	 * One figure card.
	 *
	 * @param string $label Label.
	 * @param string $value Big value.
	 * @param string $note  Small line.
	 */
	private function card( $label, $value, $note ) {
		echo '<div class="card tadrik-pr-card"><h2>' . esc_html( $label ) . '</h2>';
		echo '<p class="tadrik-pr-value">' . esc_html( $value ) . '</p>';
		echo '<p class="description">' . esc_html( $note ) . '</p></div>';
	}

	/**
	 * Orders placed through checkout in the last 30 days that were never paid (pending, failed, or cancelled unpaid).
	 *
	 * @param array $settings Sanitized settings.
	 * @return array count, amount.
	 */
	private function unpaid_last_30_days( array $settings ) {
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array( 'pending', 'failed', 'cancelled' ),
				'date_created' => '>=' . ( time() - 30 * DAY_IN_SECONDS ),
				'limit'        => 500,
			)
		);
		$rows = array();
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order || $order->get_date_paid() ) {
				continue;
			}
			if ( ! in_array( $order->get_created_via(), Tadrik_Payment_Recovery_Rules::CHECKOUT, true ) || in_array( $order->get_payment_method(), $settings['excluded_gateways'], true ) ) {
				continue;
			}
			$rows[] = array(
				'total'    => (float) $order->get_total(),
				'currency' => $order->get_currency(),
			);
		}
		return Tadrik_Payment_Recovery_Stats::sum( $rows );
	}

	/**
	 * The latest reminded orders.
	 */
	private function recent_table() {
		$orders = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => 20,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_key'     => Tadrik_Payment_Recovery_Store::META_SENT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- works with both order stores.
				'meta_compare' => 'EXISTS',
			)
		);

		echo '<h2>' . esc_html__( 'Latest reminders', 'tadrik-safe-updates' ) . '</h2>';
		if ( ! $orders ) {
			echo '<p>' . esc_html__( 'No reminders yet. The first one goes out after the next failed or unfinished payment.', 'tadrik-safe-updates' ) . '</p>';
			return;
		}
		echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Order', 'tadrik-safe-updates' ), __( 'Placed', 'tadrik-safe-updates' ), __( 'Total', 'tadrik-safe-updates' ), __( 'Reminders', 'tadrik-safe-updates' ), __( 'Link opened', 'tadrik-safe-updates' ), __( 'Now', 'tadrik-safe-updates' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$created = $order->get_date_created();
			echo '<tr>';
			echo '<td><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td>';
			echo '<td>' . esc_html( $created ? wc_format_datetime( $created, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) : '' ) . '</td>';
			echo '<td>' . esc_html( Tadrik_Payment_Recovery_Store::money( $order->get_total(), $order->get_currency() ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( count( Tadrik_Payment_Recovery_Store::sent( $order ) ) ) ) . '</td>';
			echo '<td>' . esc_html( $order->get_meta( Tadrik_Payment_Recovery_Store::META_CLICKED ) ? __( 'Yes', 'tadrik-safe-updates' ) : __( 'No', 'tadrik-safe-updates' ) ) . '</td>';
			echo '<td>' . esc_html( $this->state( $order ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * A short word for where a reminded order is now.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function state( WC_Order $order ) {
		if ( $order->get_meta( Tadrik_Payment_Recovery_Store::META_RECOVERED ) ) {
			return __( 'Recovered', 'tadrik-safe-updates' );
		}
		if ( $order->get_meta( Tadrik_Payment_Recovery_Store::META_STOPPED ) ) {
			return __( 'Cancelled by the customer', 'tadrik-safe-updates' );
		}
		if ( $order->needs_payment() ) {
			return __( 'Waiting for payment', 'tadrik-safe-updates' );
		}
		return wc_get_order_status_name( $order->get_status() );
	}

	/**
	 * The Settings tab.
	 */
	public function render_settings_tab() {
		$this->notices();
		$s        = Tadrik_Payment_Recovery_Store::settings();
		$defaults = Tadrik_Payment_Recovery_Mailer::defaults();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '">';
		wp_nonce_field( self::SAVE_ACTION );
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Reminders', 'tadrik-safe-updates' ) . '</th><td><label><input type="checkbox" name="tpr[enabled]" value="1"' . checked( $s['enabled'], true, false ) . '> ';
		echo esc_html__( 'Email customers whose payment failed or was never finished', 'tadrik-safe-updates' ) . '</label></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Subscription renewals', 'tadrik-safe-updates' ) . '</th><td><label><input type="checkbox" name="tpr[include_renewals]" value="1"' . checked( Tadrik_Payment_Recovery_Settings::include_renewals( $s ), true, false ) . '> ';
		echo esc_html__( 'Also send recovery reminders for failed subscription renewal orders', 'tadrik-safe-updates' ) . '</label></td></tr>';

		echo '<tr><th scope="row"><label for="tpr-delay">' . esc_html__( 'Send the reminder', 'tadrik-safe-updates' ) . '</label></th><td><select id="tpr-delay" name="tpr[delay]">';
		foreach ( self::DELAYS as $minutes ) {
			echo '<option value="' . esc_attr( $minutes ) . '"' . selected( $s['delays'][0], $minutes, false ) . '>' . esc_html( $this->delay_label( $minutes ) ) . '</option>';
		}
		if ( ! in_array( $s['delays'][0], self::DELAYS, true ) ) {
			echo '<option value="' . esc_attr( $s['delays'][0] ) . '" selected>' . esc_html( $this->delay_label( $s['delays'][0] ) ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Counted from when the order was placed. Never while the customer is still trying to pay.', 'tadrik-safe-updates' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="tpr-keep">' . esc_html__( 'Keep unpaid orders payable for', 'tadrik-safe-updates' ) . '</label></th><td><select id="tpr-keep" name="tpr[keep_days]">';
		foreach ( self::KEEP_DAYS as $days ) {
			/* translators: %d: number of days. */
			echo '<option value="' . esc_attr( $days ) . '"' . selected( $s['keep_days'], $days, false ) . '>' . esc_html( sprintf( _n( '%d day', '%d days', $days, 'tadrik-safe-updates' ), $days ) ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'WooCommerce cancels unpaid orders after its "Hold stock" time. Reminded orders stay open this long instead, then WooCommerce cancels them as before. Stock is checked again before payment.', 'tadrik-safe-updates' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Payment methods', 'tadrik-safe-updates' ) . '</th><td><fieldset>';
		foreach ( $this->gateways() as $id => $title ) {
			echo '<label style="display:block;margin-bottom:4px"><input type="checkbox" name="tpr[gateways][]" value="' . esc_attr( $id ) . '"' . checked( ! in_array( $id, $s['excluded_gateways'], true ), true, false ) . '> ' . esc_html( $title ) . ' <code>' . esc_html( $id ) . '</code></label>';
		}
		echo '<p class="description">' . esc_html__( 'Reminders go only for orders paid with the ticked methods. Bank transfer, cheque and cash on delivery are normally unpaid at first, so they start unticked.', 'tadrik-safe-updates' ) . '</p></fieldset></td></tr>';

		$fields = array(
			'subject_pending' => array( __( 'Subject: payment not finished', 'tadrik-safe-updates' ), $defaults['subject_pending'], false ),
			'intro_pending'   => array( __( 'Text: payment not finished', 'tadrik-safe-updates' ), $defaults['intro_pending'], true ),
			'subject_failed'  => array( __( 'Subject: payment declined', 'tadrik-safe-updates' ), $defaults['subject_failed'], false ),
			'intro_failed'    => array( __( 'Text: payment declined', 'tadrik-safe-updates' ), $defaults['intro_failed'], true ),
		);
		foreach ( $fields as $key => $field ) {
			echo '<tr><th scope="row"><label for="tpr-' . esc_attr( $key ) . '">' . esc_html( $field[0] ) . '</label></th><td>';
			if ( $field[2] ) {
				echo '<textarea id="tpr-' . esc_attr( $key ) . '" name="tpr[' . esc_attr( $key ) . ']" rows="5" class="large-text" placeholder="' . esc_attr( $field[1] ) . '">' . esc_textarea( $s[ $key ] ) . '</textarea>';
			} else {
				echo '<input type="text" id="tpr-' . esc_attr( $key ) . '" name="tpr[' . esc_attr( $key ) . ']" class="large-text" value="' . esc_attr( $s[ $key ] ) . '" placeholder="' . esc_attr( $field[1] ) . '">';
			}
			echo '</td></tr>';
		}
		echo '<tr><th scope="row"></th><td><p class="description">' . esc_html__( 'Leave empty for the default shown in grey. You can use {first_name}, {site_title}, {order_number} and {order_total}. The email always ends with the order lines, a "Complete your payment" button and a link to cancel the order.', 'tadrik-safe-updates' ) . '</p></td></tr>';

		echo '</tbody></table>';

		/**
		 * Prints more settings rows inside the form (Pro).
		 *
		 * @param array $s Settings.
		 */
		do_action( 'tadrik_payment_recovery_settings_fields', $s );

		submit_button( __( 'Save settings', 'tadrik-safe-updates' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Test email', 'tadrik-safe-updates' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::TEST_ACTION ) . '">';
		wp_nonce_field( self::TEST_ACTION );
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: email address. */
				__( 'Send a sample reminder (a made-up order) to %s.', 'tadrik-safe-updates' ),
				wp_get_current_user()->user_email
			)
		) . '</p>';
		echo '<p><button type="submit" name="kind" value="pending" class="button">' . esc_html__( 'Send "payment not finished"', 'tadrik-safe-updates' ) . '</button> ';
		echo '<button type="submit" name="kind" value="failed" class="button">' . esc_html__( 'Send "payment declined"', 'tadrik-safe-updates' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * "1 hour", "30 minutes".
	 *
	 * @param int $minutes Minutes.
	 * @return string
	 */
	private function delay_label( $minutes ) {
		if ( $minutes % 60 ) {
			/* translators: %d: minutes. */
			return sprintf( _n( '%d minute after the order', '%d minutes after the order', $minutes, 'tadrik-safe-updates' ), $minutes );
		}
		$hours = (int) ( $minutes / 60 );
		/* translators: %d: hours. */
		return sprintf( _n( '%d hour after the order', '%d hours after the order', $hours, 'tadrik-safe-updates' ), $hours );
	}

	/**
	 * The store's payment methods that are turned on, id => title.
	 *
	 * @return array
	 */
	private function gateways() {
		$out = array();
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return $out;
		}
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			if ( isset( $gateway->enabled ) && 'yes' === $gateway->enabled ) {
				$title      = method_exists( $gateway, 'get_method_title' ) && $gateway->get_method_title() ? $gateway->get_method_title() : $gateway->get_title();
				$out[ $id ] = wp_strip_all_tags( (string) $title );
			}
		}
		return $out;
	}

	/**
	 * Save the settings form.
	 */
	public function save() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'tadrik-safe-updates' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::SAVE_ACTION );

		// Every field is cleaned below and again by Tadrik_Payment_Recovery_Settings::sanitize().
		$posted  = isset( $_POST['tpr'] ) && is_array( $_POST['tpr'] ) ? map_deep( wp_unslash( $_POST['tpr'] ), 'sanitize_textarea_field' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$current = Tadrik_Payment_Recovery_Store::settings();
		$next    = $current;

		$next['enabled']          = ! empty( $posted['enabled'] );
		$next['include_renewals'] = ! empty( $posted['include_renewals'] );
		if ( isset( $posted['delay'] ) && is_numeric( $posted['delay'] ) ) {
			$next['delays'][0] = (int) $posted['delay'];
		}
		if ( isset( $posted['keep_days'] ) ) {
			$next['keep_days'] = $posted['keep_days'];
		}

		// Ticked = reminders on. Methods not shown (turned off now) keep their old setting.
		$shown   = array_keys( $this->gateways() );
		$ticked  = isset( $posted['gateways'] ) && is_array( $posted['gateways'] ) ? array_map( 'sanitize_key', $posted['gateways'] ) : array();
		$exclude = array_values( array_diff( $current['excluded_gateways'], $shown ) );
		foreach ( $shown as $id ) {
			if ( ! in_array( $id, $ticked, true ) ) {
				$exclude[] = $id;
			}
		}
		$next['excluded_gateways'] = $exclude;

		foreach ( array( 'subject_pending', 'intro_pending', 'subject_failed', 'intro_failed' ) as $key ) {
			if ( isset( $posted[ $key ] ) ) {
				$next[ $key ] = $posted[ $key ];
			}
		}

		/**
		 * Filters the settings about to be saved (Pro reads its own fields here).
		 *
		 * @param array $next   Settings to save.
		 * @param array $posted The form's fields (already sanitized as text).
		 */
		$next = apply_filters( 'tadrik_payment_recovery_save_settings', $next, $posted );

		update_option( Tadrik_Payment_Recovery_Store::SETTINGS, Tadrik_Payment_Recovery_Settings::sanitize( $next ), false );
		wp_safe_redirect( add_query_arg( 'tpr-msg', 'saved', Tadrik_Payment_Recovery_Menu::url( 'settings' ) ) );
		exit;
	}

	/**
	 * Send the test email.
	 */
	public function test() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'tadrik-safe-updates' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::TEST_ACTION );
		$kind = isset( $_POST['kind'] ) && 'failed' === sanitize_key( wp_unslash( $_POST['kind'] ) ) ? 'failed' : 'pending';
		$ok   = Tadrik_Payment_Recovery_Mailer::send_test( wp_get_current_user()->user_email, Tadrik_Payment_Recovery_Store::settings(), $kind );
		wp_safe_redirect( add_query_arg( 'tpr-msg', $ok ? 'test-sent' : 'test-failed', Tadrik_Payment_Recovery_Menu::url( 'settings' ) ) );
		exit;
	}

	/**
	 * Messages after a save or a test.
	 */
	private function notices() {
		$msg = isset( $_GET['tpr-msg'] ) ? sanitize_key( wp_unslash( $_GET['tpr-msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$map = array(
			'saved'       => array( 'success', __( 'Settings saved.', 'tadrik-safe-updates' ) ),
			'test-sent'   => array( 'success', __( 'Test email sent. Check your inbox (and the spam folder).', 'tadrik-safe-updates' ) ),
			'test-failed' => array( 'error', __( 'The test email could not be sent. Check that this site can send email.', 'tadrik-safe-updates' ) ),
		);
		if ( isset( $map[ $msg ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $map[ $msg ][0] ) . ' is-dismissible"><p>' . esc_html( $map[ $msg ][1] ) . '</p></div>';
		}
	}

	/**
	 * The dashboard widget: this month's recovered money.
	 */
	public function dashboard_widget() {
		if ( current_user_can( self::CAPABILITY ) ) {
			wp_add_dashboard_widget( 'tadrik_payment_recovery', __( 'Payment Recovery', 'tadrik-safe-updates' ), array( $this, 'render_widget' ) );
		}
	}

	/**
	 * Print the dashboard widget.
	 */
	public function render_widget() {
		$month = Tadrik_Payment_Recovery_Store::month_stats();
		echo '<p style="margin:0 0 4px">' . esc_html__( 'Recovered this month', 'tadrik-safe-updates' ) . '</p>';
		echo '<p style="font-size:24px;line-height:1.2;margin:0 0 8px"><strong>' . esc_html( self::amounts( $month['amount'] ) ) . '</strong></p>';
		echo '<p style="margin:0 0 8px">' . esc_html(
			sprintf(
				/* translators: 1: orders recovered, 2: reminders sent. */
				__( '%1$d orders paid after a reminder · %2$d reminders sent', 'tadrik-safe-updates' ),
				$month['recovered'],
				$month['sent']
			)
		) . '</p>';
		echo '<p style="margin:0"><a href="' . esc_url( Tadrik_Payment_Recovery_Menu::url() ) . '">' . esc_html__( 'Open Payment Recovery', 'tadrik-safe-updates' ) . '</a></p>';
	}
}
