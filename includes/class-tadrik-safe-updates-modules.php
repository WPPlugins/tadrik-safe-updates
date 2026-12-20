<?php
/**
 * Modules inside Tadrik Monitor: Payment Recovery (the former separate plugin).
 *
 * A module is the code of a former separate plugin. It keeps that plugin's option and order-meta
 * names, so a store that used the separate plugin keeps its settings and its tagged orders.
 *
 * A module does not start when the separate plugin is active (the separate plugin goes first),
 * and it is switched on by default only when the store already has that plugin's saved settings.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Module loader.
 */
final class Tadrik_Safe_Updates_Modules {

	const OPTION      = 'tadrik_safe_updates_modules';
	const SAVE_ACTION = 'tadrik_safe_updates_save_modules';
	const TAB         = 'modules';

	/**
	 * Slugs of modules that were started in this request.
	 *
	 * @var array
	 */
	private static $started = array();

	/**
	 * Every module this build knows. Pro adds its own through the filter.
	 *
	 * Keys per module: label, description, constant (version constant of the separate plugin),
	 * option (the separate plugin's settings option), plugin (its name, for the notice).
	 *
	 * @return array
	 */
	public static function registry() {
		// boot() runs before init, where translating raises a notice; the texts are only shown later.
		$ready   = ! function_exists( 'did_action' ) || did_action( 'init' ) > 0;
		$modules = array(
			'payment-recovery' => array(
				'label'       => $ready ? __( 'Payment Recovery', 'tadrik-safe-updates' ) : 'Payment Recovery',
				'description' => ! $ready ? '' : __( 'Emails customers whose payment failed or was never finished a link that opens their order ready to pay, and keeps the order payable. Sends customer emails, so it stays off until you switch it on and turn reminders on in its settings.', 'tadrik-safe-updates' ),
				'constant'    => 'TADRIK_PAYMENT_RECOVERY_VERSION',
				'option'      => 'tadrik_payment_recovery_settings',
				'plugin'      => 'Tadrik Payment Recovery',
			),
		);

		$filtered = apply_filters( 'tadrik_safe_updates_module_registry', $modules );
		$out      = array();
		if ( is_array( $filtered ) ) {
			foreach ( $filtered as $slug => $def ) {
				$slug = sanitize_key( (string) $slug );
				if ( '' === $slug || ! is_array( $def ) || ! isset( $def['label'] ) ) {
					continue;
				}
				$out[ $slug ] = array_merge(
					array(
						'label'       => $slug,
						'description' => '',
						'constant'    => '',
						'option'      => '',
						'plugin'      => '',
					),
					$def
				);
			}
		}
		return $out;
	}

	/**
	 * Whether the separate plugin of a module is running (and so the module stays out of its way).
	 *
	 * A module started by this plugin sets its own flag constant, so it is never mistaken for the separate plugin.
	 *
	 * @param string $slug Module slug.
	 * @param array  $def  Module definition.
	 * @return bool
	 */
	public static function standalone_active( $slug, array $def ) {
		if ( '' === (string) $def['constant'] ) {
			return false;
		}
		return defined( $def['constant'] ) && ! defined( self::flag( $slug ) );
	}

	/**
	 * Name of the constant that marks a module as started by this plugin.
	 *
	 * @param string $slug Module slug.
	 * @return string
	 */
	public static function flag( $slug ) {
		return 'TADRIK_SAFE_UPDATES_MODULE_' . strtoupper( str_replace( '-', '_', $slug ) );
	}

