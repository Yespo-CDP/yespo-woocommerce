<?php

namespace Yespo\Integrations\Esputnik;

use Yespo\Integrations\Webtracking\Yespo_Logger;

/**
 * Orders of a customer who was deleted or erased are never sent to Yespo again.
 *
 * - When a user is deleted (single site: "delete_user"; network: "wpmu_delete_user") or a personal data erasure of an
 *   existing user is done, the orders that exist at that moment get an order meta flag (Yespo_Marks::REMOVED_CUSTOMER_KEY).
 *   The orders are those WooCommerce's own eraser finds: by the id of the user and by the account email, of every status
 *   (trash included). The flag is written by SQL through Yespo_Marks::upsert_order_meta() into both order storages, never
 *   through the order API ($order->save() would change the order and fire its hooks).
 * - Flags are written always while the plugin is active, whether the site has a key, is idle or lost its account: a flag is
 *   a local marker and sends nothing. The hooks are called before WooCommerce zeroes the customer id of the orders ("deleted_user").
 * - A network delete flags the orders on every site of the user (also archived, spam and deactivated ones: they come back),
 *   each site in its own order storage, but only on sites where WooCommerce and this plugin are active. When the request
 *   itself runs on a site without WooCommerce (Network Admin on a main site that has none), WooCommerce's order query does
 *   not exist: the orders of the other sites are then found by SQL in the order storage of each site (the same set of orders
 *   the query gives), and flagged without switching to the site. "Remove from site" does not delete the user and flags
 *   nothing. A network delete that starts on a site where this plugin is not active runs none of this.
 * - is_blocked() is the one check the order builder makes: the flag, or "_anonymized" = "yes" (orders WooCommerce anonymized).
 *
 * A failure here never stops the deletion of the user nor the recording of the contact delete: it is only logged (FLAG FAILED,
 * without personal data), and a failure on one site never stops the other sites. A database error of the order search is
 * seen by the last error of $wpdb (cleared before the search); with the WooCommerce query only an error of its last query,
 * the one for the ids, is seen.
 * No email address is stored.
 */
class Yespo_Order_Guard
{
	/**
	 * Is the order one that must never be sent: it carries the flag of a removed customer or was anonymized by WooCommerce.
	 *
	 * @param \WC_Order|mixed $order Order.
	 * @return bool
	 */
	public static function is_blocked( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		return '' !== (string) $order->get_meta( Yespo_Marks::REMOVED_CUSTOMER_KEY ) || 'yes' === $order->get_meta( Yespo_Marks::ANONYMIZED_KEY );
	}

	/**
	 * The hook "delete_user" of a single site (fires before the user is gone and before WooCommerce resets the orders).
	 * Nothing happens in a network: there the hook only removes the user from one site.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function on_user_deleted( $user_id ) {
		if ( is_multisite() ) {
			return;
		}

		try {
			$user = get_userdata( absint( $user_id ) );

			self::flag_current_site( absint( $user_id ), ( $user && $user->user_email ) ? $user->user_email : '' );
		} catch ( \Throwable $e ) {
			self::log( 'FLAG FAILED', 'user ' . absint( $user_id ) . ': ' . $e->getMessage() );
		}
	}

	/**
	 * The hook "wpmu_delete_user": the user is deleted from the network. Every site the user belongs to is handled in its own
	 * order storage; a site where WooCommerce or this plugin is not active is left as it is.
	 *
	 * @param int           $user_id User id.
	 * @param \WP_User|null $user    User.
	 * @return void
	 */
	public static function on_network_user_deleted( $user_id, $user = null ) {
		try {
			$user_id = absint( $user_id );

			if ( ! $user instanceof \WP_User ) {
				$user = get_userdata( $user_id );
			}

			$email = ( $user && $user->user_email ) ? $user->user_email : '';

			// All sites, also archived, spam and deactivated ones: such a site keeps its customers and may be switched on again.
			foreach ( get_blogs_of_user( $user_id, true ) as $site ) {
				self::flag_site( $user_id, $email, (int) $site->userblog_id );
			}
		} catch ( \Throwable $e ) {
			self::log( 'FLAG FAILED', 'network user ' . absint( $user_id ) . ': ' . $e->getMessage() );
		}
	}

	/**
	 * A personal data erasure of an existing user was done (the site of the request only).
	 *
	 * @param \WP_User $user User the request was made for.
	 * @return void
	 */
	public static function on_user_erased( $user ) {
		try {
			if ( $user instanceof \WP_User && $user->ID ) {
				self::flag_current_site( (int) $user->ID, (string) $user->user_email );
			}
		} catch ( \Throwable $e ) {
			self::log( 'FLAG FAILED', 'erased user: ' . $e->getMessage() );
		}
	}

