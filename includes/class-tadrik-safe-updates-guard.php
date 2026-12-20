<?php
/**
 * Watches plugin and theme updates: a copy and a "before" test just before, a test just after,
 * and the copy put back when checkout broke.
 *
 * Covers updates from the Plugins and Updates screens (one or many at once), WordPress's
 * automatic background updates, and WP-CLI. WordPress core and translation updates are not
 * touched.
 *
 * The "before" test: a fresh one when the store can answer (automatic updates, single updates);
 * during a bulk update WordPress shows its maintenance page, so the last stored test is used
 * (refreshed daily and whenever the Plugins, Themes or Updates screen is opened).
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Update guard.
 */
final class Tadrik_Safe_Updates_Guard {

	const CRON_DAILY    = 'tadrik_safe_updates_daily';
	const CRON_BASELINE = 'tadrik_safe_updates_baseline';

	/**
	 * Items of the update running in this request, by key.
	 *
	 * @var array
	 */
	private $batch = array();

	/**
	 * The "before" test for this request; false until looked up, null when there is none.
	 *
	 * @var array|null|false
	 */
	private $baseline = false;

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'pre_auto_update', array( $this, 'before_auto_update' ), 10, 1 );
		add_filter( 'upgrader_pre_install', array( $this, 'before_install' ), 5, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'after_update' ), 100, 2 );

		// A version that broke checkout here is never installed by an automatic update. A manual update
		// is allowed (it is tested and rolled back again if it still breaks checkout), with a warning.
		add_filter( 'auto_update_plugin', array( $this, 'no_auto_update_plugin' ), 999, 2 );
		add_filter( 'auto_update_theme', array( $this, 'no_auto_update_theme' ), 999, 2 );
		add_action( 'load-plugins.php', array( $this, 'add_update_warnings' ) );

		add_action( self::CRON_DAILY, array( $this, 'daily' ) );
		add_action( self::CRON_BASELINE, array( $this, 'refresh_baseline' ) );
		foreach ( array( 'load-plugins.php', 'load-themes.php', 'load-update-core.php' ) as $screen ) {
			add_action( $screen, array( $this, 'maybe_schedule_baseline' ) );
		}
	}

	/**
	 * Whether protection is on and possible.
	 *
	 * @return bool
	 */
	public static function protecting() {
		$settings = Tadrik_Safe_Updates_Settings::get();
		return ! empty( $settings['enabled'] );
	}

	/**
	 * Automatic updates run one item at a time, with the store up: take a fresh "before" test.
	 *
	 * @param string $type 'plugin', 'theme', 'core' or 'translation'.
	 */
	public function before_auto_update( $type ) {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || ! self::protecting() ) {
			return;
		}
		if ( false === $this->baseline ) {
			$this->baseline = $this->fresh_baseline();
		}
	}

	/**
	 * Just before WordPress replaces an item's files: note it, and copy it when it may be rolled back.
	 *
	 * @param bool|WP_Error $response   Upgrader's answer so far.
	 * @param array         $hook_extra What is being installed.
	 * @return bool|WP_Error
	 */
	public function before_install( $response, $hook_extra ) {
		if ( is_wp_error( $response ) || ! self::protecting() ) {
			return $response;
		}
		$item = $this->describe( is_array( $hook_extra ) ? $hook_extra : array() );
		if ( null === $item ) {
			return $response;
		}

		if ( false === $this->baseline ) {
			$this->baseline = $this->fresh_baseline();
		}

		$own = plugin_basename( TADRIK_SAFE_UPDATES_FILE );
		if ( Tadrik_Safe_Updates_Policy::can_roll_back( $item['type'], $item['file'], $own ) ) {
			$zip = Tadrik_Safe_Updates_Backup::make( $item );
			if ( is_wp_error( $zip ) ) {
				$settings = Tadrik_Safe_Updates_Settings::get();
				if ( ! empty( $settings['cancel_without_backup'] ) && Tadrik_Safe_Updates_Backup::available() ) {
					Tadrik_Safe_Updates_Settings::add_log(
						array(
							'time'   => time(),
							'items'  => array( $item ),
							'status' => 'cancelled',
							'action' => 'cancelled',
							'broken' => array(),
							'note'   => $zip->get_error_message(),
						)
					);
					return new WP_Error(
						'tadrik_safe_updates_no_backup',
						/* translators: %s: reason. */
						sprintf( __( 'Tadrik Safe Updates stopped this update because it could not save a copy of the current version first (%s). Nothing was changed.', 'tadrik-safe-updates' ), $zip->get_error_message() )
					);
				}
			} else {
				$item['backup'] = $zip;
			}
		}

		$key                 = Tadrik_Safe_Updates_Policy::key( $item['type'], 'plugin' === $item['type'] ? $item['file'] : $item['slug'] );
		$this->batch[ $key ] = $item;
		return $response;
	}

	/**
	 * After WordPress finished an update: test, and roll back when checkout broke.
	 *
	 * @param WP_Upgrader $upgrader   Upgrader.
	 * @param array       $hook_extra What was done.
	 */
	public function after_update( $upgrader, $hook_extra ) {
		if ( empty( $this->batch ) ) {
			return;
		}
		$batch       = $this->batch;
		$this->batch = array();
		$baseline    = is_array( $this->baseline ) ? $this->baseline : null;

		foreach ( $batch as $key => $item ) {
			$batch[ $key ]['new_version'] = $this->version_on_disk( $item );
		}

		$reactivated = $this->reactivate_for_test( $batch );
		$after       = Tadrik_Safe_Updates_Runner::run();
		$verdict     = Tadrik_Safe_Updates_Verdict::compare( $baseline, $after );

		$entry = array(
			'time'   => time(),
			'items'  => array(),
			'status' => $verdict['status'],
			'broken' => $verdict['broken'],
			'action' => 'none',
			'reason' => $verdict['reason'],
		);

		$next_baseline = null;
		if ( Tadrik_Safe_Updates_Verdict::FAIL === $verdict['status'] ) {
			$targets = Tadrik_Safe_Updates_Policy::rollback_targets( $batch );
			if ( empty( $targets ) ) {
				$entry['action'] = 'alert_only';
				Tadrik_Safe_Updates_Settings::set_state( 'last', $after );
			} else {
				$errors  = array();
				$blocked = Tadrik_Safe_Updates_Settings::blocked();
				foreach ( $targets as $key => $item ) {
					$result = Tadrik_Safe_Updates_Backup::restore( $item );
					if ( is_wp_error( $result ) ) {
						$errors[ $key ] = $item['name'] . ': ' . $result->get_error_message();
						continue;
					}
					$batch[ $key ]['restored'] = true;
					$blocked                   = Tadrik_Safe_Updates_Policy::block( $blocked, $item['type'], 'plugin' === $item['type'] ? $item['file'] : $item['slug'], $item['name'], $batch[ $key ]['new_version'], time() );
				}
				Tadrik_Safe_Updates_Settings::save_blocked( $blocked );

				$again                   = Tadrik_Safe_Updates_Runner::run();
				$second                  = Tadrik_Safe_Updates_Verdict::compare( $baseline, $again );
				$entry['action']         = empty( $errors ) ? 'rolled_back' : 'rollback_partial';
				$entry['after_rollback'] = $second['status'];
				$entry['errors']         = array_values( $errors );
				Tadrik_Safe_Updates_Settings::set_state( 'last', $again );
				if ( Tadrik_Safe_Updates_Verdict::PASS === $second['status'] ) {
					$next_baseline = $again;
				}
			}
		} else {
			Tadrik_Safe_Updates_Settings::set_state( 'last', $after );
			if ( Tadrik_Safe_Updates_Verdict::PASS === $verdict['status'] ) {
				$next_baseline = $after;
			} elseif ( null === $baseline && Tadrik_Safe_Updates_Verdict::usable_baseline( $after, time(), Tadrik_Safe_Updates_Settings::BASELINE_MAX_AGE ) ) {
				// First test ever: nothing to compare with, but it becomes the "before" for next time.
				$next_baseline = $after;
			}
		}

		$this->deactivate_again( $reactivated );

		foreach ( $batch as $key => $item ) {
			// The copy is no longer needed once the update passed or the copy was put back.
			if ( ! empty( $item['backup'] ) && ( Tadrik_Safe_Updates_Verdict::FAIL !== $verdict['status'] || ! empty( $item['restored'] ) ) ) {
				Tadrik_Safe_Updates_Backup::delete( $item['backup'] );
			}
			unset( $item['dir'], $item['backup'] );
			$entry['items'][] = $item;
		}

		if ( null !== $next_baseline ) {
			Tadrik_Safe_Updates_Settings::set_state( 'baseline', $next_baseline );
		}
		Tadrik_Safe_Updates_Settings::add_log( $entry );

		if ( Tadrik_Safe_Updates_Verdict::FAIL === $verdict['status'] ) {
			Tadrik_Safe_Updates_Notifier::update_broke( $entry );
		} elseif ( Tadrik_Safe_Updates_Verdict::INCONCLUSIVE === $verdict['status'] && ( empty( $after['reached'] ) || empty( Tadrik_Safe_Updates_Verdict::passed( $after ) ) ) ) {
			// The store could not test itself (blocked loopback, password-protected staging): say so, at most once a day.
			$state = Tadrik_Safe_Updates_Settings::state();
			if ( empty( $state['untested_alerted'] ) || (int) $state['untested_alerted'] < time() - DAY_IN_SECONDS ) {
				Tadrik_Safe_Updates_Notifier::could_not_test( $entry );
				Tadrik_Safe_Updates_Settings::set_state( 'untested_alerted', time() );
			}
		}

		// The next item of an automatic update run compares with the store as it is now.
		$this->baseline = null !== $next_baseline ? $next_baseline : false;
	}

	/**
	 * No automatic update to a plugin version that broke checkout here.
	 *
	 * @param bool|null $update Whether to update.
	 * @param object    $item   Update offer.
	 * @return bool|null
	 */
	public function no_auto_update_plugin( $update, $item ) {
		$file    = is_object( $item ) && isset( $item->plugin ) ? (string) $item->plugin : '';
		$version = is_object( $item ) && isset( $item->new_version ) ? (string) $item->new_version : '';
		return ( '' !== $file && Tadrik_Safe_Updates_Policy::is_blocked( Tadrik_Safe_Updates_Settings::blocked(), 'plugin', $file, $version ) ) ? false : $update;
	}

	/**
	 * No automatic update to a theme version that broke checkout here.
	 *
	 * @param bool|null $update Whether to update.
	 * @param object    $item   Update offer.
	 * @return bool|null
	 */
	public function no_auto_update_theme( $update, $item ) {
		$theme   = is_object( $item ) && isset( $item->theme ) ? (string) $item->theme : '';
		$version = is_object( $item ) && isset( $item->new_version ) ? (string) $item->new_version : '';
		return ( '' !== $theme && Tadrik_Safe_Updates_Policy::is_blocked( Tadrik_Safe_Updates_Settings::blocked(), 'theme', $theme, $version ) ) ? false : $update;
	}

	/**
	 * On the Plugins screen: a warning under each update to a version that broke checkout here.
	 */
	public function add_update_warnings() {
		foreach ( array_keys( Tadrik_Safe_Updates_Settings::blocked() ) as $key ) {
			if ( 0 === strpos( $key, 'plugin:' ) ) {
				add_action( 'in_plugin_update_message-' . substr( $key, 7 ), array( $this, 'update_warning' ), 10, 1 );
			}
		}
	}

	/**
	 * The warning text, when the offered version is the blocked one.
	 *
	 * @param array $data Plugin data with 'plugin' and 'new_version'.
	 */
	public function update_warning( $data ) {
		$file    = isset( $data['plugin'] ) ? (string) $data['plugin'] : '';
		$version = isset( $data['new_version'] ) ? (string) $data['new_version'] : '';
		if ( '' === $file || ! Tadrik_Safe_Updates_Policy::is_blocked( Tadrik_Safe_Updates_Settings::blocked(), 'plugin', $file, $version ) ) {
			return;
		}
		echo ' <strong>' . esc_html__( 'Tadrik Safe Updates: this version broke checkout on this store and was rolled back. It is not installed automatically. If you update by hand, it is tested again and rolled back if checkout still breaks.', 'tadrik-safe-updates' ) . '</strong>';
	}

	/**
	 * Daily: clean up, then test checkout and email when something that worked stopped working.
	 */
	public function daily() {
		Tadrik_Safe_Updates_Runner::sweep_orders();
		self::delete_token_options( false );
		Tadrik_Safe_Updates_Backup::prune( 14 * DAY_IN_SECONDS );
		Tadrik_Safe_Updates_Settings::save_blocked( Tadrik_Safe_Updates_Policy::prune_blocked( Tadrik_Safe_Updates_Settings::blocked(), time(), 60 * DAY_IN_SECONDS ) );

		$settings = Tadrik_Safe_Updates_Settings::get();
		if ( empty( $settings['enabled'] ) || empty( $settings['daily'] ) ) {
			return;
		}
		$run     = Tadrik_Safe_Updates_Runner::run();
		$verdict = $this->store_run( $run );
		$state   = Tadrik_Safe_Updates_Settings::state();
		$action  = Tadrik_Safe_Updates_Policy::daily_alert_action( $verdict['status'], empty( $state['daily_alerted'] ) ? 0 : (int) $state['daily_alerted'] );
		if ( 'alert' === $action ) {
			Tadrik_Safe_Updates_Notifier::daily_failed( $verdict['broken'] );
			Tadrik_Safe_Updates_Settings::set_state( 'daily_alerted', time() );
		} elseif ( 'recovered' === $action ) {
			Tadrik_Safe_Updates_Notifier::daily_recovered( (int) $state['daily_alerted'] );
			Tadrik_Safe_Updates_Settings::set_state( 'daily_alerted', null );
		}
	}

	/**
	 * Delete token options of test runs: expired ones (a run that died), or all of them.
	 *
	 * @param bool $all Delete all, not only expired ones.
	 */
	public static function delete_token_options( $all ) {
		global $wpdb;
		$like = $wpdb->esc_like( Tadrik_Safe_Updates_Probe_Mode::TOKEN_PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- options by prefix; there is no core function for this.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		foreach ( (array) $rows as $row ) {
			if ( $all || (int) $row->option_value < time() ) {
				delete_option( $row->option_name );
			}
		}
	}

	/**
	 * Background refresh of the stored "before" test.
	 */
	public function refresh_baseline() {
		if ( self::protecting() ) {
			$this->store_run( Tadrik_Safe_Updates_Runner::run() );
		}
	}

	/**
	 * On the Plugins, Themes and Updates screens: refresh the stored test in the background when it is
	 * older than 6 hours, so a bulk update has a recent "before".
	 */
	public function maybe_schedule_baseline() {
		if ( ! self::protecting() || wp_next_scheduled( self::CRON_BASELINE ) ) {
			return;
		}
		if ( ! Tadrik_Safe_Updates_Verdict::usable_baseline( Tadrik_Safe_Updates_Settings::baseline(), time(), 6 * HOUR_IN_SECONDS ) ) {
			wp_schedule_single_event( time(), self::CRON_BASELINE );
		}
	}

	/**
	 * Store a test run made outside an update. It becomes the new "before" unless it shows
	 * something broken compared with the current one (then the good one is kept to compare with).
	 *
	 * @param array $run Test run.
	 * @return array Verdict against the stored baseline.
	 */
	public function store_run( array $run ) {
		$baseline = Tadrik_Safe_Updates_Settings::baseline();
		$verdict  = Tadrik_Safe_Updates_Verdict::compare( $baseline, $run );
		Tadrik_Safe_Updates_Settings::set_state( 'last', $run );
		if ( Tadrik_Safe_Updates_Verdict::FAIL !== $verdict['status'] && Tadrik_Safe_Updates_Verdict::usable_baseline( $run, time(), Tadrik_Safe_Updates_Settings::BASELINE_MAX_AGE ) ) {
			Tadrik_Safe_Updates_Settings::set_state( 'baseline', $run );
		}
		return $verdict;
	}

	/**
	 * A fresh "before" test when the store can answer, else the stored one.
	 *
	 * @return array|null
	 */
	private function fresh_baseline() {
		// During a bulk update WordPress answers every request with its maintenance page.
		if ( ! file_exists( ABSPATH . '.maintenance' ) ) {
			$run = Tadrik_Safe_Updates_Runner::run();
			if ( Tadrik_Safe_Updates_Verdict::usable_baseline( $run, time(), Tadrik_Safe_Updates_Settings::BASELINE_MAX_AGE ) ) {
				$this->store_run( $run );
				return $run;
			}
		}
		return Tadrik_Safe_Updates_Settings::usable_baseline();
	}

	/**
	 * What is about to be updated, or null when it isn't a plugin or theme update.
	 *
	 * @param array $hook_extra Upgrader context.
	 * @return array|null
	 */
	private function describe( array $hook_extra ) {
		if ( ! empty( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) ) {
			$file = $hook_extra['plugin'];
			$path = WP_PLUGIN_DIR . '/' . $file;
			if ( ! file_exists( $path ) ) {
				return null;
			}
			if ( ! function_exists( 'get_plugin_data' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$data   = get_plugin_data( $path, false, false );
			$folder = dirname( $file );
			return array(
				'type'        => 'plugin',
				'file'        => $file,
				'slug'        => '.' === $folder ? basename( $file, '.php' ) : $folder,
				'dir'         => '.' === $folder ? '' : WP_PLUGIN_DIR . '/' . $folder,
				'name'        => '' !== (string) $data['Name'] ? (string) $data['Name'] : $file,
				'old_version' => (string) $data['Version'],
				'new_version' => '',
				'active'      => is_plugin_active( $file ),
				'backup'      => '',
			);
		}
		if ( ! empty( $hook_extra['theme'] ) && is_string( $hook_extra['theme'] ) ) {
			$theme = wp_get_theme( $hook_extra['theme'] );
			if ( ! $theme->exists() ) {
				return null;
			}
			return array(
				'type'        => 'theme',
				'file'        => '',
				'slug'        => $theme->get_stylesheet(),
				'dir'         => $theme->get_stylesheet_directory(),
				'name'        => (string) $theme->get( 'Name' ),
				'old_version' => (string) $theme->get( 'Version' ),
				'new_version' => '',
				'active'      => false,
				'backup'      => '',
			);
		}
		return null;
	}

	/**
	 * The version now on disk (headers read from the file, not WordPress's caches).
	 *
	 * @param array $item Item.
	 * @return string
	 */
	private function version_on_disk( array $item ) {
		if ( 'plugin' === $item['type'] ) {
			$path = WP_PLUGIN_DIR . '/' . $item['file'];
			if ( ! file_exists( $path ) ) {
				return '';
			}
			$data = get_file_data( $path, array( 'Version' => 'Version' ) );
		} else {
			$path = trailingslashit( (string) $item['dir'] ) . 'style.css';
			if ( ! file_exists( $path ) ) {
				return '';
			}
			$data = get_file_data( $path, array( 'Version' => 'Version' ) );
		}
		return (string) $data['Version'];
	}

	/**
	 * WordPress switches an active plugin off for a single (non-bulk, non-automatic) update and switches
	 * it on again in a later request. Switch it on for the test, so the test sees the new code.
	 *
	 * @param array $batch Items.
	 * @return array Plugin files switched on for the test.
	 */
	private function reactivate_for_test( array $batch ) {
		$files = array();
		foreach ( $batch as $item ) {
			if ( 'plugin' === $item['type'] && ! empty( $item['active'] ) && ! is_plugin_active( $item['file'] ) ) {
				$files[] = $item['file'];
			}
		}
		if ( $files ) {
			$active = (array) get_option( 'active_plugins', array() );
			update_option( 'active_plugins', array_values( array_unique( array_merge( $active, $files ) ) ) );
		}
		return $files;
	}

	/**
	 * Put back the "switched off" state WordPress expects for its own re-activation step.
	 *
	 * @param array $files Plugin files switched on for the test.
	 */
	private function deactivate_again( array $files ) {
		if ( $files ) {
			$active = (array) get_option( 'active_plugins', array() );
			update_option( 'active_plugins', array_values( array_diff( $active, $files ) ) );
		}
	}
}
