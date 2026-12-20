<?php
/**
 * The reminder email's subject, heading and body. Plain PHP, no WordPress: every text comes in
 * already translated, and everything that goes out in HTML is escaped here.
 *
 * @package Tadrik_Payment_Recovery
 */

defined( 'ABSPATH' ) || exit;

/**
 * Email builder.
 */
final class Tadrik_Payment_Recovery_Email {

	const PLACEHOLDERS = array( 'first_name', 'site_title', 'order_number', 'order_total' );

	/**
	 * Build the email.
	 *
	 * @param array $d Data (see SPEC.md). Optional: 'color' and 'color_text' for the button.
	 * @return array subject, heading, html, text.
	 */
	public static function build( array $d ) {
		$subject = self::fill( self::str( $d, 'subject' ), $d );
		$heading = self::fill( self::str( $d, 'heading' ), $d );
		$intro   = self::fill_lines( self::str( $d, 'intro' ), $d );

		$pay_url    = self::url( self::str( $d, 'pay_url' ) );
		$cancel_url = self::url( self::str( $d, 'cancel_url' ) );
		$items      = isset( $d['items'] ) && is_array( $d['items'] ) ? $d['items'] : array();
		$color      = preg_match( '/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', self::str( $d, 'color' ) ) ? self::str( $d, 'color' ) : '#2271b1';
		$color_text = preg_match( '/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', self::str( $d, 'color_text' ) ) ? self::str( $d, 'color_text' ) : '#ffffff';

		$html = '';
		$text = array();

		// Intro: blank lines split paragraphs, single newlines are line breaks.
		$paragraphs = preg_split( '/\n\s*\n/', $intro );
		foreach ( $paragraphs as $para ) {
			$para = trim( $para );
			if ( '' === $para ) {
				continue;
			}
			$lines = array_map( 'trim', explode( "\n", $para ) );
			$html .= '<p>' . implode( '<br>', array_map( array( __CLASS__, 'esc' ), $lines ) ) . '</p>';
			$text[] = implode( "\n", $lines );
		}

		// The order lines and total.
		if ( $items ) {
			$cell  = 'padding:8px 0;border-bottom:1px solid #e5e5e5;';
			$html .= '<table cellspacing="0" cellpadding="0" border="0" style="width:100%;border-collapse:collapse;margin:0 0 16px;">';
			$rows  = array();
			foreach ( $items as $item ) {
				$label  = self::str( $item, 'name' ) . ' × ' . ( isset( $item['qty'] ) ? (int) $item['qty'] : 1 );
				$total  = self::str( $item, 'total' );
				$html  .= '<tr><td style="' . $cell . 'text-align:left;">' . self::esc( $label ) . '</td><td style="' . $cell . 'text-align:right;white-space:nowrap;">' . self::esc( $total ) . '</td></tr>';
				$rows[] = $label . ': ' . $total;
			}
			$total_label = self::str( $d, 'total_label' );
			$order_total = self::str( $d, 'order_total' );
			$html       .= '<tr><th style="padding:8px 0;text-align:left;">' . self::esc( $total_label ) . '</th><th style="padding:8px 0;text-align:right;white-space:nowrap;">' . self::esc( $order_total ) . '</th></tr>';
			$html       .= '</table>';
			$rows[]      = $total_label . ': ' . $order_total;
			$text[]      = implode( "\n", $rows );
		}

		foreach ( array( 'alt_text', 'discount_text' ) as $key ) {
			$extra = trim( self::str( $d, $key ) );
			if ( '' !== $extra ) {
				$html  .= '<p>' . self::esc( $extra ) . '</p>';
				$text[] = $extra;
			}
		}

		if ( '' !== $pay_url ) {
			$button = self::str( $d, 'button' );
			$html  .= '<p style="margin:24px 0;"><a href="' . self::esc( $pay_url ) . '" style="display:inline-block;padding:12px 24px;background-color:' . $color . ';color:' . $color_text . ';text-decoration:none;font-weight:bold;border-radius:4px;">' . self::esc( $button ) . '</a></p>';
			$text[] = $button . ': ' . $pay_url;
		}

		if ( '' !== $cancel_url ) {
			$cancel = self::str( $d, 'cancel_text' );
			$html  .= '<p style="font-size:13px;"><a href="' . self::esc( $cancel_url ) . '">' . self::esc( $cancel ) . '</a></p>';
			$text[] = $cancel . ': ' . $cancel_url;
		}

		return array(
			'subject' => $subject,
			'heading' => $heading,
			'html'    => $html,
			'text'    => implode( "\n\n", $text ),
		);
	}

	/**
	 * Replace the placeholders in a one-line text and tidy it.
	 *
	 * @param string $template Text with {placeholders}.
	 * @param array  $d        Data.
	 * @return string
	 */
	private static function fill( $template, array $d ) {
		return self::tidy( self::replace( $template, $d ) );
	}

	/**
	 * Replace the placeholders in a text of several lines and tidy each line.
	 *
	 * @param string $template Text with {placeholders}.
	 * @param array  $d        Data.
	 * @return string
	 */
	private static function fill_lines( $template, array $d ) {
		$lines = explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", self::replace( $template, $d ) ) );
		return implode( "\n", array_map( array( __CLASS__, 'tidy' ), $lines ) );
	}

	/**
	 * Swap {placeholders} for values.
	 *
	 * @param string $template Text.
	 * @param array  $d        Data.
	 * @return string
	 */
	private static function replace( $template, array $d ) {
		$map = array();
		foreach ( self::PLACEHOLDERS as $key ) {
			$map[ '{' . $key . '}' ] = self::str( $d, $key );
		}
		return strtr( $template, $map );
	}

	/**
	 * No space before a comma, single spaces, trimmed.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function tidy( $s ) {
		$s = preg_replace( '/[ \t]+,/', ',', $s );
		$s = preg_replace( '/[ \t]{2,}/', ' ', $s );
		return trim( $s );
	}

	/**
	 * Keep http(s) URLs only.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function url( $url ) {
		$url = trim( $url );
		return preg_match( '#^https?://[^\s"<>]+$#i', $url ) ? $url : '';
	}

	/**
	 * A string from the data.
	 *
	 * @param array  $d   Data.
	 * @param string $key Key.
	 * @return string
	 */
	private static function str( array $d, $key ) {
		return isset( $d[ $key ] ) && is_scalar( $d[ $key ] ) ? (string) $d[ $key ] : '';
	}

	/**
	 * Escape for HTML text and attributes.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function esc( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}
}