	/**
	 * Saved on/off choices, slug => '1' or '0'.
	 *
	 * @return array
	 */
	private static function saved() {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Whether a module is switched on.
	 *
	 * An explicit choice wins. With none, a module is on only when the store already has the
	 * separate plugin's saved settings (so moving over changes nothing). A new store starts with every module off.
	 *
	 * @param string $slug Module slug.
	 * @param array  $def  Module definition.
	 * @return bool
	 */
	public static function is_enabled( $slug, array $def ) {
		$saved = self::saved();
		if ( array_key_exists( $slug, $saved ) ) {
			return '1' === (string) $saved[ $slug ];
		}
		return '' !== (string) $def['option'] && false !== get_option( $def['option'], false );
	}

	/**
	 * Start the enabled modules. Runs on plugins_loaded, priority 20.
	 */
	public static function boot() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		if ( is_admin() ) {
			add_filter( 'tadrik_safe_updates_tabs', array( __CLASS__, 'add_tab' ) );
			add_action( 'tadrik_safe_updates_render_tab_' . self::TAB, array( __CLASS__, 'render_tab' ) );
			add_action( 'admin_post_' . self::SAVE_ACTION, array( __CLASS__, 'handle_save' ) );
		}

		foreach ( self::registry() as $slug => $def ) {
			if ( self::standalone_active( $slug, $def ) || ! self::is_enabled( $slug, $def ) ) {
				continue;
			}
			if ( 'payment-recovery' === $slug ) {
				self::start_payment_recovery();
			} else {
				/**
				 * Start a module that is not part of the free build (the Pro build hooks in here).
				 *
				 * @param string $slug Module slug.
				 */
				do_action( 'tadrik_safe_updates_start_module', $slug );
			}
			if ( ! defined( self::flag( $slug ) ) ) {
				define( self::flag( $slug ), true );
			}
			self::$started[ $slug ] = true;
		}
	}

	/**
	 * Whether a module was started in this request.
	 *
	 * @param string $slug Module slug.
	 * @return bool
	 */
	public static function is_started( $slug ) {
		return isset( self::$started[ $slug ] );
	}

	/**
	 * A 15-minute schedule for the Payment Recovery scan (the separate plugin registered the same one).
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		if ( ! isset( $schedules['tadrik_payment_recovery_15min'] ) ) {
			$schedules['tadrik_payment_recovery_15min'] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 15 minutes (Tadrik Payment Recovery)', 'tadrik-safe-updates' ),
			);
		}
		return $schedules;
	}

	/**
	 * Start Payment Recovery.
	 */
	private static function start_payment_recovery() {
		$dir = TADRIK_SAFE_UPDATES_DIR . 'includes/modules/payment-recovery/includes/';

		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );

		$engine = glob( $dir . 'engine/class-*.php' );
		if ( $engine ) {
			sort( $engine );
			foreach ( $engine as $file ) {
				require_once $file;
			}
		}
		foreach ( array( 'menu', 'license', 'store', 'mailer', 'links', 'scanner', 'admin' ) as $part ) {
			$file = $dir . 'class-tadrik-payment-recovery-' . $part . '.php';
			if ( file_exists( $file ) ) {
				require_once $file;
			}
		}

		( new Tadrik_Payment_Recovery_Scanner() )->init();
		( new Tadrik_Payment_Recovery_Links() )->init();

