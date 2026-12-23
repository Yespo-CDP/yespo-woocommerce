<?php

namespace Yespo\Integrations\Esputnik;

use Yespo\Integrations\Webtracking\Yespo_Logger;

/**
 * One Yespo account, one site of a network.
 *
 * Orders of the sites of a network share their numbers, and Yespo replaces an order with the same number whatever the
 * customer is, so two sites on one account would overwrite each other's orders. The registry keeps one row per account in
 * the network options table (sitemeta): the key "yespo_account_{orgId}", the value the id of the site that holds the account.
 *
 * - A site is registered by an explicit event (the plugin is activated on it; the key save and the update of the plugin
 *   register it with the same method; a key save registers the new account before it stores the key and releases only the
 *   account the site gave up). Nothing registers a site on its own while it runs, so a clone of a site that is
 *   deactivated or removed does not take the account over by being copied.
 * - A site that sends checks that the row of its account points to it: a site whose account is held by another site is idle
 *   (see Yespo_Site_State). No row, or a site without an orgId, is not "taken".
 * - Registering does not rely on release hooks: the current holder keeps the account only while its site exists
 *   (archived, spam and deactivated sites keep it), has the plugin active and still has the same orgId; otherwise the
 *   registering site takes the row over. The deletion of a site only tidies its rows.
 * - The sitemeta table has no unique key, so a row is added only when absent, then read again from the database (never from
 *   the cache): the first row wins and duplicates are removed.
 *
 * On a single site nothing is stored and nothing is taken. The class has no constructor: Initialize may instantiate it on
 * every request.
 */
class Yespo_Account_Registry
{
	const KEY_PREFIX = 'yespo_account_';

	/**
	 * Holder of an account as read in this request: orgId => blog id, 0 when the account has no row.
	 *
	 * @var array<string, int>
	 */
	private static $holders = array();

	/**
	 * Site that holds the account.
	 *
	 * @param string $org_id orgId of the Yespo account.
	 * @return int Blog id, 0 when the account has no row (or on a single site).
	 */
	public static function get_holder( $org_id ) {
		$org_id = (string) $org_id;

		if ( '' === $org_id || ! is_multisite() ) {
			return 0;
		}

		if ( ! isset( self::$holders[ $org_id ] ) ) {
			self::$holders[ $org_id ] = self::read_holder( $org_id );
		}

		return self::$holders[ $org_id ];
	}

	/**
	 * Is the account of the site held by another site. A site without an orgId and an account without a row are not taken.
	 *
	 * @param int $blog_id Blog id, 0 for the current site.
	 * @return bool
	 */
	public static function is_taken_by_other( $blog_id = 0 ) {
		$blog_id = self::resolve_blog_id( $blog_id );
		$org_id  = Yespo_Marks::get_org_id( $blog_id );

		if ( '' === $org_id ) {
			return false;
		}

		$holder = self::get_holder( $org_id );

		return $holder > 0 && $holder !== $blog_id;
	}

