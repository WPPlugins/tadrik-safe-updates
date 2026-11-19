<?php
/**
 * The test payment method. It exists only inside a checkout test request and takes no money:
 * the order stays "Pending payment" and is deleted seconds later.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Tadrik_Safe_Updates_Gateway' ) && class_exists( 'WC_Payment_Gateway' ) ) {

	/**
	 * Test payment method.
	 */
	class Tadrik_Safe_Updates_Gateway extends WC_Payment_Gateway {

		/**
		 * Set up the method.
		 */
		public function __construct() {
			$this->id                 = Tadrik_Safe_Updates_Probe_Mode::GATEWAY;
			$this->method_title       = __( 'Safe Updates test payment', 'tadrik-safe-updates' );
			$this->method_description = __( 'Used only by Tadrik Safe Updates checkout tests. Takes no money.', 'tadrik-safe-updates' );
			$this->title              = $this->method_title;
			$this->description        = '';
			$this->has_fields         = false;
			$this->enabled            = 'yes';
			$this->supports           = array( 'products' );
		}

		/**
		 * Available only to a checkout test request.
		 *
		 * @return bool
		 */
		public function is_available() {
			return Tadrik_Safe_Updates_Probe_Mode::active();
		}

		/**
		 * Accept the order without taking payment; it stays "Pending payment".
		 *
		 * @param int $order_id Order id.
		 * @return array
		 */
		public function process_payment( $order_id ) {
			return array(
				'result'   => 'success',
				'redirect' => '',
			);
		}
	}
}
