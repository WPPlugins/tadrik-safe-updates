<?php
/**
 * The two screens (Status, Settings) and their form actions.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens.
 */
final class Tadrik_Safe_Updates_Admin {

	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_post_tadrik_safe_updates_save', array( $this, 'save' ) );
		add_action( 'admin_post_tadrik_safe_updates_test', array( $this, 'test_now' ) );
		add_action( 'admin_post_tadrik_safe_updates_unblock', array( $this, 'unblock' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Save settings.
	 */
	public function save() {
		$this->guard( 'tadrik_safe_updates_save' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in guard() above; cleaned field by field in Settings::save().
		$input = isset( $_POST['tsu'] ) && is_array( $_POST['tsu'] ) ? wp_unslash( $_POST['tsu'] ) : array();
		Tadrik_Safe_Updates_Settings::save( $input );
		$this->back( 'settings', 'saved' );
	}

	/**
	 * Run a checkout test now.
	 */
	public function test_now() {
		$this->guard( 'tadrik_safe_updates_test' );
		$guard   = Tadrik_Safe_Updates::instance()->part( 'guard' );
		$run     = Tadrik_Safe_Updates_Runner::run();
		$verdict = $guard ? $guard->store_run( $run ) : array( 'status' => '' );
		$this->back( 'main', 'tested-' . sanitize_key( $verdict['status'] ) );
	}

	/**
	 * Allow a blocked version again.
	 */
	public function unblock() {
		$this->guard( 'tadrik_safe_updates_unblock' );
		$key     = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard() above.
		$blocked = Tadrik_Safe_Updates_Settings::blocked();
		unset( $blocked[ $key ] );
		Tadrik_Safe_Updates_Settings::save_blocked( $blocked );
		$this->back( 'main', 'unblocked' );
	}

	/**
	 * Notice after an action, on our own page only.
	 */
	public function notice() {
		// Only reads which message to show; nothing is changed.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$done = isset( $_GET['tsu-done'] ) ? sanitize_key( wp_unslash( $_GET['tsu-done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( Tadrik_Safe_Updates_Menu::SLUG !== $page || '' === $done ) {
			return;
		}
		$messages = array(
			'saved'               => array( 'success', __( 'Settings saved.', 'tadrik-safe-updates' ) ),
			'unblocked'           => array( 'success', __( 'That version can be installed by automatic updates again.', 'tadrik-safe-updates' ) ),
			'tested-pass'         => array( 'success', __( 'Checkout test passed.', 'tadrik-safe-updates' ) ),
			'tested-fail'         => array( 'error', __( 'Checkout test found something that worked before and does not now. See below.', 'tadrik-safe-updates' ) ),
			'tested-inconclusive' => array( 'info', __( 'Checkout test finished. It is now the "before" that the next update is compared with.', 'tadrik-safe-updates' ) ),
		);
		if ( ! isset( $messages[ $done ] ) ) {
			return;
		}
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $done ][0] ), esc_html( $messages[ $done ][1] ) );
	}

	/**
	 * Status tab.
	 */
	public function render_status() {
		$settings = Tadrik_Safe_Updates_Settings::get();
		$state    = Tadrik_Safe_Updates_Settings::state();
		$last     = isset( $state['last'] ) && is_array( $state['last'] ) ? $state['last'] : null;
		$baseline = Tadrik_Safe_Updates_Settings::baseline();

		echo '<h2>' . esc_html__( 'Protection', 'tadrik-safe-updates' ) . '</h2>';
		if ( empty( $settings['enabled'] ) ) {
			echo '<p><strong>' . esc_html__( 'Off.', 'tadrik-safe-updates' ) . '</strong> ' . esc_html__( 'Updates run without a checkout test. Turn it on under Settings.', 'tadrik-safe-updates' ) . '</p>';
		} else {
			echo '<p><strong>' . esc_html__( 'On.', 'tadrik-safe-updates' ) . '</strong> ' . esc_html__( 'Every plugin and theme update is followed by a test order through your checkout. If something that worked before stops working, the previous version is put back and you get an email.', 'tadrik-safe-updates' ) . '</p>';
		}
		if ( ! Tadrik_Safe_Updates_Backup::available() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This server has no ZipArchive, so copies of the current version cannot be made and nothing can be rolled back. Updates are still tested and you are emailed when checkout breaks. Ask your host to enable the PHP zip extension.', 'tadrik-safe-updates' ) . '</p></div>';
		}

		echo '<h2>' . esc_html__( 'Last checkout test', 'tadrik-safe-updates' ) . '</h2>';
		if ( null === $last ) {
			echo '<p>' . esc_html__( 'No test yet. Run one now: it becomes the "before" that the next update is compared with.', 'tadrik-safe-updates' ) . '</p>';
		} else {
			/* translators: 1: date and time, 2: seconds. */
			echo '<p>' . esc_html( sprintf( __( 'Run %1$s, took %2$s seconds.', 'tadrik-safe-updates' ), $this->when( $last['time'] ), isset( $last['seconds'] ) ? $last['seconds'] : '?' ) ) . '</p>';
			$this->checks_table( $last );
			if ( ! empty( $last['payment_methods'] ) ) {
				/* translators: %s: payment method ids. */
				echo '<p>' . esc_html( sprintf( __( 'Payment methods offered at checkout: %s', 'tadrik-safe-updates' ), implode( ', ', $last['payment_methods'] ) ) ) . '</p>';
			}
		}
		if ( is_array( $baseline ) ) {
			/* translators: %s: date and time. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Updates are compared with the test of %s.', 'tadrik-safe-updates' ), $this->when( $baseline['time'] ) ) ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="tadrik_safe_updates_test">';
		wp_nonce_field( 'tadrik_safe_updates_test' );
		submit_button( __( 'Run a test now', 'tadrik-safe-updates' ), 'secondary', 'submit', false );
		echo '</form>';

		$blocked = Tadrik_Safe_Updates_Settings::blocked();
		if ( ! empty( $blocked ) ) {
			echo '<h2>' . esc_html__( 'Versions held back', 'tadrik-safe-updates' ) . '</h2>';
			echo '<p>' . esc_html__( 'These versions broke checkout here, so automatic updates skip them and the Plugins screen warns before a manual update. A newer version is updated and tested as usual.', 'tadrik-safe-updates' ) . '</p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Plugin or theme', 'tadrik-safe-updates' ) . '</th><th>' . esc_html__( 'Version', 'tadrik-safe-updates' ) . '</th><th>' . esc_html__( 'Since', 'tadrik-safe-updates' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $blocked as $key => $row ) {
				echo '<tr><td>' . esc_html( $row['name'] ) . '</td><td>' . esc_html( $row['version'] ) . '</td><td>' . esc_html( $this->when( $row['since'] ) ) . '</td><td>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				echo '<input type="hidden" name="action" value="tadrik_safe_updates_unblock"><input type="hidden" name="key" value="' . esc_attr( $key ) . '">';
				wp_nonce_field( 'tadrik_safe_updates_unblock' );
				submit_button( __( 'Allow again', 'tadrik-safe-updates' ), 'link', 'submit', false );
				echo '</form></td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Update log', 'tadrik-safe-updates' ) . '</h2>';
		$log = Tadrik_Safe_Updates_Settings::log();
		if ( empty( $log ) ) {
			echo '<p>' . esc_html__( 'No updates since Safe Updates was turned on.', 'tadrik-safe-updates' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'tadrik-safe-updates' ) . '</th><th>' . esc_html__( 'Updated', 'tadrik-safe-updates' ) . '</th><th>' . esc_html__( 'Result', 'tadrik-safe-updates' ) . '</th></tr></thead><tbody>';
		foreach ( $log as $entry ) {
			$items = array();
			foreach ( (array) $entry['items'] as $item ) {
				$items[] = $item['name'] . ' ' . $item['old_version'] . ' → ' . ( '' !== (string) $item['new_version'] ? $item['new_version'] : '?' );
			}
			echo '<tr><td>' . esc_html( $this->when( $entry['time'] ) ) . '</td><td>' . esc_html( implode( ', ', $items ) ) . '</td><td>' . esc_html( $this->outcome( $entry ) );
			foreach ( (array) $entry['broken'] as $row ) {
				echo '<br><small>' . esc_html( Tadrik_Safe_Updates_Settings::label( $row['check'] ) . ': ' . $row['detail'] ) . '</small>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Settings tab.
	 */
	public function render_settings() {
		$s = Tadrik_Safe_Updates_Settings::get();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="tadrik_safe_updates_save">';
		wp_nonce_field( 'tadrik_safe_updates_save' );
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Protection', 'tadrik-safe-updates' ) . '</th><td><label><input type="checkbox" name="tsu[enabled]" value="1"' . checked( ! empty( $s['enabled'] ), true, false ) . '> ' . esc_html__( 'Test checkout after every plugin and theme update, and roll back when it breaks', 'tadrik-safe-updates' ) . '</label></td></tr>';

		echo '<tr><th scope="row"><label for="tsu-emails">' . esc_html__( 'Alert emails', 'tadrik-safe-updates' ) . '</label></th><td><input type="text" class="regular-text" id="tsu-emails" name="tsu[emails]" value="' . esc_attr( $s['emails'] ) . '" placeholder="' . esc_attr( (string) get_option( 'admin_email' ) ) . '">';
		echo '<p class="description">' . esc_html__( 'Who is told when an update is rolled back. Several addresses: separate them with commas. Empty: the site admin email.', 'tadrik-safe-updates' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'No copy, no update', 'tadrik-safe-updates' ) . '</th><td><label><input type="checkbox" name="tsu[cancel_without_backup]" value="1"' . checked( ! empty( $s['cancel_without_backup'] ), true, false ) . '> ' . esc_html__( 'Stop an update when a copy of the current version cannot be saved first', 'tadrik-safe-updates' ) . '</label></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Daily test', 'tadrik-safe-updates' ) . '</th><td><label><input type="checkbox" name="tsu[daily]" value="1"' . checked( ! empty( $s['daily'] ), true, false ) . '> ' . esc_html__( 'Also test checkout once a day and email when something stopped working', 'tadrik-safe-updates' ) . '</label></td></tr>';

		echo '</tbody></table>';

		// Collapsed "More options": printed only when a feature has something to show.
		ob_start();
		do_action( 'tadrik_safe_updates_more_options' );
		$more = ob_get_clean();
		if ( '' !== trim( $more ) ) {
			echo '<details class="tsu-more"><summary><strong>' . esc_html__( 'More options', 'tadrik-safe-updates' ) . '</strong></summary>' . $more . '</details>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each feature escapes its own output.
		}
		submit_button( __( 'Save settings', 'tadrik-safe-updates' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'What the test does', 'tadrik-safe-updates' ) . '</h2>';
		echo '<p>' . esc_html__( 'It loads your home page, adds a hidden test item to a cart, opens the checkout page and places a test order through the same Store API the checkout block uses, paid with a test payment method that only exists inside the test. The order takes no money, sends no email and no webhook, and is deleted seconds later. Shoppers can never see or buy the test item.', 'tadrik-safe-updates' ) . '</p>';
		echo '<p>' . esc_html__( 'Not covered: errors that only show in the browser (JavaScript), and real card payments. WooCommerce itself is tested but never rolled back, because its updates change the database.', 'tadrik-safe-updates' ) . '</p>';
	}

	/**
	 * Table of a run's checks.
	 *
	 * @param array $run Test run.
	 */
	private function checks_table( array $run ) {
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>' . esc_html__( 'Check', 'tadrik-safe-updates' ) . '</th><th>' . esc_html__( 'Result', 'tadrik-safe-updates' ) . '</th><th>' . esc_html__( 'Detail', 'tadrik-safe-updates' ) . '</th></tr></thead><tbody>';
		foreach ( (array) $run['checks'] as $name => $check ) {
			echo '<tr><td>' . esc_html( Tadrik_Safe_Updates_Settings::label( $name ) ) . '</td><td>' . ( ! empty( $check['ok'] ) ? esc_html__( 'Passed', 'tadrik-safe-updates' ) : '<strong>' . esc_html__( 'Failed', 'tadrik-safe-updates' ) . '</strong>' ) . '</td><td>' . esc_html( $check['detail'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * A log entry's result in words.
	 *
	 * @param array $entry Entry.
	 * @return string
	 */
	private function outcome( array $entry ) {
		switch ( $entry['action'] ) {
			case 'rolled_back':
				return __( 'Checkout broke: rolled back', 'tadrik-safe-updates' ) . ( isset( $entry['after_rollback'] ) && 'pass' === $entry['after_rollback'] ? ', ' . __( 'checkout works again', 'tadrik-safe-updates' ) : ', ' . __( 'checkout still has a problem', 'tadrik-safe-updates' ) );
			case 'rollback_partial':
				return __( 'Checkout broke: partly rolled back', 'tadrik-safe-updates' );
			case 'alert_only':
				return __( 'Checkout broke: emailed (not rolled back)', 'tadrik-safe-updates' );
			case 'cancelled':
				return __( 'Update stopped: no copy could be saved', 'tadrik-safe-updates' ) . ( ! empty( $entry['note'] ) ? ' (' . $entry['note'] . ')' : '' );
		}
		if ( 'pass' === $entry['status'] ) {
			return __( 'Checkout works', 'tadrik-safe-updates' );
		}
		return __( 'Could not be compared (no earlier test)', 'tadrik-safe-updates' );
	}

	/**
	 * Date and time in the site's format and zone.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private function when( $time ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $time );
	}

	/**
	 * Capability and nonce check for a form action.
	 *
	 * @param string $action Nonce action.
	 */
	private function guard( $action ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'tadrik-safe-updates' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Back to a tab with a message.
	 *
	 * @param string $tab  Tab.
	 * @param string $done Message key.
	 */
	private function back( $tab, $done ) {
		wp_safe_redirect( add_query_arg( 'tsu-done', $done, Tadrik_Safe_Updates_Menu::url( $tab ) ) );
		exit;
	}
}
