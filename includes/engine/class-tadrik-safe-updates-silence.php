<?php
/**
 * When has the store been quiet for too long? Plain PHP, no WordPress.
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * "No orders in N hours" rule.
 */
final class Tadrik_Safe_Updates_Silence {

	const MAX_HOURS = 720;

	/**
	 * Hours from a form: 0 (off) to MAX_HOURS.
	 *
	 * @param mixed $raw Input.
	 * @return int
	 */
	public static function hours( $raw ) {
		return is_scalar( $raw ) ? min( self::MAX_HOURS, max( 0, (int) $raw ) ) : 0;
	}

	/**
	 * Where the quiet period started: the newest order, or the moment the alert was turned on if later.
	 *
	 * @param int $last_order Time of the newest order, 0 when there is none.
	 * @param int $watching   Time the alert was turned on.
	 * @return int
	 */
	public static function since( $last_order, $watching ) {
		return max( (int) $last_order, (int) $watching );
	}

	/**
	 * Whether to email now. One email per quiet period: the next one needs a newer order first.
	 *
	 * @param int $hours      Chosen hours; 0 is off.
	 * @param int $now        Current time.
	 * @param int $since      Start of the quiet period.
	 * @param int $alerted_at When the last alert went out, 0 for never.
	 * @return bool
	 */
	public static function due( $hours, $now, $since, $alerted_at ) {
		if ( $hours <= 0 || $since <= 0 || $alerted_at > $since ) {
			return false;
		}
		return $now - $since >= $hours * 3600;
	}
}