		if ( is_admin() ) {
			$admin = new Tadrik_Payment_Recovery_Admin();
			$admin->init();
			add_filter( 'tadrik_safe_updates_tabs', array( __CLASS__, 'recovery_tabs' ) );
			add_action( 'tadrik_safe_updates_render_tab_' . Tadrik_Payment_Recovery_Menu::TAB_OVERVIEW, array( $admin, 'render_main_tab' ) );
			add_action( 'tadrik_safe_updates_render_tab_' . Tadrik_Payment_Recovery_Menu::TAB_SETTINGS, array( $admin, 'render_settings_tab' ) );
			add_action( 'tadrik_safe_updates_render_tab_' . Tadrik_Payment_Recovery_Menu::TAB_BREAKDOWN, array( __CLASS__, 'render_breakdown_tab' ) );
		}
	}

	/**
	 * The module's tabs on the Monitor page. The Pro build adds "Why payments fail" through the module's own filter.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public static function recovery_tabs( $tabs ) {
		$tabs[ Tadrik_Payment_Recovery_Menu::TAB_OVERVIEW ] = __( 'Payment recovery', 'tadrik-safe-updates' );
		$tabs[ Tadrik_Payment_Recovery_Menu::TAB_SETTINGS ] = __( 'Recovery settings', 'tadrik-safe-updates' );
		$own                                                  = apply_filters( 'tadrik_payment_recovery_tabs', array() );
		if ( is_array( $own ) && isset( $own['breakdown'] ) && is_string( $own['breakdown'] ) ) {
			$tabs[ Tadrik_Payment_Recovery_Menu::TAB_BREAKDOWN ] = $own['breakdown'];
		}
		return $tabs;
	}

	/**
	 * Print the Pro "Why payments fail" tab (the Pro build prints it on this action).
	 */
	public static function render_breakdown_tab() {
		do_action( 'tadrik_payment_recovery_render_tab_breakdown' );
	}

	/**
	 * Add the "Modules" tab.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public static function add_tab( $tabs ) {
		$tabs[ self::TAB ] = __( 'Modules', 'tadrik-safe-updates' );
		return $tabs;
	}

	/**
	 * Print the "Modules" tab.
	 */
	public static function render_tab() {
		if ( ! current_user_can( Tadrik_Safe_Updates_Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'tadrik-safe-updates' ), '', array( 'response' => 403 ) );
		}

		$saved = isset( $_GET['saved'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['saved'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Modules saved.', 'tadrik-safe-updates' ) . '</p></div>';
		}

		echo '<p>' . esc_html__( 'Tools that used to be separate Tadrik plugins. Each one is off until you switch it on (unless the store already used the old plugin), and keeps the settings of the old plugin.', 'tadrik-safe-updates' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '">';
		wp_nonce_field( self::SAVE_ACTION );
		echo '<table class="form-table" role="presentation"><tbody>';

		foreach ( self::registry() as $slug => $def ) {
			$standalone = self::standalone_active( $slug, $def );
			echo '<tr><th scope="row">' . esc_html( $def['label'] ) . '</th><td>';
			if ( $standalone ) {
				echo '<p>' . esc_html(
					sprintf(
						/* translators: %s: name of the separate plugin. */
						__( 'The separate plugin "%s" is active and is doing this job. Deactivate it to use the module here; its settings carry over.', 'tadrik-safe-updates' ),
						$def['plugin']
					)
				) . '</p>';
			} else {
				echo '<label><input type="checkbox" name="modules[' . esc_attr( $slug ) . ']" value="1"' . checked( self::is_enabled( $slug, $def ), true, false ) . '> ';
				echo esc_html__( 'On', 'tadrik-safe-updates' ) . '</label>';
				if ( '' !== (string) $def['description'] ) {
					echo '<p class="description">' . esc_html( $def['description'] ) . '</p>';
				}
			}
			echo '</td></tr>';
		}

		echo '</tbody></table>';
		submit_button( __( 'Save modules', 'tadrik-safe-updates' ) );
		echo '</form>';
	}

	/**
	 * Save the on/off choices (nonce and manage_woocommerce required).
	 */
	public static function handle_save() {
		if ( ! current_user_can( Tadrik_Safe_Updates_Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'tadrik-safe-updates' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::SAVE_ACTION );

		$posted = isset( $_POST['modules'] ) && is_array( $_POST['modules'] ) ? wp_unslash( $_POST['modules'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$saved  = self::saved();
		foreach ( self::registry() as $slug => $def ) {
			if ( self::standalone_active( $slug, $def ) ) {
				continue;
			}
			$saved[ $slug ] = isset( $posted[ $slug ] ) ? '1' : '0';
		}
		update_option( self::OPTION, $saved, false );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => Tadrik_Safe_Updates_Menu::SLUG,
					'tab'   => self::TAB,
					'saved' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
