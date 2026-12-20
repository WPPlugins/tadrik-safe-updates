<?php
/**
 * What may be rolled back, which versions WordPress must not offer again, and the update log.
 *
 * An updated item ("item") is an array:
 *   'type'        'plugin' or 'theme'
 *   'slug'        folder name
 *   'file'        plugin file relative to the plugins folder ('' for a theme)
 *   'name'        display name
 *   'old_version' version before the update
 *   'new_version' version after the update ('' until known)
 *   'backup'      path of the backup zip ('' when none was made)
 *
 * @package Tadrik_Safe_Updates
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rollback policy, blocked versions and log. Plain PHP.
 */
final class Tadrik_Safe_Updates_Policy {

	/**
	 * Plugins that are tested but never rolled back: WooCommerce changes its database on update,
	 * and putting old files back over a newer database can break more than it fixes.
	 */
	const NEVER_ROLL_BACK = array( 'woocommerce/woocommerce.php' );

	/**
	 * Whether an item may be backed up and rolled back.
	 *
	 * @param string $type     'plugin' or 'theme'.
	 * @param string $file     Plugin file ('' for a theme).
	 * @param string $own_file This plugin's own file, relative to the plugins folder.
	 * @return bool
	 */
	public static function can_roll_back( $type, $file, $own_file ) {
		if ( 'theme' === $type ) {
			return true;
		}
		if ( 'plugin' !== $type || '' === (string) $file ) {
			return false;
		}
		// A single-file plugin has no folder of its own to back up.
		if ( false === strpos( (string) $file, '/' ) ) {
			return false;
		}
		if ( (string) $file === (string) $own_file ) {
			return false;
		}
		return ! in_array( (string) $file, self::NEVER_ROLL_BACK, true );
	}

	/**
	 * The items of a batch that have a backup to restore.
	 *
	 * @param array $items Updated items.
	 * @return array
	 */
	public static function rollback_targets( array $items ) {
		$out = array();
		foreach ( $items as $key => $item ) {
			if ( is_array( $item ) && ! empty( $item['backup'] ) ) {
				$out[ $key ] = $item;
			}
		}
		return $out;
	}

	/**
	 * Key of an item in the blocked list.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $slug Plugin file or theme folder.
	 * @return string
	 */
	public static function key( $type, $slug ) {
		return (string) $type . ':' . (string) $slug;
	}

	/**
	 * Remember a version that broke checkout, so it isn't offered or installed again.
	 *
	 * @param array  $blocked Blocked list: key => array( 'version', 'name', 'since' ).
	 * @param string $type    'plugin' or 'theme'.
	 * @param string $slug    Plugin file or theme folder.
	 * @param string $name    Display name.
	 * @param string $version Version that broke checkout.
	 * @param int    $now     Unix time.
	 * @return array
	 */
	public static function block( array $blocked, $type, $slug, $name, $version, $now ) {
		if ( '' === (string) $version ) {
			return $blocked;
		}
		$blocked[ self::key( $type, $slug ) ] = array(
			'version' => (string) $version,
			'name'    => (string) $name,
			'since'   => (int) $now,
		);
		return $blocked;
	}

	/**
	 * Whether a version is blocked.
	 *
	 * @param array  $blocked Blocked list.
	 * @param string $type    'plugin' or 'theme'.
	 * @param string $slug    Plugin file or theme folder.
	 * @param string $version Offered version.
	 * @return bool
	 */
	public static function is_blocked( array $blocked, $type, $slug, $version ) {
		$key = self::key( $type, $slug );
		return isset( $blocked[ $key ]['version'] ) && (string) $blocked[ $key ]['version'] === (string) $version;
	}

	/**
	 * Drop blocks older than $max_age seconds: by then a fixed version has usually come out.
	 *
	 * @param array $blocked Blocked list.
	 * @param int   $now     Unix time.
	 * @param int   $max_age Seconds.
	 * @return array
	 */
	public static function prune_blocked( array $blocked, $now, $max_age ) {
		foreach ( $blocked as $key => $row ) {
			if ( ! is_array( $row ) || ( (int) $now - (int) ( isset( $row['since'] ) ? $row['since'] : 0 ) ) > (int) $max_age ) {
				unset( $blocked[ $key ] );
			}
		}
		return $blocked;
	}

	/**
	 * Add an entry to the update log, newest first, keeping at most $max entries.
	 *
	 * @param array $log   Log entries.
	 * @param array $entry New entry.
	 * @param int   $max   Most entries kept.
	 * @return array
	 */
	public static function log( array $log, array $entry, $max = 30 ) {
		array_unshift( $log, $entry );
		return array_slice( $log, 0, max( 1, (int) $max ) );
	}

	/**
	 * What the daily test result means for alerts: one failure alert until it passes again, then one "works again".
	 *
	 * @param string $status  Verdict status: pass, fail or inconclusive.
	 * @param int    $alerted Time the open failure alert went out, or 0 when none is open.
	 * @return string 'alert', 'recovered' or 'none'.
	 */
	public static function daily_alert_action( $status, $alerted ) {
		if ( 'fail' === $status ) {
			return $alerted ? 'none' : 'alert';
		}
		return ( 'pass' === $status && $alerted ) ? 'recovered' : 'none';
	}
}
