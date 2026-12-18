<?php

namespace Yespo\Integrations\Esputnik;

use Yespo\Integrations\Webtracking\Yespo_Logger;

/**
 * "Change not sent" flags: a customer or an order whose change could not be sent to Yespo (the site was idle, the retries
 * ran out, the retry job was refused, the plugin was off) and has to be sent again when the site can send.
 *
 * - A flag of a customer is the usermeta "{blog prefix}yespo_change_pending", a flag of an order is the order meta
 *   "yespo_change_pending" (in the order storage of the site, see Yespo_Marks). The value is the Unix time the item is to be
 *   tried at.
 * - A change that arrives on an idle site sets the flag to "now". The places that give an item up set it only when there is
 *   none yet, so a flag that is waiting for its next try keeps its time. Reactivating the plugin flags the customers and
 *   orders changed while it was off (flag_changes_since()).
 * - Flags are always sent in bulk, never one by one: once a minute the export cron of a site that can send takes the due
 *   flags (the oldest first) and sends customers (500 at most) in one request, then orders (250 at most) in another one.
 *   The payload is the one of the single send. A flag whose item has no valid mark of this site (never sent, or sent to
 *   another account) is dropped instead: the historical export sends such items. An order marked with the old value
 *   "true" is left out until its mark is converted.
 * - Answer 200 deletes the flags of the sent items, but only when the value is still the one read before the send (a change
 *   that came during the send keeps its flag); items Yespo reports as failed (failedContacts, failedOrders) are a data error:
 *   their flag is deleted too (and logged), as the single send does, so they are not tried every hour. Every other answer
 *   except a temporary error and a 401 (400 for the whole batch...) moves the flags one hour ahead. A temporary error (no response,
 *   timeout, 429, 5xx) and a 401 (the site is idle until a key works) leave the flags as they are: the pause of the account delays the next try. An item that no longer
 *   exists or has nothing to send loses its flag.
 * - The runtime single sends delete the flag of the item they send in the same way.
 *
 * The class has no constructor: Initialize may instantiate it on every request.
 */
class Yespo_Change_Flags
{
	const KEY = 'yespo_change_pending';

	// Customers and orders sent by one run of the cron.
	const CONTACT_BATCH_SIZE = 500;
	const ORDER_BATCH_SIZE = 250;

	// Seconds a flag waits after its item was sent and failed (or was refused).
	const RETRY_DELAY = 3600;

	// Seconds a request of a flag batch may take.
	const REQUEST_TIMEOUT = 30;

	/**
	 * Key of the flag of the site.
	 *
	 * @param string $type    Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $blog_id Blog id, 0 for the current site.
	 * @return string
	 */
	public static function get_key( $type, $blog_id = 0 ) {
		if ( Yespo_Send_Queue::TYPE_CONTACT === $type ) {
			return Yespo_Marks::get_site_key( self::KEY, $blog_id );
		}

		return self::KEY;
	}

	/**
	 * Flag a customer or an order of a site. Nothing is switched: the flag is written by SQL with the prefix of the site,
	 * so it also works for another site of the network. A site that is not in the network gets nothing.
	 *
	 * @param string $type      Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $item_id   User id or order id.
	 * @param int    $blog_id   Blog id the item belongs to, 0 for the current site.
	 * @param bool   $overwrite True sets the time to now; false keeps the flag that is already there.
	 * @return bool
	 */
	public static function set( $type, $item_id, $blog_id = 0, $overwrite = true ) {
		$blog_id = (int) $blog_id;
		$item_id = (int) $item_id;

		if ( $item_id <= 0 || ( is_multisite() && $blog_id > 0 && ! get_site( $blog_id ) ) ) {
			return false;
		}

		$value = (string) time();

		if ( Yespo_Send_Queue::TYPE_CONTACT === $type ) {
			return Yespo_Marks::upsert_user_meta( array( $item_id ), self::get_key( $type, $blog_id ), $value, $overwrite );
		}

		if ( Yespo_Send_Queue::TYPE_ORDER === $type ) {
			return Yespo_Marks::upsert_order_meta( array( $item_id ), self::KEY, $value, $blog_id, $overwrite );
		}

		return false;
	}

	/**
	 * Flag values of items of the current site, to be read before a send.
	 *
	 * @param string $type Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param int[]  $ids  User ids or order ids.
	 * @return array Id => value, for the items that have a flag.
	 */
	public static function read( $type, $ids ) {
		return Yespo_Marks::read_meta( $type, $ids, self::get_key( $type ) );
	}