	/**
	 * Flag the orders of the user on one site of a network.
	 *
	 * @param int    $user_id User id.
	 * @param string $email   Account email.
	 * @param int    $blog_id Blog id.
	 * @return void
	 */
	private static function flag_site( $user_id, $email, $blog_id ) {
		$switched = false;

		// One site never stops the others: every failure of a site is logged here and the next site goes on.
		try {
			if ( (int) get_current_blog_id() === $blog_id ) {
				self::flag_current_site( $user_id, $email );
				return;
			}

			if ( ! get_site( $blog_id ) || ! Yespo_Site_State::is_active_on_site( $blog_id ) || ! Yespo_Site_State::is_plugin_active_on_site( 'woocommerce/woocommerce.php', $blog_id ) ) {
				return;
			}

			// WooCommerce is not loaded in this request (the request runs on a site without it): search the storage of the site.
			if ( ! function_exists( 'wc_get_orders' ) ) {
				$ids = self::find_order_ids_by_sql( $user_id, $email, $blog_id );

				if ( ! empty( $ids ) && ! Yespo_Marks::upsert_order_meta( $ids, Yespo_Marks::REMOVED_CUSTOMER_KEY, '1', $blog_id ) ) {
					self::log( 'FLAG FAILED', count( $ids ) . ' orders of user ' . (int) $user_id . ' on site ' . $blog_id . ' were not flagged' );
				}

				return;
			}

			switch_to_blog( $blog_id );
			$switched = true;

			self::flag_current_site( $user_id, $email );
		} catch ( \Throwable $e ) {
			self::log( 'FLAG FAILED', 'site ' . $blog_id . ', user ' . $user_id . ': ' . $e->getMessage() );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * The orders of the user on a site, by SQL, for a request in which WooCommerce is not loaded. The same set of orders as
	 * wc_get_orders() with the customer = [ email, user id ] and the status "all" gives: shop orders (no refunds) of every status,
	 * the trash and the drafts included, with the user id as the customer OR the email as the billing email (the collation of
	 * the columns makes the email case-insensitive). The order storage of the site is the one Yespo_Marks detects.
	 *
	 * @param int    $user_id User id.
	 * @param string $email   Account email, empty for none.
	 * @param int    $blog_id Blog id.
	 * @return int[]
	 * @throws \RuntimeException When the query failed (the message has no personal data).
	 */
	private static function find_order_ids_by_sql( $user_id, $email, $blog_id ) {
		global $wpdb;

		$user_id = (int) $user_id;

		if ( $user_id <= 0 && '' === $email ) {
			return array();
		}

		$prefix  = $wpdb->get_blog_prefix( $blog_id );
		$storage = Yespo_Marks::get_order_storage( $blog_id );

		if ( $storage['hpos'] ) {
			$conditions = array();
			$args       = array( $prefix . 'wc_orders' );

			if ( $user_id > 0 ) {
				$conditions[] = 'customer_id = %d';
				$args[]       = $user_id;
			}

			if ( '' !== $email ) {
				$conditions[] = 'billing_email = %s';
				$args[]       = $email;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the placeholders are fixed pieces, the values are prepared
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE type = 'shop_order' AND (" . implode( ' OR ', $conditions ) . ')', $args ) );
		} else {
			$meta = array();
			$args = array();

			if ( $user_id > 0 ) {
				$meta[] = "SELECT post_id FROM %i WHERE meta_key = '_customer_user' AND meta_value = %s";
				$args[] = $prefix . 'postmeta';
				$args[] = (string) $user_id;
			}

			if ( '' !== $email ) {
				$meta[] = "SELECT post_id FROM %i WHERE meta_key = '_billing_email' AND meta_value = %s";
				$args[] = $prefix . 'postmeta';
				$args[] = $email;
			}

			array_unshift( $args, $prefix . 'posts' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the placeholders are fixed pieces, the values are prepared
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i p JOIN (" . implode( ' UNION ', $meta ) . ") f ON f.post_id = p.ID WHERE p.post_type = 'shop_order'", $args ) );
		}

		// Every query clears the last error of $wpdb, so a non-empty one after this query is the error of this query.
		if ( ! is_array( $ids ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'order search failed' );
		}

		return array_map( 'intval', $ids );
	}

	/**
	 * Flag the orders of the user on the current site: those of the user id and those with the account email as billing email.
	 *
	 * @param int    $user_id User id.
	 * @param string $email   Account email, empty for none.
	 * @return void
	 * @throws \RuntimeException When the order search ended with a database error.
	 */
	private static function flag_current_site( $user_id, $email ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		$customer = array();

		if ( '' !== $email ) {
			$customer[] = $email;
		}

		if ( $user_id > 0 ) {
			$customer[] = (int) $user_id;
		}

		if ( empty( $customer ) ) {
			return;
		}

		// The status "all" is no status filter: trash, drafts and statuses of other plugins are found too (the default
		// leaves the trash out). The email matches case-insensitively, the list is an OR of the id and the email.
		// The last error of $wpdb is cleared first (a cached result runs no query), so a non-empty one afterwards belongs to the
		// search: the query for the ids is the last one WooCommerce runs here. An error of an earlier query of the search is
		// not seen, then the orders are simply not found, as without a check.
		global $wpdb;
		$wpdb->last_error = '';

		$ids = wc_get_orders(
			array(
				'customer' => $customer,
				'status'   => 'all',
				'return'   => 'ids',
				'limit'    => -1,
			)
		);

		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'order search failed' );
		}

		if ( ! is_array( $ids ) || empty( $ids ) ) {
			return;
		}

		if ( ! Yespo_Marks::upsert_order_meta( $ids, Yespo_Marks::REMOVED_CUSTOMER_KEY, '1' ) ) {
			self::log( 'FLAG FAILED', count( $ids ) . ' orders of user ' . (int) $user_id . ' were not flagged' );
		}
	}

	/**
	 * @param string $property What happened.
	 * @param string $detail   Detail.
	 * @return void
	 */
	private static function log( $property, $detail ) {
		( new Yespo_Logger() )->write_to_file( $property, array( 'blog' => (int) get_current_blog_id() ), $detail );
	}
}
