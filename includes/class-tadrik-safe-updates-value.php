<?php
/**
 * Setup, "What Tadrik did for you", the opt-in email and the one rating ask.
 *
 * GENERATED from product/value-module/class-value.php by product/value-module/sync.py. Edit that file, not a copy.
 * Everything is worked out on this site. Nothing is sent to Tadrik.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Value module. Each Tadrik plugin ships its own copy; the widget, the email switch and the schedule are shared.
 */
final class Tadrik_Safe_Updates_Value {

	const OPTION      = 'tadrik_safe_updates_value';
	const SHARED      = 'tadrik_value_email';
	const CRON        = 'tadrik_value_daily';
	const FILTER      = 'tadrik_value_reports';
	const CAPABILITY  = 'manage_woocommerce';
	const PLANS_URL   = 'https://tadrik.com/pricing/';
	const SETUP_PAGE  = 'tadrik-safe-updates-setup';
	const ORDER_LIMIT = 5000;

	/**
	 * Product description, from the plugin's value config.
	 *
	 * @var array
	 */
	private static $config = array();

	/**
	 * Register hooks. Runs on every request, because the email is sent by WP-Cron.
	 *
	 * @param array $config name, file, screen, ask_rating, steps (callable), report (callable), pro (callable).
	 */
	public static function init( array $config ) {
		self::$config = $config;

		add_filter( self::FILTER, array( __CLASS__, 'register' ) );
		add_action( self::CRON, array( __CLASS__, 'send_due' ) );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ) );

		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 99 );
		add_action( 'admin_head', array( __CLASS__, 'hide_page' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( $config['file'] ), array( __CLASS__, 'action_links' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'add_widget' ) );
		add_action( 'admin_post_tadrik_value_email', array( __CLASS__, 'save_email' ) );
		add_action( 'admin_post_tadrik_safe_updates_rating', array( __CLASS__, 'rating_choice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'rating_notice' ) );
	}

	/* ---------- Pure rules ---------- */

	/**
	 * The plan that fits a number of paid orders in 30 days.
	 *
	 * @param int $orders Paid orders.
	 * @return array name, price (US dollars a month).
	 */
	public static function plan_for( $orders ) {
		if ( $orders <= 300 ) {
			return array( 'name' => 'Starter', 'price' => 19 );
		}
		if ( $orders <= 2000 ) {
			return array( 'name' => 'Growth', 'price' => 59 );
		}
		return array( 'name' => 'Scale', 'price' => 129 );
	}

	/**
	 * Which emails are due.
	 *
	 * @param array  $state Shared email state.
	 * @param int    $now   Time.
	 * @param string $month Current month, Y-m.
	 * @return array 'weekly' => bool, 'monthly' => bool.
	 */
	public static function due( array $state, $now, $month ) {
		$on = ! empty( $state['on'] );
		return array(
			// One hour of slack, so a daily schedule does not drift to every eighth day.
			'weekly'  => $on && $now - (int) ( isset( $state['last_week'] ) ? $state['last_week'] : 0 ) >= 7 * 86400 - 3600,
			'monthly' => $on && ( isset( $state['last_month'] ) ? $state['last_month'] : '' ) !== $month,
		);
	}

	/**
	 * Whether the one rating ask may show.
	 *
	 * @param array $state   Saved state of this plugin.
	 * @param bool  $has_win Whether there has been a first result.
	 * @param bool  $listed  Whether this copy is listed on WordPress.org.
	 * @param bool  $allowed Right screen and capability.
	 * @return bool
	 */
	public static function may_ask( array $state, $has_win, $listed, $allowed ) {
		return $allowed && $listed && $has_win && empty( $state['rating_done'] );
	}

	/**
	 * Plain text of one email.
	 *
	 * @param string $intro   First line.
	 * @param array  $reports Reports from the filter.
	 * @param string $period  'week' or 'month'.
	 * @return string Empty when there is nothing to report.
	 */
	public static function email_body( $intro, array $reports, $period ) {
		$out = '';
		foreach ( $reports as $report ) {
			$data = call_user_func( $report['data'], $period );
			if ( empty( $data['wins'] ) ) {
				continue;
			}
			$out .= "\n" . $report['name'] . "\n";
			foreach ( $data['lines'] as $line ) {
				$out .= '- ' . $line . "\n";
			}
			if ( '' !== $data['method'] ) {
				$out .= __( 'How this is worked out:', 'tadrik-safe-updates' ) . ' ' . $data['method'] . "\n";
			}
		}
		return '' === $out ? '' : $intro . "\n" . $out;
	}

	/* ---------- Data from the store ---------- */

	/**
	 * Paid orders in the last 30 days.
	 *
	 * @return int
	 */
	public static function paid_order_count() {
		$found = wc_get_orders(
			array(
				'type'      => 'shop_order',
				'status'    => wc_get_is_paid_statuses(),
				'date_paid' => '>' . ( time() - 30 * 86400 ),
				'limit'     => 1,
				'paginate'  => true,
				'return'    => 'ids',
			)
		);
		return (int) $found->total;
	}

	/**
	 * Run a callback over paid orders in a window.
	 *
	 * @param int      $from     Start time.
	 * @param int      $to       End time.
	 * @param callable $callback Gets each WC_Order.
	 * @return bool False when the store had more orders than are read, so figures are partial.
	 */
	public static function each_paid_order( $from, $to, $callback ) {
		$seen = 0;
		for ( $page = 1; $seen < self::ORDER_LIMIT; $page++ ) {
			$orders = wc_get_orders(
				array(
					'type'      => 'shop_order',
					'status'    => wc_get_is_paid_statuses(),
					'date_paid' => (int) $from . '...' . (int) $to,
					'limit'     => 200,
					'page'      => $page,
					'orderby'   => 'ID',
					'order'     => 'ASC',
				)
			);
			foreach ( $orders as $order ) {
				call_user_func( $callback, $order );
			}
			$seen += count( $orders );
			if ( count( $orders ) < 200 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Start and end of a period: the last 7 days, the last 30 days, or the previous calendar month.
	 *
	 * @param string $period week, recent or month.
	 * @return int[]
	 */
	public static function window( $period ) {
		$now = time();
		if ( 'month' === $period ) {
			$first = new DateTimeImmutable( 'first day of this month midnight', wp_timezone() );
			return array( $first->modify( '-1 month' )->getTimestamp(), $first->getTimestamp() - 1 );
		}
		return array( $now - ( 'week' === $period ? 7 : 30 ) * 86400, $now );
	}

	/**
	 * This plugin's figures for a period, kept for six hours.
	 *
	 * @param string $period week, recent or month.
	 * @return array lines, method, wins.
	 */
	public static function data( $period ) {
		$key  = self::OPTION . '_' . $period;
		$data = get_transient( $key );
		if ( ! is_array( $data ) ) {
			list( $from, $to ) = self::window( $period );
			$data              = array_merge(
				array(
					'lines'  => array(),
					'method' => '',
					'wins'   => 0,
				),
				(array) call_user_func( self::$config['report'], $from, $to )
			);
			set_transient( $key, $data, 6 * 3600 );
		}
		return $data;
	}

	/**
	 * Add this plugin to the shared list.
	 *
	 * @param array $reports Reports so far.
	 * @return array
	 */
	public static function register( $reports ) {
		$reports['tadrik-safe-updates'] = array(
			'name'  => self::$config['name'],
			'setup' => admin_url( 'admin.php?page=' . self::SETUP_PAGE ),
			'data'  => array( __CLASS__, 'data' ),
		);
		return $reports;
	}

	/* ---------- Setup ---------- */

	/**
	 * Register the setup screen.
	 */
	public static function add_page() {
		add_submenu_page( 'woocommerce', self::$config['name'], self::$config['name'], self::CAPABILITY, self::SETUP_PAGE, array( __CLASS__, 'render_setup' ) );
	}

	/**
	 * Keep the setup screen out of the menu. It is reached from the Plugins screen and the dashboard widget.
	 */
	public static function hide_page() {
		remove_submenu_page( 'woocommerce', self::SETUP_PAGE );
	}

	/**
	 * "Setup" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SETUP_PAGE ) ) . '">' . esc_html__( 'Setup', 'tadrik-safe-updates' ) . '</a>';
		return $links;
	}

	/**
	 * The three steps.
	 */
	public static function render_setup() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'tadrik-safe-updates' ), '', array( 'response' => 403 ) );
		}
		$step  = isset( $_GET['step'] ) ? min( 3, max( 1, absint( $_GET['step'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page  = admin_url( 'admin.php?page=' . self::SETUP_PAGE );
		$steps = call_user_func( self::$config['steps'] );

		echo '<div class="wrap"><h1>' . esc_html( self::$config['name'] ) . ': ' . esc_html__( 'Setup', 'tadrik-safe-updates' ) . '</h1>';
		/* translators: %d: step number. */
		echo '<p>' . esc_html( sprintf( __( 'Step %d of 3', 'tadrik-safe-updates' ), $step ) ) . '</p>';

		if ( $step < 3 ) {
			$s = $steps[ $step - 1 ];
			echo '<h2>' . esc_html( $s['title'] ) . '</h2><p>' . esc_html( $s['text'] ) . '</p>';
			if ( ! empty( $s['done'] ) ) {
				echo '<p><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' . esc_html__( 'Done', 'tadrik-safe-updates' ) . '</p>';
			}
			echo '<p><a class="button button-primary" href="' . esc_url( $s['url'] ) . '">' . esc_html( $s['button'] ) . '</a> ';
			echo '<a class="button" href="' . esc_url( $page . '&step=' . ( $step + 1 ) ) . '">' . esc_html__( 'Next step', 'tadrik-safe-updates' ) . '</a></p>';
		} else {
			self::render_plan();
		}
		echo '</div>';
	}

	/**
	 * Last step: what happens next, and which plan fits the store's size.
	 */
	private static function render_plan() {
		$orders = self::paid_order_count();
		$plan   = self::plan_for( $orders );

		echo '<h2>' . esc_html__( 'You are set up', 'tadrik-safe-updates' ) . '</h2>';
		echo '<p>' . esc_html__( 'Your results appear on the WordPress dashboard, under "What Tadrik did for you". The free features stay free.', 'tadrik-safe-updates' ) . '</p>';
		/* translators: %s: number of orders. */
		echo '<p>' . esc_html( sprintf( __( 'Paid orders in the last 30 days: %s. This is counted on your store and is not sent to us.', 'tadrik-safe-updates' ), number_format_i18n( $orders ) ) ) . '</p>';
		if ( call_user_func( self::$config['pro'] ) ) {
			/* translators: %s: plan name. */
			echo '<p>' . esc_html( sprintf( __( 'Pro is active. The plan that matches this order count is %s.', 'tadrik-safe-updates' ), $plan['name'] ) ) . '</p>';
		} else {
			/* translators: 1: plan name, 2: monthly price in US dollars. */
			echo '<p>' . esc_html( sprintf( __( 'If you want Pro features, the plan that fits a store of this size is %1$s: $%2$d a month, excl. VAT where applicable. Cancel anytime.', 'tadrik-safe-updates' ), $plan['name'], $plan['price'] ) ) . ' ';
			echo '<a href="' . esc_url( self::PLANS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'See plans', 'tadrik-safe-updates' ) . '</a></p>';
		}
		echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'index.php' ) ) . '">' . esc_html__( 'Go to the dashboard', 'tadrik-safe-updates' ) . '</a></p>';
	}

	/* ---------- Dashboard widget ---------- */

	/**
	 * One widget for all Tadrik plugins: every copy uses the same id.
	 */
	public static function add_widget() {
		if ( current_user_can( self::CAPABILITY ) ) {
			wp_add_dashboard_widget( 'tadrik_value', __( 'What Tadrik did for you', 'tadrik-safe-updates' ), array( __CLASS__, 'render_widget' ) );
		}
	}

	/**
	 * Widget body.
	 */
	public static function render_widget() {
		foreach ( (array) apply_filters( self::FILTER, array() ) as $report ) {
			echo '<h3><strong>' . esc_html( $report['name'] ) . '</strong></h3>';
			foreach (
				array(
					'week'  => __( 'Last 7 days', 'tadrik-safe-updates' ),
					'month' => __( 'Last calendar month', 'tadrik-safe-updates' ),
				) as $period => $label
			) {
				$data = call_user_func( $report['data'], $period );
				echo '<p><em>' . esc_html( $label ) . '</em></p>';
				if ( empty( $data['wins'] ) ) {
					echo '<p>' . esc_html__( 'Nothing to show yet.', 'tadrik-safe-updates' ) . '</p>';
					continue;
				}
				echo '<ul>';
				foreach ( $data['lines'] as $line ) {
					echo '<li>' . esc_html( $line ) . '</li>';
				}
				echo '</ul>';
				if ( '' !== $data['method'] ) {
					echo '<p class="description">' . esc_html__( 'How this is worked out:', 'tadrik-safe-updates' ) . ' ' . esc_html( $data['method'] ) . '</p>';
				}
			}
			echo '<p><a href="' . esc_url( $report['setup'] ) . '">' . esc_html__( 'Setup', 'tadrik-safe-updates' ) . '</a></p>';
		}

		$state = (array) get_option( self::SHARED, array() );
		echo '<hr><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="tadrik_value_email">';
		wp_nonce_field( 'tadrik_value_email' );
		echo '<label><input type="checkbox" name="on" value="1"' . checked( ! empty( $state['on'] ), true, false ) . '> ';
		/* translators: %s: email address. */
		echo esc_html( sprintf( __( 'Email me this weekly, with a monthly summary, to %s. Your own site sends it.', 'tadrik-safe-updates' ), ! empty( $state['on'] ) ? $state['to'] : wp_get_current_user()->user_email ) );
		echo '</label> <button class="button">' . esc_html__( 'Save', 'tadrik-safe-updates' ) . '</button></form>';
	}

	/* ---------- Email ---------- */

	/**
	 * Switch the email on or off. Off until someone ticks the box.
	 */
	public static function save_email() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'tadrik-safe-updates' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'tadrik_value_email' );
		self::set_email( ! empty( $_POST['on'] ), wp_get_current_user()->user_email );
		wp_safe_redirect( admin_url( 'index.php' ) );
		exit;
	}

	/**
	 * Store the choice. The first emails go a week later and when the next month starts.
	 *
	 * @param bool   $on Wanted.
	 * @param string $to Recipient.
	 */
	public static function set_email( $on, $to ) {
		$state = (array) get_option( self::SHARED, array() );
		if ( ! $on ) {
			delete_option( self::SHARED );
			wp_clear_scheduled_hook( self::CRON );
			return;
		}
		if ( empty( $state['on'] ) ) {
			$state = array(
				'on'         => true,
				'to'         => $to,
				'last_week'  => time(),
				'last_month' => wp_date( 'Y-m' ),
			);
			update_option( self::SHARED, $state );
		}
		self::ensure_schedule();
	}

	/**
	 * Keep the daily check scheduled while the email is on.
	 */
	public static function ensure_schedule() {
		$state = get_option( self::SHARED );
		if ( ! empty( $state['on'] ) && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 3600, 'daily', self::CRON );
		}
	}

	/**
	 * Send what is due. Every copy hooks this: the first one marks it sent, so the others find nothing to do.
	 */
	public static function send_due() {
		$state = (array) get_option( self::SHARED, array() );
		$month = wp_date( 'Y-m' );
		$due   = self::due( $state, time(), $month );
		if ( ! $due['weekly'] && ! $due['monthly'] ) {
			return;
		}
		if ( $due['weekly'] ) {
			$state['last_week'] = time();
		}
		if ( $due['monthly'] ) {
			$state['last_month'] = $month;
		}
		// Marked as sent before sending, so a second copy or a retried run cannot send it twice.
		if ( ! update_option( self::SHARED, $state ) || ! is_email( $state['to'] ) ) {
			return;
		}

		$reports = (array) apply_filters( self::FILTER, array() );
		$shop    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$footer  = "\n" . __( 'Sent by your own site. To stop, open the WordPress dashboard and untick the box under "What Tadrik did for you":', 'tadrik-safe-updates' ) . ' ' . admin_url( 'index.php' ) . "\n";
		$mails   = array(
			'weekly'  => array( 'week', __( 'What Tadrik did for you this week', 'tadrik-safe-updates' ) ),
			'monthly' => array( 'month', __( 'Your monthly summary from Tadrik', 'tadrik-safe-updates' ) ),
		);
		foreach ( $mails as $kind => $mail ) {
			if ( ! $due[ $kind ] ) {
				continue;
			}
			$body = self::email_body( $mail[1] . ' (' . $shop . ').', $reports, $mail[0] );
			if ( '' !== $body ) {
				wp_mail( $state['to'], '[' . $shop . '] ' . $mail[1], $body . $footer );
			}
		}
	}

	/* ---------- Rating ask ---------- */

	/**
	 * Only a copy that WordPress.org knows about can be rated there.
	 *
	 * @return bool
	 */
	private static function listed() {
		$updates  = get_site_transient( 'update_plugins' );
		$basename = plugin_basename( self::$config['file'] );
		foreach ( array( 'response', 'no_update' ) as $list ) {
			if ( isset( $updates->$list[ $basename ]->url ) && false !== strpos( $updates->$list[ $basename ]->url, '//wordpress.org/plugins/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One notice, on this plugin's own screen, after its first result. No reward, no filtering by opinion.
	 */
	public static function rating_notice() {
		if ( empty( self::$config['ask_rating'] ) ) {
			return;
		}
		$screen  = get_current_screen();
		$allowed = $screen && self::$config['screen'] === $screen->id && current_user_can( self::CAPABILITY );
		$state   = (array) get_option( self::OPTION, array() );
		if ( ! $allowed || ! empty( $state['rating_done'] ) || ! self::listed() ) {
			return;
		}
		$data = self::data( 'recent' );
		// A product can name a narrower first result than "something happened".
		$win = isset( $data['first_win'] ) ? $data['first_win'] : $data['wins'] > 0;
		if ( ! self::may_ask( $state, (bool) $win, true, true ) ) {
			return;
		}
		$url = admin_url( 'admin-post.php?action=tadrik_safe_updates_rating' );
		echo '<div class="notice notice-info"><p>';
		/* translators: %s: plugin name. */
		echo esc_html( sprintf( __( '%s has its first results on your store. Would you rate it on WordPress.org? An honest rating helps other store owners choose.', 'tadrik-safe-updates' ), self::$config['name'] ) );
		echo '</p><p><a class="button button-primary" href="' . esc_url( wp_nonce_url( $url . '&choice=rate', 'tadrik_safe_updates_rating' ) ) . '">' . esc_html__( 'Rate it', 'tadrik-safe-updates' ) . '</a> ';
		echo '<a class="button-link" href="' . esc_url( wp_nonce_url( $url . '&choice=no', 'tadrik_safe_updates_rating' ) ) . '">' . esc_html__( 'Dismiss', 'tadrik-safe-updates' ) . '</a></p></div>';
	}

	/**
	 * Either choice ends the ask for good.
	 */
	public static function rating_choice() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'tadrik-safe-updates' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'tadrik_safe_updates_rating' );
		update_option( self::OPTION, array( 'rating_done' => true ), false );
		if ( isset( $_GET['choice'] ) && 'rate' === $_GET['choice'] ) {
			wp_redirect( 'https://wordpress.org/support/plugin/tadrik-safe-updates/reviews/#new-post' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'index.php' ) );
		exit;
	}

	/* ---------- Delete ---------- */

	/**
	 * Remove this plugin's data. The shared switch goes only when no other Tadrik plugin is using it.
	 */
	public static function uninstall() {
		delete_option( self::OPTION );
		foreach ( array( 'week', 'recent', 'month' ) as $period ) {
			delete_transient( self::OPTION . '_' . $period );
		}
		if ( ! self::other_plugin_active() ) {
			delete_option( self::SHARED );
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	/**
	 * Whether another Tadrik plugin is still active, on this site or network-wide.
	 * Other plugins' filters are not loaded during uninstall, so the active lists are the only reliable check.
	 *
	 * @return bool
	 */
	private static function other_plugin_active() {
		$own    = 'tadrik-safe-updates/tadrik-safe-updates.php';
		$others = array_diff(
			array(
				'tadrik-offers/tadrik-offers.php',
				'tadrik-true-profit/tadrik-true-profit.php',
				'tadrik-wholesale/tadrik-wholesale.php',
				'tadrik-reviews/tadrik-reviews.php',
				'tadrik-orders/tadrik-orders.php',
				'tadrik-safe-updates/tadrik-safe-updates.php',
			),
			array( $own )
		);
		$active = array_merge(
			(array) get_option( 'active_plugins', array() ),
			array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) )
		);
		return (bool) array_intersect( $others, $active );
	}
}
