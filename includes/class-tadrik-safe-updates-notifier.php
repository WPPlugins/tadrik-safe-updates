<?php
/**
 * Alert emails. Plain text, short, written for the person who has to act.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Notifier.
 */
final class Tadrik_Safe_Updates_Notifier {

	/**
	 * An update broke checkout.
	 *
	 * @param array $entry Log entry: 'items', 'broken', 'action', 'after_rollback', 'errors'.
	 * @return bool Sent.
	 */
	public static function update_broke( array $entry ) {
		$names = self::names( $entry['items'] );
		if ( 'rolled_back' === $entry['action'] || 'rollback_partial' === $entry['action'] ) {
			/* translators: 1: site name, 2: plugin or theme names. */
			$subject = sprintf( __( '[%1$s] Update rolled back: checkout broke after updating %2$s', 'tadrik-safe-updates' ), self::site(), $names );
		} else {
			/* translators: 1: site name, 2: plugin or theme names. */
			$subject = sprintf( __( '[%1$s] Checkout broke after updating %2$s', 'tadrik-safe-updates' ), self::site(), $names );
		}

		$lines   = array();
		$lines[] = __( 'Tadrik Safe Updates tested your checkout right after this update:', 'tadrik-safe-updates' );
		$lines   = array_merge( $lines, self::item_lines( $entry['items'] ) );
		$lines[] = '';
		$lines[] = __( 'What stopped working:', 'tadrik-safe-updates' );
		$lines   = array_merge( $lines, self::broken_lines( $entry['broken'] ) );
		$lines[] = '';
		$lines[] = __( 'What happened next:', 'tadrik-safe-updates' );

		if ( 'alert_only' === $entry['action'] ) {
			$lines[] = __( 'Nothing was rolled back: WooCommerce itself is never rolled back because its updates change the database. Check the store now.', 'tadrik-safe-updates' );
		} else {
			foreach ( $entry['items'] as $item ) {
				if ( ! empty( $item['restored'] ) ) {
					/* translators: 1: name, 2: version. */
					$lines[] = '- ' . sprintf( __( 'Put back %1$s %2$s.', 'tadrik-safe-updates' ), $item['name'], $item['old_version'] );
				}
			}
			foreach ( (array) ( isset( $entry['errors'] ) ? $entry['errors'] : array() ) as $error ) {
				/* translators: %s: error message. */
				$lines[] = '- ' . sprintf( __( 'Could not put back: %s', 'tadrik-safe-updates' ), $error );
			}
			if ( isset( $entry['after_rollback'] ) && Tadrik_Safe_Updates_Verdict::PASS === $entry['after_rollback'] ) {
				$lines[] = __( 'Tested again after putting it back: checkout works.', 'tadrik-safe-updates' );
			} else {
				$lines[] = __( 'Tested again after putting it back: checkout still has a problem. Check the store now.', 'tadrik-safe-updates' );
			}
			$lines[] = __( 'Automatic updates will skip that version. When a newer version comes out, it is updated and tested the same way.', 'tadrik-safe-updates' );
		}

		return self::send( $subject, $lines );
	}

	/**
	 * No order for the chosen number of hours. Holds no customer data.
	 *
	 * @param int $hours Chosen hours.
	 * @param int $last  Time of the newest order, 0 when there is none.
	 * @return bool Sent.
	 */
	public static function no_orders( $hours, $last ) {
		/* translators: 1: site name, 2: number of hours. */
		$subject = sprintf( _n( '[%1$s] No orders in the last %2$d hour', '[%1$s] No orders in the last %2$d hours', $hours, 'tadrik-safe-updates' ), self::site(), $hours );
		/* translators: %d: number of hours. */
		$lines = array( sprintf( _n( 'Your store has not received an order in at least %d hour.', 'Your store has not received an order in at least %d hours.', $hours, 'tadrik-safe-updates' ), $hours ) );
		if ( $last > 0 ) {
			/* translators: %s: date and time. */
			$lines[] = sprintf( __( 'Last order: %s', 'tadrik-safe-updates' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last ) );
		}
		$lines[] = '';
		$lines[] = __( 'It may just be a quiet spell. To rule out a problem, open your checkout and try a payment, or press "Run a test now" in Monitor.', 'tadrik-safe-updates' );
		return self::send( $subject, $lines );
	}