	/**
	 * The items were sent: delete their flags that still hold the value read before the send.
	 *
	 * @param string $type Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param array  $read Id => value, as read() returned it before the send.
	 * @return void
	 */
	public static function clear( $type, $read ) {
		if ( empty( $read ) ) {
			return;
		}

		Yespo_Marks::delete_meta_if( $type, $read, self::get_key( $type ) );
	}

	/**
	 * Send the due flags of the current site: customers first, then orders.
	 *
	 * @return int Number of items sent (and unflagged).
	 */
	public static function hand_over() {
		// Without the orgId the marks cannot be told from marks of another account: nothing is dropped, nothing is sent.
		if ( '' === Yespo_Marks::get_org_id() ) {
			return 0;
		}

		$queue = new Yespo_Send_Queue();

		// The account waits after a temporary error: the next try comes when the pause is over.
		if ( $queue->is_waiting() ) {
			return 0;
		}

		$sent = self::send_due( Yespo_Send_Queue::TYPE_CONTACT );

		// The customers batch ended with a temporary error or a rejected key: the orders wait for the next run.
		if ( $queue->is_waiting() || ! Yespo_Site_State::can_send() ) {
			return $sent;
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			Yespo_Site_State::log_not_sent( 'change flags', 'WooCommerce is not loaded, the flags of orders wait' );
			return $sent;
		}

		return $sent + self::send_due( Yespo_Send_Queue::TYPE_ORDER );
	}

	/**
	 * Flag the customers and orders of the current site that changed after a moment, to be sent by the export cron: the
	 * customers with a valid mark of the site whose WooCommerce "last_update" is not before it and the orders (shop orders
	 * with a valid mark, or the old mark "true" that is converted later) modified after it. Each kind is one set of queries
	 * on the tables, the flag is "now" (a flag that is already there is overwritten). Nothing is read or sent through
	 * WordPress or WooCommerce objects.
	 *
	 * @param int    $since_unix     Unix time (customers).
	 * @param string $since_datetime The same moment, GMT, as "Y-m-d H:i:s" (orders).
	 * @return bool False when a query failed: the caller keeps the moment and tries again.
	 */
	public static function flag_changes_since( $since_unix, $since_datetime ) {
		$org_id = Yespo_Marks::get_org_id();

		if ( '' === $org_id ) {
			return false;
		}

		$now     = (string) time();
		$flagged = self::flag_changed_contacts( $org_id, (int) $since_unix, $now );
		$flagged = self::flag_changed_orders( $org_id, (string) $since_datetime, $now ) && $flagged;

		self::flush_meta_caches();

		return $flagged;
	}

