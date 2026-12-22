<?php

namespace Yespo\Integrations\Products;

/**
 * Limit of the Products API: at most 60 requests of an account in any 60 seconds, POST and DELETE together. A site has its
 * own account, so the window is per site.
 *
 * The site option "yespo_products_rate_window" (autoload off) holds the times of the requests of the last window, comma
 * separated. A slot is claimed by replacing the value only while it is still the one that was read (compare-and-set), so
 * parallel processes never take the same slot. No lock is held and nothing waits here.
 *
 * The class has no constructor: Initialize and the class loader may touch it on every request.
 */
class Yespo_Products_Limiter
{
	const OPTION_NAME = 'yespo_products_rate_window';

	// Requests per window.
	const LIMIT = 60;
	// Length of the window, seconds.
	const WINDOW = 60;
	// Tries of a claim that other processes keep getting ahead of.
	const CLAIM_ATTEMPTS = 10;

	/**
	 * Take a slot for one request.
	 *
	 * @return int 0 when the slot is taken and the request may be sent now, otherwise the seconds until the next try.
	 */
	public static function claim() {
		global $wpdb;

		for ( $attempt = 0; $attempt < self::CLAIM_ATTEMPTS; $attempt++ ) {
			$raw   = self::read_raw();
			$now   = microtime( true );
			$times = self::get_window( $raw, $now );
			$wait  = self::get_wait_of( $times, $now );

			if ( $wait > 0 ) {
				return $wait;
			}

			$times[] = sprintf( '%.3F', $now );
			$value   = implode( ',', $times );

			if ( null === $raw ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$written = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPTION_NAME, $value ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::OPTION_NAME, $raw ) );
			}

			if ( 1 === $written ) {
				wp_cache_delete( self::OPTION_NAME, 'options' );
				wp_cache_delete( 'notoptions', 'options' );

				return 0;
			}
		}

		return 1;
	}

	/**
	 * How long to wait until a slot is free. Nothing is taken.
	 *
	 * @return int Seconds, 0 when a request may be sent now.
	 */
	public static function get_wait() {
		$now = microtime( true );

		return self::get_wait_of( self::get_window( self::read_raw(), $now ), $now );
	}

	/**
	 * @param array $times Result of get_window().
	 * @param float $now   Time (microtime).
	 * @return int Seconds until a slot is free, 0 when one is free.
	 */
	private static function get_wait_of( array $times, $now ) {
		if ( count( $times ) < self::LIMIT ) {
			return 0;
		}

		// The slot that frees up first of the last LIMIT requests.
		$oldest = (float) $times[ count( $times ) - self::LIMIT ];

		return max( 1, (int) ceil( $oldest + self::WINDOW - $now ) );
	}

	/**
	 * The stored times that still count, the oldest first. A time further ahead than one window is dropped: the clock was
	 * moved back, and it would hold its slot for too long.
	 *
	 * @param string|null $raw Stored value.
	 * @param float       $now Time (microtime).
	 * @return string[]
	 */
	private static function get_window( $raw, $now ) {
		$times = array();

		foreach ( explode( ',', (string) $raw ) as $time ) {
			if ( (float) $time > $now - self::WINDOW && (float) $time <= $now + self::WINDOW ) {
				$times[] = $time;
			}
		}

		sort( $times, SORT_NUMERIC );

		return $times;
	}

	/**
	 * The option of the current site as it is in the table, past the cache of the request.
	 *
	 * @return string|null Null when there is no such option.
	 */
	private static function read_raw() {
		global $wpdb;

		// Not get_var(): it answers null for an empty value too, and such a row is not an absent one.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::OPTION_NAME ) );

		return null === $row ? null : (string) $row->option_value;
	}
}