	/**
	 * An update ran but checkout could not be tested.
	 *
	 * @param array $entry Log entry.
	 * @return bool Sent.
	 */
	public static function could_not_test( array $entry ) {
		/* translators: 1: site name, 2: plugin or theme names. */
		$subject = sprintf( __( '[%1$s] Updated %2$s, but checkout could not be tested', 'tadrik-safe-updates' ), self::site(), self::names( $entry['items'] ) );
		$lines   = array( __( 'These were updated:', 'tadrik-safe-updates' ) );
		$lines   = array_merge( $lines, self::item_lines( $entry['items'] ) );
		$lines[] = '';
		$lines[] = __( 'The store could not load its own pages for the checkout test, so nothing was compared and nothing was rolled back.', 'tadrik-safe-updates' );
		$lines[] = __( 'This happens on a password-protected staging site or with a host that blocks a site from calling itself. Open WooCommerce > Safe Updates and press "Run a test now" to see which step fails, and ask your host to allow it. You get this email at most once a day.', 'tadrik-safe-updates' );
		return self::send( $subject, $lines );
	}

	/**
	 * The daily test found checkout broken (no update ran just before).
	 *
	 * @param array $broken Broken checks.
	 * @return bool Sent.
	 */
	public static function daily_failed( array $broken ) {
		/* translators: %s: site name. */
		$subject = sprintf( __( '[%s] Daily checkout test failed', 'tadrik-safe-updates' ), self::site() );
		$lines   = array( __( 'The daily checkout test found something that worked before and does not now:', 'tadrik-safe-updates' ) );
		$lines   = array_merge( $lines, self::broken_lines( $broken ) );
		$lines[] = '';
		$lines[] = __( 'No update ran just before this test, so nothing was rolled back. A setting change, an expired payment key or the host can cause this. Check the store now.', 'tadrik-safe-updates' );
		return self::send( $subject, $lines );
	}

	/**
	 * The daily test passes again after it had failed and an alert went out.
	 *
	 * @param int $since Time of the failure alert.
	 * @return bool Sent.
	 */
	public static function daily_recovered( $since ) {
		/* translators: %s: site name. */
		$subject = sprintf( __( '[%s] Checkout works again', 'tadrik-safe-updates' ), self::site() );
		$lines   = array(
			__( 'The daily checkout test passes again.', 'tadrik-safe-updates' ),
			/* translators: %s: date and time of the earlier failure alert. */
			sprintf( __( 'You were alerted at %s that it had stopped working. Nothing more to do.', 'tadrik-safe-updates' ), wp_date( 'Y-m-d H:i', (int) $since ) ),
		);
		return self::send( $subject, $lines );
	}

	/**
	 * Send to the alert addresses.
	 *
	 * @param string $subject Subject.
	 * @param array  $lines   Body lines.
	 * @return bool
	 */
	private static function send( $subject, array $lines ) {
		$body    = $lines;
		$lines[] = '';
		// Not the menu class: it is loaded in wp-admin only, and alerts also go out from cron and WP-CLI.
		$lines[] = __( 'Details and the update log:', 'tadrik-safe-updates' ) . ' ' . admin_url( 'admin.php?page=tadrik-safe-updates' );
		$lines[] = '';
		$lines[] = '-- ' . __( 'Tadrik Safe Updates', 'tadrik-safe-updates' );
		$sent = (bool) wp_mail( Tadrik_Safe_Updates_Settings::recipients(), $subject, implode( "\n", $lines ) );
		/**
		 * Same alert, for channels such as Slack (the Pro build listens; the free build sends email only).
		 * Called with the lines before the footer, which has the admin link.
		 */
		do_action( 'tadrik_safe_updates_alert', $subject, $body );
		return $sent;
	}

	/**
	 * "Name old -> new" lines.
	 *
	 * @param array $items Items.
	 * @return array
	 */
	private static function item_lines( array $items ) {
		$out = array();
		foreach ( $items as $item ) {
			$out[] = '- ' . $item['name'] . ' ' . $item['old_version'] . ' -> ' . ( '' !== (string) $item['new_version'] ? $item['new_version'] : '?' );
		}
		return $out;
	}

	/**
	 * "Check: detail" lines.
	 *
	 * @param array $broken Broken checks.
	 * @return array
	 */
	private static function broken_lines( array $broken ) {
		$out = array();
		foreach ( $broken as $row ) {
			$out[] = '- ' . Tadrik_Safe_Updates_Settings::label( $row['check'] ) . ': ' . $row['detail'];
		}
		return $out;
	}

	/**
	 * Comma list of item names.
	 *
	 * @param array $items Items.
	 * @return string
	 */
	private static function names( array $items ) {
		return implode( ', ', wp_list_pluck( $items, 'name' ) );
	}

	/**
	 * Site name for subjects.
	 *
	 * @return string
	 */
	private static function site() {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}
}