	/**
	 * Register the site as the holder of its account. The site that holds it already keeps it; a holder whose site is gone,
	 * without the plugin or with another orgId is replaced.
	 *
	 * @param int         $blog_id Blog id, 0 for the current site.
	 * @param string|null $org_id  orgId to register the site for: a key that is being saved is not stored yet, so the site's
	 *                             stored orgId is not the one to look at. Null reads the stored orgId of the site.
	 * @return bool False when another site holds the account (the site is not registered), true otherwise (also without an
	 *              orgId, and on a single site).
	 */
	public static function register( $blog_id = 0, $org_id = null ) {
		global $wpdb;

		$blog_id = self::resolve_blog_id( $blog_id );

		if ( ! is_multisite() ) {
			return true;
		}

		$org_id = null === $org_id ? Yespo_Marks::get_org_id( $blog_id ) : (string) $org_id;

		if ( '' === $org_id ) {
			return true;
		}

		$key        = self::get_key( $org_id );
		$network_id = self::get_network_id();
		$holder     = self::read_holder( $org_id );

		if ( $holder === $blog_id ) {
			self::$holders[ $org_id ] = $blog_id;
			return true;
		}

		if ( $holder > 0 && self::is_valid_holder( $holder, $org_id ) ) {
			self::$holders[ $org_id ] = $holder;
			return false;
		}

		if ( $holder > 0 ) {
			// The holder is gone: its row is taken over.
			// phpcs:ignore WordPress.DB
			$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->sitemeta} SET meta_value = %s WHERE site_id = %d AND meta_key = %s", (string) $blog_id, $network_id, $key ) );
		} else {
			// phpcs:ignore WordPress.DB
			$written = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->sitemeta} (site_id, meta_key, meta_value) SELECT %d, %s, %s FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s)", $network_id, $key, (string) $blog_id, $network_id, $key ) );
		}

		if ( false === $written ) {
			self::log_error( 'the row of the account could not be written: ' . $wpdb->last_error );
		}

		// Two sites may have written at the same moment: the first row is the holder, the others are removed.
		// phpcs:ignore WordPress.DB
		$first = $wpdb->get_row( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", $network_id, $key ), ARRAY_A );

		if ( ! is_array( $first ) ) {
			self::$holders[ $org_id ] = 0;
			return true;
		}

		// phpcs:ignore WordPress.DB
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s AND meta_id <> %d", $network_id, $key, (int) $first['meta_id'] ) );

		wp_cache_delete( $network_id . ':' . $key, 'site-options' );

		self::$holders[ $org_id ] = (int) $first['meta_value'];

		return self::$holders[ $org_id ] === $blog_id;
	}

	/**
	 * Delete the rows of the accounts a site holds. They are found by the value (the id of the site), because the orgId of a
	 * site that is being deleted cannot be read any more.
	 *
	 * @param int $blog_id    Blog id of the site.
	 * @param int $network_id Network id, 0 for the current network.
	 * @return int Number of rows deleted.
	 */
	public static function release_rows( $blog_id, $network_id = 0 ) {
		global $wpdb;

		$blog_id    = (int) $blog_id;
		$network_id = (int) $network_id > 0 ? (int) $network_id : self::get_network_id();

		if ( ! is_multisite() || $blog_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key LIKE %s AND meta_value = %s", $network_id, $wpdb->esc_like( self::KEY_PREFIX ) . '%', (string) $blog_id ), ARRAY_A );

		self::$holders = array();

		if ( empty( $rows ) ) {
			return 0;
		}

		$ids = array_map( 'intval', wp_list_pluck( $rows, 'meta_id' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the IN list holds %d placeholders only
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_id IN (' . Yespo_Marks::int_placeholders( count( $ids ) ) . ')', array_merge( array( $wpdb->sitemeta ), $ids ) ) );

		foreach ( $rows as $row ) {
			wp_cache_delete( $network_id . ':' . $row['meta_key'], 'site-options' );
		}

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Release one account of a site: the row of the account is deleted only when it points to the site (a site that gave up an
	 * account another site has taken over since does not remove the new holder's row).
	 *
	 * @param string $org_id  orgId of the account.
	 * @param int    $blog_id Blog id, 0 for the current site.
	 * @return bool True when the row was deleted.
	 */
	public static function release_account( $org_id, $blog_id = 0 ) {
		global $wpdb;

		$org_id  = (string) $org_id;
		$blog_id = self::resolve_blog_id( $blog_id );

		if ( ! is_multisite() || '' === $org_id ) {
			return false;
		}

		$network_id = self::get_network_id();
		$key        = self::get_key( $org_id );

		// phpcs:ignore WordPress.DB
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s AND meta_value = %s", $network_id, $key, (string) $blog_id ) );

		unset( self::$holders[ $org_id ] );
		wp_cache_delete( $network_id . ':' . $key, 'site-options' );

		return $deleted > 0;
	}

	/**
	 * As is_taken_by_other() for the current site, read from the database: the remembered holder does not change while a
	 * process runs, so a long one does not see that another site has taken the account over. What is remembered stays.
	 *
	 * @return bool
	 */
	public static function is_taken_now() {
		$org_id = Yespo_Marks::get_org_id();

		if ( '' === $org_id || ! is_multisite() ) {
			return false;
		}

		$holder = self::read_holder( $org_id );

		return $holder > 0 && $holder !== (int) get_current_blog_id();
	}

	/**
	 * Does the holder still occupy the account: its site exists (an archived, spam or deactivated site keeps the account: those
	 * flags can be taken back), the plugin is active there and the site has the same orgId.
	 *
	 * @param int    $holder Blog id of the holder.
	 * @param string $org_id orgId of the account.
	 * @return bool
	 */
	private static function is_valid_holder( $holder, $org_id ) {
		$site = get_site( $holder );

		if ( ! $site ) {
			return false;
		}

		return Yespo_Site_State::is_active_on_site( $holder ) && Yespo_Marks::get_org_id( $holder ) === $org_id;
	}

	/**
	 * The holder from the database (the first row of the account), not from the cache.
	 *
	 * @param string $org_id orgId of the account.
	 * @return int 0 without a row.
	 */
	private static function read_holder( $org_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", self::get_network_id(), self::get_key( $org_id ) ) );

		return null === $value ? 0 : (int) $value;
	}

	/**
	 * @param string $org_id orgId of the account.
	 * @return string Key of the row (an orgId that would make the key too long for the table is hashed).
	 */
	private static function get_key( $org_id ) {
		$key = self::KEY_PREFIX . $org_id;

		return strlen( $key ) > 255 ? self::KEY_PREFIX . md5( $org_id ) : $key;
	}

	/**
	 * @return int
	 */
	private static function get_network_id() {
		return (int) get_current_network_id();
	}

	/**
	 * @param int $blog_id Blog id, 0 for the current site.
	 * @return int
	 */
	private static function resolve_blog_id( $blog_id ) {
		$blog_id = (int) $blog_id;

		return $blog_id > 0 ? $blog_id : (int) get_current_blog_id();
	}

	/**
	 * @param string $message Message.
	 * @return void
	 */
	private static function log_error( $message ) {
		( new Yespo_Logger() )->write_to_file( 'ACCOUNT REGISTRY', array( 'blog' => (int) get_current_blog_id() ), $message );
	}
}