	/**
	 * Does the current site have any "change not sent" flag (a customer or an order), due or not. One EXISTS query per
	 * storage (the usermeta of the site's key, the authoritative order meta table), an index lookup on the meta key.
	 *
	 * @return bool
	 */
	public static function has_flags() {
		global $wpdb;

		foreach ( array( Yespo_Send_Queue::TYPE_CONTACT, Yespo_Send_Queue::TYPE_ORDER ) as $type ) {
			$tables = Yespo_Marks::get_meta_tables( $type, 0 );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT EXISTS (SELECT 1 FROM %i WHERE meta_key = %s)', $tables[0][0], self::get_key( $type ) ) );

			if ( '1' === (string) $found ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string $type Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @return int Number of items sent.
	 */
	private static function send_due( $type ) {
		$is_contact = Yespo_Send_Queue::TYPE_CONTACT === $type;
		$due        = Yespo_Marks::list_meta_up_to( $type, self::get_key( $type ), time(), $is_contact ? self::CONTACT_BATCH_SIZE : self::ORDER_BATCH_SIZE, ! $is_contact );

		if ( empty( $due ) ) {
			return 0;
		}

		$values = array();

		foreach ( $due as $row ) {
			$values[ $row['id'] ] = $row['value'];
		}

		// An item without a valid mark of this site was never sent here (or was sent to another account): the historical
		// export sends it, so its flag is dropped.
		$marked = array_flip( Yespo_Marks::get_marked_ids( $type, array_keys( $values ) ) );

		self::clear( $type, array_diff_key( $values, $marked ) );

		$values = array_intersect_key( $values, $marked );

		if ( empty( $values ) ) {
			return 0;
		}

		$batch = $is_contact ? self::build_contacts( $values ) : self::build_orders( $values );

		self::clear( $type, $batch['gone'] );
		self::postpone( $type, $batch['later'] );

		if ( empty( $batch['items'] ) ) {
			return 0;
		}

		return self::settle( $type, self::request( $type, $batch['payload'] ), $batch['payload'], $batch['items'] );
	}

	/**
	 * Body of the bulk request of customers, built like the single send builds a contact.
	 *
	 * @param array $values Id => flag value.
	 * @return array payload, items (id => value of the customers in the payload), gone (customers that do not exist any more)
	 *               and later (customers that cannot be mapped now).
	 */
	private static function build_contacts( $values ) {
		$batch = array(
			'payload' => array(),
			'items'   => array(),
			'gone'    => array(),
			'later'   => array(),
		);

		cache_users( array_keys( $values ) );

		$contacts = array();

		foreach ( $values as $user_id => $value ) {
			$user = get_userdata( $user_id );

			if ( ! $user ) {
				$batch['gone'][ $user_id ] = $value;
			} elseif ( ! Yespo_Contact_Mapping::is_mappable( $user ) ) {
				Yespo_Site_State::log_not_sent( 'change flags', 'WooCommerce is not loaded, contacts with a state wait', 'user ' . $user_id );
				$batch['later'][ $user_id ] = $value;
			} else {
				$contacts[]                = Yespo_Contact_Mapping::woo_to_yes( $user );
				$batch['items'][ $user_id ] = $value;
			}
		}

		if ( ! empty( $contacts ) ) {
			$batch['payload'] = array(
				'dedupeOn' => 'externalCustomerId',
				'contacts' => $contacts,
			);
		}

		return $batch;
	}

	/**
	 * Body of the bulk request of orders, built like the single send builds an order.
	 *
	 * @param array $values Id => flag value.
	 * @return array payload, items (id => value of the orders in the payload), gone (orders that do not exist any more, belong
	 *               to a customer that was just removed or have nothing to send) and later (always empty).
	 */
	private static function build_orders( $values ) {
		$batch = array(
			'payload' => array(),
			'items'   => array(),
			'gone'    => array(),
			'later'   => array(),
		);

		$export = new Yespo_Export_Orders();
		$orders = array();

		foreach ( $values as $order_id => $value ) {
			$order = wc_get_order( $order_id );
			$item  = ( $order instanceof \WC_Order && ! $export->is_email_in_removed_users( $order->get_billing_email() ) ) ? Yespo_Order_Mapping::order_bulk_woo_to_yes( $order ) : false;

			if ( false === $item ) {
				$batch['gone'][ $order_id ] = $value;
			} else {
				$orders[]                    = $item;
				$batch['items'][ $order_id ] = $value;
			}
		}

		if ( ! empty( $orders ) ) {
			$batch['payload'] = array( 'orders' => $orders );
		}

		return $batch;
	}

	/**
	 * One bulk request with the bookkeeping of the send queue (pause of the account, remote log). Nothing is written to the
	 * export status or the export queue tables: a flag batch is not an export.
	 *
	 * @param string $type    Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param array  $payload Request body.
	 * @return array Result of Yespo_Api_Client::request().
	 */
	private static function request( $type, $payload ) {
		$is_contact = Yespo_Send_Queue::TYPE_CONTACT === $type;
		$log_type   = $is_contact ? 'users' : 'orders';
		$result     = ( new Yespo_Api_Client() )->request(
			'POST',
			$is_contact ? Yespo_Contact::REMOTE_CONTACTS_ESPUTNIK_URL : Yespo_Order::REMOTE_ORDER_YESPO_URL,
			$payload,
			array(
				'json_log'   => true,
				'remote_log' => false,
				'log_type'   => $log_type,
				'offset'     => 0,
				'timeout'    => self::REQUEST_TIMEOUT,
			)
		);

		// A flag batch is a background send: a temporary error is written to the remote log at once.
		( new Yespo_Send_Queue() )->after_request( $result, $log_type, 0, true );

		return $result;
	}

	/**
	 * What the answer means for the flags of the batch.
	 *
	 * @param string $type    Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param array  $result  Result of Yespo_Api_Client::request().
	 * @param array  $payload Request body.
	 * @param array  $items   Id => flag value read before the send.
	 * @return int Number of items sent.
	 */
	private static function settle( $type, $result, $payload, $items ) {
		$outcome = Yespo_Send_Queue::classify( $result );

		// No answer, 429 or 5xx: the flags stay as they are, the pause of the account delays the next try.
		if ( Yespo_Send_Queue::TEMPORARY === $outcome ) {
			return 0;
		}

		// A rejected key leaves the flags as they are: the site is idle (see after_request()) and sends them when a key works.
		if ( Yespo_Send_Queue::UNAUTHORIZED === $outcome ) {
			return 0;
		}

		if ( Yespo_Send_Queue::SENT !== $outcome ) {
			self::postpone( $type, $items );
			self::log( $type, 'answer ' . (int) $result['code'] . ', ' . count( $items ) . ' flags wait an hour' );
			return 0;
		}

		$failed = array();

		if ( Yespo_Send_Queue::TYPE_CONTACT === $type ) {
			foreach ( Yespo_Api_Client::failed_contact_ids( $result, $payload ) as $user_id ) {
				if ( isset( $items[ $user_id ] ) ) {
					$failed[ $user_id ] = $items[ $user_id ];
				}
			}
		} else {
			foreach ( Yespo_Api_Client::failed_orders( $result, $payload ) as $order ) {
				if ( isset( $order['externalOrderId'], $items[ (int) $order['externalOrderId'] ] ) ) {
					$failed[ (int) $order['externalOrderId'] ] = $items[ (int) $order['externalOrderId'] ];
				}
			}
		}

		$done = array_diff_key( $items, $failed );

		self::clear( $type, $done );

		// Yespo took the request but rejected these items (a data error): they are not marked and not retried, as the single
		// send does it, so the flag would only make the same request again every hour.
		if ( ! empty( $failed ) ) {
			self::clear( $type, $failed );
			self::log( $type, count( $failed ) . ' of ' . count( $items ) . ' items rejected by Yespo (ids ' . implode( ', ', array_slice( array_keys( $failed ), 0, 20 ) ) . '), their flags are dropped' );
		}

		return count( $done );
	}

	/**
	 * Move the flags an hour ahead, each only while it still holds the value that was read.
	 *
	 * @param string $type      Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param array  $id_values Id => value that was read.
	 * @return void
	 */
	private static function postpone( $type, $id_values ) {
		$later = (string) ( time() + self::RETRY_DELAY );

		foreach ( $id_values as $id => $value ) {
			Yespo_Marks::replace_meta_if( $type, $id, self::get_key( $type ), $value, $later );
		}
	}

	/**
	 * @param string $org_id        orgId of the site.
	 * @param int    $since         Unix time.
	 * @param string $now           Value of the flag.
	 * @return bool
	 */
	private static function flag_changed_contacts( $org_id, $since, $now ) {
		global $wpdb;

		$flag_key = self::get_key( Yespo_Send_Queue::TYPE_CONTACT );
		$mark_key = Yespo_Marks::get_contact_key();

		// The customers with a valid mark whose last_update is not before the moment. A join, not a subquery on the same table.
		$marked = "JOIN {$wpdb->usermeta} c ON c.user_id = u.ID AND c.meta_key = %s AND c.meta_value = %s JOIN {$wpdb->usermeta} l ON l.user_id = u.ID AND l.meta_key = 'last_update' AND CAST(l.meta_value AS UNSIGNED) >= %d";

		// phpcs:ignore WordPress.DB
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->usermeta} f JOIN {$wpdb->users} u ON u.ID = f.user_id {$marked} SET f.meta_value = %s WHERE f.meta_key = %s", $mark_key, $org_id, $since, $now, $flag_key ) );
		// phpcs:ignore WordPress.DB
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value) SELECT DISTINCT u.ID, %s, %s FROM {$wpdb->users} u {$marked} WHERE NOT EXISTS (SELECT 1 FROM {$wpdb->usermeta} f WHERE f.user_id = u.ID AND f.meta_key = %s)", $flag_key, $now, $mark_key, $org_id, $since, $flag_key ) );

		if ( false === $updated || false === $inserted ) {
			self::log( Yespo_Send_Queue::TYPE_CONTACT, 'flags of the changed customers not set: ' . $wpdb->last_error );
			return false;
		}

		return true;
	}

	/**
	 * @param string $org_id orgId of the site.
	 * @param string $since  GMT, "Y-m-d H:i:s".
	 * @param string $now    Value of the flag.
	 * @return bool
	 */
	private static function flag_changed_orders( $org_id, $since, $now ) {
		global $wpdb;

		$tables = Yespo_Marks::get_meta_tables( Yespo_Send_Queue::TYPE_ORDER, 0 );
		$prefix = $wpdb->get_blog_prefix();

		list( $meta, $column ) = $tables[0];

		// Parent shop orders with a valid mark (or the old mark "true") modified after the moment, in the authoritative storage.
		// Version 1.2.2 wrote "true" to the post meta of the placeholder post of an order even when the orders table is the
		// authoritative storage, so that place counts too. The statements are put together from fixed pieces: every name and
		// value goes in as a placeholder (the pieces of the order selection come from Yespo_Marks::order_query()).
		$joins       = "LEFT JOIN %i m ON m.%i = {id} AND m.meta_key = %s AND m.meta_value IN (%s, 'true')";
		$join_values = array( $meta, $column, Yespo_Marks::ORDER_KEY, $org_id );
		$marked      = 'm.%i IS NOT NULL';
		$marked_args = array( $column );

		if ( Yespo_Marks::get_order_storage()['hpos'] ) {
			$joins        .= " LEFT JOIN %i pm ON pm.post_id = {id} AND pm.meta_key = %s AND pm.meta_value = 'true'";
			$join_values[] = $prefix . 'postmeta';
			$join_values[] = Yespo_Marks::ORDER_KEY;
			$marked        = "({$marked} OR pm.post_id IS NOT NULL)";
		}

		$update = Yespo_Marks::order_query(
			"UPDATE %i f JOIN {from} ON f.%i = {id} {$joins} SET f.meta_value = %s WHERE f.meta_key = %s AND {eligible} AND {modified} > %s AND {$marked}",
			array_merge( array( $meta, $column ), $join_values, array( $now, self::KEY, $since ), $marked_args )
		);
		$insert = Yespo_Marks::order_query(
			"INSERT INTO %i (%i, meta_key, meta_value) SELECT DISTINCT {id}, %s, %s FROM {from} {$joins} WHERE {eligible} AND {modified} > %s AND {$marked} AND NOT EXISTS (SELECT 1 FROM %i f WHERE f.%i = {id} AND f.meta_key = %s)",
			array_merge( array( $meta, $column, self::KEY, $now ), $join_values, array( $since ), $marked_args, array( $meta, $column, self::KEY ) )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders and values are built together from fixed pieces
		$updated = $wpdb->query( $wpdb->prepare( $update['sql'], $update['args'] ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders and values are built together from fixed pieces
		$inserted = $wpdb->query( $wpdb->prepare( $insert['sql'], $insert['args'] ) );

		if ( false === $updated || false === $inserted ) {
			self::log( Yespo_Send_Queue::TYPE_ORDER, 'flags of the changed orders not set: ' . $wpdb->last_error );
			return false;
		}

		// The other storage gets the same flags (only for orders it has a row for), so a later switch of the storage keeps them.
		if ( isset( $tables[1] ) ) {
			list( $other, $other_column ) = $tables[1];

			$exists = $tables[0][0] === $prefix . 'wc_orders_meta'
				? array( "%i x ON x.ID = a.%i AND x.post_type IN ('shop_order', 'shop_order_placehold')", array( $prefix . 'posts', $column ) )
				: array( "%i x ON x.id = a.%i AND x.type = 'shop_order'", array( $prefix . 'wc_orders', $column ) );

			$update_sql = "UPDATE %i g JOIN %i a ON a.%i = g.%i AND a.meta_key = %s AND a.meta_value = %s SET g.meta_value = a.meta_value WHERE g.meta_key = %s";
			$insert_sql = "INSERT INTO %i (%i, meta_key, meta_value) SELECT DISTINCT a.%i, %s, %s FROM %i a JOIN {$exists[0]} WHERE a.meta_key = %s AND a.meta_value = %s AND NOT EXISTS (SELECT 1 FROM %i g WHERE g.%i = a.%i AND g.meta_key = %s)";

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- placeholders and values are built together from fixed pieces
			$updated = $wpdb->query( $wpdb->prepare( $update_sql, $other, $meta, $column, $other_column, self::KEY, $now, self::KEY ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- placeholders and values are built together from fixed pieces
			$inserted = $wpdb->query( $wpdb->prepare( $insert_sql, array_merge( array( $other, $other_column, $column, self::KEY, $now, $meta ), $exists[1], array( self::KEY, $now, $other, $other_column, $column, self::KEY ) ) ) );

			if ( false === $updated || false === $inserted ) {
				self::log( Yespo_Send_Queue::TYPE_ORDER, 'flags of the changed orders not set in the second order storage: ' . $wpdb->last_error );
			}
		}

		return true;
	}

	/**
	 * Drop the cached meta after the flags were written by SQL (the flags are read by SQL, other readers must not see old values).
	 *
	 * @return void
	 */
	private static function flush_meta_caches() {
		if ( ! function_exists( 'wp_cache_supports' ) || ! wp_cache_supports( 'flush_group' ) ) {
			return;
		}

		foreach ( array( 'user_meta', 'post_meta', 'orders' ) as $group ) {
			wp_cache_flush_group( $group );
		}
	}

	/**
	 * @param string $type   Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param string $detail What happened.
	 * @return void
	 */
	private static function log( $type, $detail ) {
		( new Yespo_Logger() )->write_to_file( 'CHANGE FLAGS', array( 'blog' => (int) get_current_blog_id(), 'type' => $type ), $detail );
	}
}
