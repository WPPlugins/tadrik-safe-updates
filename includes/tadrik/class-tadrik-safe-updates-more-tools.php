<?php
/**
 * "More Tadrik tools": the tab and the small box, the same in every Tadrik plugin.
 *
 * Static list (stamped from product/wp-template/tools.json). No remote request, no remote image,
 * no tracking, no admin notice. It only prints on this plugin's own settings page: the tab, and
 * the box under the first tab. Every link carries ?src=<this plugin> so tadrik.com can tell which
 * plugin sent the visit (a plain query string on a link the user clicks, nothing more).
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lists the other Tadrik plugins.
 */
final class Tadrik_Safe_Updates_More_Tools {

	/** This plugin's slug and its ?src= code. */
	const SLUG = 'tadrik-safe-updates';
	const SRC  = 'su';

	/** Tadrik Care, for agencies and freelancers who run client stores. */
	const CARE_URL = 'https://tadrik.com/agencies/care/';

	/**
	 * The tools: slug, name, one line, page on tadrik.com, the constant that is defined when
	 * the tool is active, and whether it is listed on WordPress.org.
	 *
	 * @return array
	 */
	public static function tools() {
		return array(
			array(
				'slug'     => 'tadrik-po-inbox',
				'name'     => 'Tadrik Inbox',
				'line'     => __( 'Turns emailed purchase orders into draft WooCommerce orders.', 'tadrik-safe-updates' ),
				'url'      => 'https://tadrik.com/inbox/',
				'constant' => 'TADRIK_PO_INBOX_VERSION',
				'listed'   => true,
			),
			array(
				'slug'     => 'tadrik-checkout-rules',
				'name'     => 'Tadrik Checkout Rules',
				'line'     => __( 'Hide, rename or reorder payment and shipping methods by rule.', 'tadrik-safe-updates' ),
				'url'      => 'https://tadrik.com/checkout-rules/',
				'constant' => 'TADRIK_CHECKOUT_RULES_VERSION',
				'listed'   => true,
			),
			array(
				'slug'     => 'tadrik-stock-digest',
				'name'     => 'Tadrik Stock Digest',
				'line'     => __( 'One daily or weekly low-stock email.', 'tadrik-safe-updates' ),
				'url'      => 'https://tadrik.com/stock-digest/',
				'constant' => 'TADRIK_STOCK_DIGEST_VERSION',
				'listed'   => true,
			),
			array(
				'slug'     => 'tadrik-safe-updates',
				'name'     => 'Tadrik Monitor',
				'line'     => __( 'Tests checkout after every update, rolls back what breaks, and can email customers a link to finish a failed payment.', 'tadrik-safe-updates' ),
				'url'      => 'https://tadrik.com/safe-updates/',
				'constant' => 'TADRIK_SAFE_UPDATES_VERSION',
				'listed'   => false,
			),
		);
	}

	/**
	 * The tools other than this plugin.
	 *
	 * @return array
	 */
	public static function others() {
		$others = array();
		foreach ( self::tools() as $tool ) {
			if ( self::SLUG !== $tool['slug'] ) {
				$others[] = $tool;
			}
		}
		return $others;
	}

	/**
	 * A tadrik.com address with this plugin's source code on it.
	 *
	 * @param string $url Address without a query string.
	 * @return string
	 */
	public static function link( $url ) {
		return $url . '?src=' . rawurlencode( self::SRC );
	}

	/**
	 * The Tadrik Care address with this plugin's source code on it.
	 *
	 * @return string
	 */
	public static function care_link() {
		return self::link( self::CARE_URL );
	}

	/**
	 * Whether the box belongs under this tab: the first tab of the page, never the tools tab.
	 *
	 * @param string $current Tab being shown.
	 * @param string $first   First tab of the page.
	 * @return bool
	 */
	public static function box_on_tab( $current, $first ) {
		return 'tools' !== $current && $current === $first;
	}

	/**
	 * One line about Tadrik Care, in a paragraph of its own.
	 *
	 * @param string $lead Sentence in front of the link.
	 * @param string $text Link text.
	 */
	private static function care_paragraph( $lead, $text ) {
		echo '<p>' . esc_html( $lead ) . ' <a href="' . esc_url( self::care_link() ) . '" target="_blank" rel="noopener">' . esc_html( $text ) . '</a></p>';
	}

