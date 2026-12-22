<?php
/**
 * Atomic lock
 *
 * Keeps two requests from charging or refunding the same order at the same
 * time. INSERT IGNORE on the unique option name is atomic, unlike a transient
 * check-then-set. A lock left by a request that died is taken over once it is
 * older than its time to live.
 *
 * @package Blackstone_Online_Gateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bmspay_Lock class.
 */
final class Bmspay_Lock {

	/**
	 * Take a lock.
	 *
	 * @param string $name Option name of the lock.
	 * @param int    $ttl  Seconds after which a lock is considered abandoned. Must
	 *                     outlive the longest API call made while holding it.
	 * @return bool False when another request holds the lock.
	 */
	public static function acquire( string $name, int $ttl ): bool {
		global $wpdb;

		$sql = "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic lock; must bypass the options cache.
		if ( $wpdb->query( $wpdb->prepare( $sql, $name, (string) time() ) ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the lock written above.
		$locked_at = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

		// Released in the meantime: try once more.
		if ( 0 === $locked_at ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic lock; must bypass the options cache.
			return (bool) $wpdb->query( $wpdb->prepare( $sql, $name, (string) time() ) );
		}

		if ( time() - $locked_at < $ttl ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Takes over a stale lock atomically.
		return (bool) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				(string) time(),
				$name,
				(string) $locked_at
			)
		);
	}

	/**
	 * Release a lock taken by acquire().
	 *
	 * @param string $name Option name of the lock.
	 * @return void
	 */
	public static function release( string $name ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Counterpart of acquire().
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
	}
}