	/**
	 * Print the long Care line (for the page of a tool whose job agencies hand to someone else).
	 */
	public static function render_care_line() {
		self::care_paragraph(
			__( 'Looking after many client stores?', 'tadrik-safe-updates' ),
			__( 'Tadrik Care runs this for you, under your brand →', 'tadrik-safe-updates' )
		);
	}

	/**
	 * Print the small box: the other tools, one line each, and one line for agencies.
	 */
	public static function render_box() {
		echo '<div class="card tadrik-more-tools-box">';
		echo '<h2 class="title">' . esc_html__( 'More Tadrik tools', 'tadrik-safe-updates' ) . '</h2>';
		echo '<ul>';
		foreach ( self::others() as $tool ) {
			echo '<li><a href="' . esc_url( self::link( $tool['url'] ) ) . '" target="_blank" rel="noopener">' . esc_html( $tool['name'] ) . '</a> &ndash; ' . esc_html( $tool['line'] ) . '</li>';
		}
		echo '</ul>';
		self::care_paragraph( __( 'Run client stores?', 'tadrik-safe-updates' ), __( 'Tadrik Care →', 'tadrik-safe-updates' ) );
		echo '</div>';
	}

	/**
	 * Print the page content (inside the plugin's tab).
	 */
	public static function render() {
		add_thickbox();
		wp_register_style( 'tadrik-safe-updates-more-tools', false, array(), TADRIK_SAFE_UPDATES_VERSION );
		wp_enqueue_style( 'tadrik-safe-updates-more-tools' );
		wp_add_inline_style(
			'tadrik-safe-updates-more-tools',
			'.tadrik-tools{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px;margin:16px 0}'
			. '.tadrik-tools .card{margin:0;max-width:none;display:flex;flex-direction:column;gap:8px}'
			. '.tadrik-tools .card h3{margin:0}.tadrik-tools .card p{margin:0;flex:1}'
			. '.tadrik-tools .tadrik-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}'
		);

		echo '<p>' . esc_html__( 'Small tools for WooCommerce stores, one job each. One support address for all of them: hello@tadrik.com.', 'tadrik-safe-updates' ) . '</p>';
		echo '<div class="tadrik-tools">';

		foreach ( self::others() as $tool ) {
			self::render_tool( $tool );
		}

		echo '</div>';
		self::care_paragraph( __( 'Run client stores?', 'tadrik-safe-updates' ), __( 'Tadrik Care →', 'tadrik-safe-updates' ) );
		echo '<p><a href="' . esc_url( self::link( 'https://tadrik.com/' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'tadrik.com', 'tadrik-safe-updates' ) . '</a></p>';
	}

	/**
	 * Print one tool card.
	 *
	 * @param array $tool One entry of tools().
	 */
	private static function render_tool( $tool ) {
		$installed = defined( $tool['constant'] );

		echo '<div class="card"><h3>' . esc_html( $tool['name'] ) . '</h3>';
		echo '<p>' . esc_html( $tool['line'] ) . '</p>';
		echo '<div class="tadrik-actions">';

		if ( $installed ) {
			echo '<strong>' . esc_html__( 'Installed', 'tadrik-safe-updates' ) . '</strong>';
		} elseif ( $tool['listed'] && current_user_can( 'install_plugins' ) ) {
			$modal = add_query_arg(
				array(
					'tab'       => 'plugin-information',
					'plugin'    => $tool['slug'],
					'TB_iframe' => 'true',
					'width'     => 600,
					'height'    => 550,
				),
				admin_url( 'plugin-install.php' )
			);
			echo '<a class="button button-primary thickbox open-plugin-details-modal" href="' . esc_url( $modal ) . '" aria-label="' . esc_attr(
				/* translators: %s: plugin name. */
				sprintf( __( 'Get %s free', 'tadrik-safe-updates' ), $tool['name'] )
			) . '">' . esc_html__( 'Get it free', 'tadrik-safe-updates' ) . '</a>';
		}

		echo '<a href="' . esc_url( self::link( $tool['url'] ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn more', 'tadrik-safe-updates' ) . '</a>';

		echo '</div></div>';
	}
}
