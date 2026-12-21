<?php

namespace Yespo\Integrations\Esputnik;

use Yespo\Integrations\Webtracking\Yespo_Logger;

/**
 * "Already sent" marks of contacts and orders, kept per site and bound to the Yespo account of the site.
 *
 * - A contact mark is a usermeta row with the key "{blog prefix}yespo_contact" ("wp_yespo_contact" for the main site and
 *   for a single site, "wp_2_yespo_contact" for site 2). The key differs from the old global "yespo_contact_id", so
 *   get_user_option() can never fall back to it.
 * - An order mark is the order meta "sent_order_to_yespo" in the order storage of the site.
 * - The value of both is the orgId of the site's Yespo account. A mark counts only while its value equals the current
 *   orgId of the site; the old "true" / contact id values are not marks. A site without an orgId marks nothing.
 *
 * Marks (and other plugin meta, such as the "change not sent" flags) are written by SQL, never through the WooCommerce
 * order API. The meta is written to both order storages: the authoritative one first, the other one only after that
 * succeeded, and there only for the orders that already have a row in it (WooCommerce does not copy meta written by SQL,
 * and with order storage sync off it does not re-copy orders whose modified dates are equal, so a mark written to one
 * storage only would be lost when the site switches to the other storage later).
 *
 * The meta tables have no unique key, so an upsert is an UPDATE of the existing rows followed by an INSERT for the
 * entities that have no row yet (only existing users and orders get one).
 *
 * The class has no constructor: Initialize may instantiate it on every request.
 */
class Yespo_Marks
{
	const CONTACT_KEY_SUFFIX = 'yespo_contact';
	const ORDER_KEY = 'sent_order_to_yespo';

	const OPTIONS_NAME = 'yespo_options';
	const ORG_ID_KEY = 'yespo_orgId';

	// WooCommerce options: orders table is the authoritative storage / orders are copied between the two storages.
	const HPOS_OPTION = 'woocommerce_custom_orders_table_enabled';
	const HPOS_SYNC_OPTION = 'woocommerce_custom_orders_table_data_sync_enabled';

	// Ids per query.
	const CHUNK_SIZE = 1000;

	// Order meta written when the customer of the order is deleted or erased: such an order is never sent to Yespo again.
	// Not removed on uninstall (a privacy marker). WooCommerce marks the orders it anonymizes with "_anonymized" = "yes".
	const REMOVED_CUSTOMER_KEY = 'yespo_removed_customer';
	const ANONYMIZED_KEY       = '_anonymized';

	/**
	 * Name of a per-site key of the plugin: the blog prefix of the site and the name.
	 *
	 * @param string $name    Key name without the prefix.
	 * @param int    $blog_id Blog id, 0 for the current site.
	 * @return string
	 */
	public static function get_site_key( $name, $blog_id = 0 ) {
		global $wpdb;

		return $wpdb->get_blog_prefix( self::resolve_blog_id( $blog_id ) ) . $name;
	}

	/**
	 * Usermeta key of the contact mark of the site.
	 *
	 * @param int $blog_id Blog id, 0 for the current site.
	 * @return string
	 */
	public static function get_contact_key( $blog_id = 0 ) {
		return self::get_site_key( self::CONTACT_KEY_SUFFIX, $blog_id );
	}

	/**
	 * orgId of the Yespo account of the site, as the plugin stored it. For another site the option is read with
	 * get_blog_option(), which switches the site internally: code that writes order meta must not call it for another site.
	 *
	 * @param int $blog_id Blog id, 0 for the current site.
	 * @return string Empty when the site has no orgId (yet).
	 */
	public static function get_org_id( $blog_id = 0 ) {
		$blog_id = self::resolve_blog_id( $blog_id );

		if ( self::is_other_site( $blog_id ) ) {
			// A site that no longer exists has no options table to read.
			if ( ! get_site( $blog_id ) ) {
				return '';
			}

			$options = get_blog_option( $blog_id, self::OPTIONS_NAME, array() );
		} else {
			$options = get_option( self::OPTIONS_NAME, array() );
		}

		if ( ! is_array( $options ) || empty( $options[ self::ORG_ID_KEY ] ) ) {
			return '';
		}

		return (string) $options[ self::ORG_ID_KEY ];
	}

	/**
	 * Mark contacts of the current site as sent to the account of the site.
	 *
	 * @param int[] $user_ids User ids.
	 * @return bool False when nothing was marked (no orgId, no ids or a database error).
	 */
	public static function mark_contacts( $user_ids ) {
		$org_id = self::get_org_id();

		if ( '' === $org_id ) {
			Yespo_Site_State::log_not_sent( 'contact marks', 'the site has no orgId, nothing is marked' );
			return false;
		}

		return self::upsert_user_meta( $user_ids, self::get_contact_key(), $org_id );
	}

	/**
	 * Is the contact marked as sent to the account the site has now.
	 *
	 * @param int $user_id User id.
	 * @param int $blog_id Blog id, 0 for the current site.
	 * @return bool
	 */
	public static function is_contact_marked( $user_id, $blog_id = 0 ) {
		global $wpdb;

		$user_id = absint( $user_id );
		$org_id  = self::get_org_id( $blog_id );

		if ( ! $user_id || '' === $org_id ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s AND meta_value = %s LIMIT 1",
				$user_id,
				self::get_contact_key( $blog_id ),
				$org_id
			)
		);

		return null !== $found;
	}

	/**
	 * Does the customer have a valid contact mark on the current site or on any other site of the network.
	 *
	 * A mark is valid when its site exists (an archived, spam or deactivated site still counts) and the mark equals the orgId
	 * the site has now. The idle state of the site (archived, key rejected, plugin deactivated...) is not looked at. One query reads all marks of
	 * the customer; the current site is checked first and the check stops at the first valid mark. A single site checks
	 * its own mark only.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public static function has_valid_mark_anywhere( $user_id ) {
		return array() !== self::get_valid_mark_sites( $user_id, true );
	}

	/**
	 * Mark orders of the current site as sent to the account of the site.
	 *
	 * @param int[] $order_ids Order ids.
	 * @return bool False when nothing was marked (no orgId, no ids or a database error in the authoritative storage).
	 */
	public static function mark_orders( $order_ids ) {
		$org_id = self::get_org_id();

		if ( '' === $org_id ) {
			Yespo_Site_State::log_not_sent( 'order marks', 'the site has no orgId, nothing is marked' );
			return false;
		}

		return self::upsert_order_meta( $order_ids, self::ORDER_KEY, $org_id );
	}

	/**
	 * Is the order marked as sent to the account the site has now.
	 *
	 * @param int $order_id Order id.
	 * @return bool
	 */
	public static function is_order_marked( $order_id ) {
		global $wpdb;

		$order_id = absint( $order_id );
		$org_id   = self::get_org_id();

		if ( ! $order_id || '' === $org_id ) {
			return false;
		}

		$storage = self::get_order_storage();
		$prefix  = $wpdb->get_blog_prefix();

		$table  = $prefix . ( $storage['hpos'] ? 'wc_orders_meta' : 'postmeta' );
		$column = $storage['hpos'] ? 'order_id' : 'post_id';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE %i = %d AND meta_key = %s AND meta_value = %s LIMIT 1', $table, $column, $order_id, self::ORDER_KEY, $org_id ) );

		return null !== $found;
	}

	/**
	 * Order storage of a site, from its WooCommerce options (no WooCommerce code, no switching to the site).
	 *
	 * @param int $blog_id Blog id, 0 for the current site.
	 * @return array hpos: the orders table is the authoritative storage (otherwise posts); sync: orders are copied to the
	 *               other storage by WooCommerce.
	 */
	public static function get_order_storage( $blog_id = 0 ) {
		$blog_id = self::resolve_blog_id( $blog_id );

		return array(
			'hpos' => 'yes' === self::read_option( self::HPOS_OPTION, $blog_id ),
			'sync' => 'yes' === self::read_option( self::HPOS_SYNC_OPTION, $blog_id ),
		);
	}

	/**
	 * Pieces of SQL to select the orders of the current site and to tell marked ones from unmarked ones, for the
	 * authoritative order storage (the orders table, or posts). The order table has the alias o.
	 *
	 * Every piece is array( 'sql' => SQL with %i / %s placeholders, 'args' => their values ): names and values are never put
	 * into the SQL text. Pieces are put into a statement by order_query().
	 *
	 * - from: table with the alias, id / created / modified: the columns, eligible: orders that are exported (shop orders
	 *   only: no refunds, no checkout drafts);
	 * - customer: a SELECT of the customer ids of the eligible orders of the site (the registered customers, not guests), to be
	 *   used as "user id IN (customer)": the orders table has the customer column, posts keep it in the "_customer_user" meta;
	 * - reachable: a condition on o that holds when Yespo has someone to attach the order to: a registered customer, a billing
	 *   email or a billing / shipping phone (the order builder falls back to the shipping phone). An order without any of them
	 *   is not selected for the export;
	 * - marked: a condition on o that holds when the order carries a mark equal to the orgId of the site;
	 * - not_removed: a condition on o that holds when the order carries neither the flag of a removed customer nor
	 *   WooCommerce's "_anonymized" = "yes": the export never selects the orders that fail it. It is a NOT IN over a derived
	 *   table of the (few) flagged rows, which the database builds once from the key index (checked with EXPLAIN: an
	 *   independent subquery), not a NOT EXISTS run for every order;
	 * - from_unmarked and unmarked: used together, to select the orders without such a mark.
	 *   With the orders table, from_unmarked is from plus a LEFT JOIN of the mark (alias m) and unmarked is the condition
	 *   that finds no joined row. This is a join on purpose: the database runs NOT EXISTS on that table as a scan of the
	 *   whole meta table (tens of seconds for a million orders), while the join is an index lookup by order id (the meta
	 *   table has an index on order id and key). The join cannot repeat a selected order, because an order is selected
	 *   only when no mark row is joined to it.
	 *   With posts, from_unmarked is from and unmarked is NOT EXISTS: postmeta has no index on id and key together, a join
	 *   would read all the meta rows of every order (about fifty), while NOT EXISTS is answered from the index on the key.
	 * A site without an orgId has no valid mark: nothing is marked.
	 *
	 * @return array[] Piece name => array( 'sql' => string, 'args' => array ).
	 */
	public static function get_order_sql() {
		global $wpdb;

		$storage = self::get_order_storage();
		$prefix  = $wpdb->get_blog_prefix();
		$org_id  = self::get_org_id();

		if ( $storage['hpos'] ) {
			$eligible = "o.type = 'shop_order' AND o.status <> 'wc-checkout-draft' AND o.parent_order_id = 0";
			$parts    = array(
				'from'      => array( 'sql' => '%i o', 'args' => array( $prefix . 'wc_orders' ) ),
				'id'        => array( 'sql' => 'o.id', 'args' => array() ),
				'created'   => array( 'sql' => 'o.date_created_gmt', 'args' => array() ),
				'modified'  => array( 'sql' => 'o.date_updated_gmt', 'args' => array() ),
				'eligible'  => array( 'sql' => $eligible, 'args' => array() ),
				'customer'  => array( 'sql' => "SELECT o.customer_id FROM %i o WHERE o.customer_id > 0 AND {$eligible}", 'args' => array( $prefix . 'wc_orders' ) ),
				'reachable' => array( 'sql' => "(o.customer_id > 0 OR COALESCE(o.billing_email, '') <> '' OR EXISTS (SELECT 1 FROM %i a WHERE a.order_id = o.id AND COALESCE(a.phone, '') <> ''))", 'args' => array( $prefix . 'wc_order_addresses' ) ),
			);
			$meta        = $prefix . 'wc_orders_meta';
			$link        = 'm.order_id = o.id';
			$removed_col = 'order_id';
		} else {
			$eligible = "o.post_type IN ('shop_order', 'shop_order_placehold') AND o.post_status <> 'wc-checkout-draft' AND o.post_parent = 0";
			$parts    = array(
				'from'      => array( 'sql' => '%i o', 'args' => array( $prefix . 'posts' ) ),
				'id'        => array( 'sql' => 'o.ID', 'args' => array() ),
				'created'   => array( 'sql' => 'o.post_date_gmt', 'args' => array() ),
				'modified'  => array( 'sql' => 'o.post_modified_gmt', 'args' => array() ),
				'eligible'  => array( 'sql' => $eligible, 'args' => array() ),
				'customer'  => array( 'sql' => "SELECT CAST(cm.meta_value AS UNSIGNED) FROM %i cm JOIN %i o ON o.ID = cm.post_id WHERE cm.meta_key = '_customer_user' AND cm.meta_value > '0' AND {$eligible}", 'args' => array( $prefix . 'postmeta', $prefix . 'posts' ) ),
				'reachable' => array( 'sql' => "EXISTS (SELECT 1 FROM %i r WHERE r.post_id = o.ID AND r.meta_value <> '' AND (r.meta_key IN ('_billing_email', '_billing_phone', '_shipping_phone') OR (r.meta_key = '_customer_user' AND r.meta_value > '0')))", 'args' => array( $prefix . 'postmeta' ) ),
			);
			$meta        = $prefix . 'postmeta';
			$link        = 'm.post_id = o.ID';
			$removed_col = 'post_id';
		}

		$parts['not_removed'] = array(
			'sql'  => "{$parts['id']['sql']} NOT IN (SELECT x.removed_id FROM (SELECT {$removed_col} AS removed_id FROM %i WHERE meta_key = %s UNION SELECT {$removed_col} FROM %i WHERE meta_key = %s AND meta_value = 'yes') x)",
			'args' => array( $meta, self::REMOVED_CUSTOMER_KEY, $meta, self::ANONYMIZED_KEY ),
		);

		if ( '' === $org_id ) {
			$parts['marked']        = array( 'sql' => '1 = 0', 'args' => array() );
			$parts['from_unmarked'] = $parts['from'];
			$parts['unmarked']      = array( 'sql' => '1 = 1', 'args' => array() );

			return $parts;
		}

		$parts['marked'] = array(
			'sql'  => "EXISTS (SELECT 1 FROM %i m WHERE {$link} AND m.meta_key = %s AND m.meta_value = %s)",
			'args' => array( $meta, self::ORDER_KEY, $org_id ),
		);

		if ( $storage['hpos'] ) {
			$parts['from_unmarked'] = array(
				'sql'  => "%i o LEFT JOIN %i m ON {$link} AND m.meta_key = %s AND m.meta_value = %s",
				'args' => array( $prefix . 'wc_orders', $meta, self::ORDER_KEY, $org_id ),
			);
			$parts['unmarked']      = array( 'sql' => 'm.order_id IS NULL', 'args' => array() );
		} else {
			$parts['from_unmarked'] = $parts['from'];
			$parts['unmarked']      = array( 'sql' => 'NOT ' . $parts['marked']['sql'], 'args' => $parts['marked']['args'] );
		}

		return $parts;
	}

	/**
	 * Put the pieces of get_order_sql() into a statement.
	 *
	 * In the template {name} is replaced by the piece of that name; the %d, %s and %i placeholders of the template itself take
	 * $args in order. The values of the pieces and of $args are collected in the order the placeholders stand in the result.
	 *
	 * @param string $template Statement, for example 'SELECT COUNT(*) FROM {from} WHERE {eligible} AND {created} < %s'.
	 * @param array  $args     Values of the placeholders of the template.
	 * @return array array( 'sql' => statement with placeholders, 'args' => values ), for $wpdb->prepare().
	 */
	public static function order_query( $template, $args = array() ) {
		$pieces = self::get_order_sql();
		$args   = array_values( (array) $args );
		$sql    = '';
		$values = array();

		foreach ( (array) preg_split( '/(\{[a-z_]+\}|%[dsi])/', $template, -1, PREG_SPLIT_DELIM_CAPTURE ) as $part ) {
			if ( preg_match( '/^\{([a-z_]+)\}$/', $part, $found ) && isset( $pieces[ $found[1] ] ) ) {
				$sql   .= $pieces[ $found[1] ]['sql'];
				$values = array_merge( $values, $pieces[ $found[1] ]['args'] );
			} elseif ( preg_match( '/^%[dsi]$/', $part ) ) {
				$sql     .= $part;
				$values[] = array_shift( $args );
			} else {
				$sql .= $part;
			}
		}

		return array(
			'sql'  => $sql,
			'args' => $values,
		);
	}

	/**
	 * Write one meta value to existing users (usermeta is shared by the whole network, the key carries the site).
	 * Users that do not exist get nothing; a repeated call changes nothing. There is no transaction: after a database
	 * error some rows may already be written. The caller treats the whole batch as not marked, and the next pass writes
	 * the rest again (the upsert is idempotent).
	 *
	 * @param int[]  $user_ids   User ids.
	 * @param string $meta_key   Full usermeta key.
	 * @param string $meta_value Value.
	 * @param bool   $overwrite  False keeps the value of a row that already exists.
	 * @return bool False on a database error (or when there is nothing to write).
	 */
	public static function upsert_user_meta( $user_ids, $meta_key, $meta_value, $overwrite = true ) {
		global $wpdb;

		$user_ids = self::clean_ids( $user_ids );

		if ( empty( $user_ids ) ) {
			return false;
		}

		if ( ! self::upsert_rows( $wpdb->usermeta, 'user_id', 'umeta_id', array( 'SELECT %i FROM %i WHERE %i IN (%LIST%)', array( 'ID', $wpdb->users, 'ID' ) ), $user_ids, $meta_key, $meta_value, $overwrite ) ) {
			self::log_error( 'usermeta ' . $meta_key . ' not written: ' . $wpdb->last_error );
			self::flush_user_cache( $user_ids );
			return false;
		}

		self::flush_user_cache( $user_ids );

		return true;
	}

	/**
	 * Write one meta value to existing orders of a site, by SQL, in the order storage of that site.
	 *
	 * The storage mode is read from the options of the site; nothing is switched and WooCommerce is not asked, so it also
	 * works for another site of the network and while WooCommerce is not loaded. The other order storage (sync
	 * on, or sync off with its table there) is written after the authoritative one succeeded; a failure of the authoritative write is an error (logged,
	 * false returned, the other storage is not touched), a failure of the other one is only logged. Orders that do not
	 * exist in a storage get nothing there (only orders of type shop_order are written, refunds are not); a repeated call
	 * changes nothing. There is no transaction: after a database error some rows may already be written in the authoritative
	 * storage, while false is returned and the other storage is untouched. The caller treats the whole batch as not marked,
	 * and the next pass writes the rest again (the upsert is idempotent).
	 *
	 * @param int[]  $order_ids  Order ids of the site.
	 * @param string $meta_key   Meta key.
	 * @param string $meta_value Value.
	 * @param int    $blog_id    Blog id of the site the orders belong to, 0 for the current site.
	 * @param bool   $overwrite  False keeps the value of a row that already exists.
	 * @return bool
	 */
	public static function upsert_order_meta( $order_ids, $meta_key, $meta_value, $blog_id = 0, $overwrite = true ) {
		$order_ids = self::clean_ids( $order_ids );
		$blog_id   = self::resolve_blog_id( $blog_id );

		if ( empty( $order_ids ) ) {
			return false;
		}

		// A site that is not in the network (deleted) has no orders to write to.
		if ( self::is_other_site( $blog_id ) && ! get_site( $blog_id ) ) {
			return false;
		}

		$storage = self::get_order_storage( $blog_id );

		if ( ! self::write_order_meta_to_storage( $order_ids, $meta_key, $meta_value, $blog_id, $storage['hpos'], $overwrite ) ) {
			self::flush_order_cache( $order_ids, $blog_id );
			return false;
		}

		// The other storage gets the value too (only for the orders it has a row for), also with sync off: WooCommerce does
		// not copy it later, and a switch of the authoritative storage would find the order without it.
		if ( self::has_other_order_storage( $storage, $blog_id ) ) {
			self::write_order_meta_to_storage( $order_ids, $meta_key, $meta_value, $blog_id, ! $storage['hpos'], $overwrite );
		}

		self::flush_order_cache( $order_ids, $blog_id );

		return true;
	}

	/**
	 * Meta values of users or orders of the current site, by SQL (orders: the authoritative storage).
	 *
	 * @param string $type     Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param int[]  $ids      User ids or order ids.
	 * @param string $meta_key Full meta key (usermeta) or order meta key.
	 * @return array Id => value, only for ids that have the meta.
	 */
	public static function read_meta( $type, $ids, $meta_key ) {
		global $wpdb;

		$result = array();

		$targets = self::get_meta_tables( $type, 0 );

		list( $table, $column ) = $targets[0];

		foreach ( array_chunk( self::clean_ids( $ids ), self::CHUNK_SIZE ) as $chunk ) {
			$in = self::int_placeholders( count( $chunk ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT %i AS id, meta_value FROM %i WHERE meta_key = %s AND %i IN ({$in})", array_merge( array( $column, $table, $meta_key, $column ), $chunk ) ), ARRAY_A );

			foreach ( (array) $rows as $row ) {
				$result[ (int) $row['id'] ] = (string) $row['meta_value'];
			}
		}

		return $result;
	}

	/**
	 * Delete meta rows of users or orders of a site, each only while it still holds the value that was read before (a value
	 * changed in the meantime stays). Orders: the authoritative storage first and then the other one, where the
	 * row of every item that is gone from the authoritative storage is deleted whatever value it holds.
	 *
	 * @param string $type      Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param array  $id_values Id => value that was read.
	 * @param string $meta_key  Full meta key (usermeta) or order meta key.
	 * @param int    $blog_id   Blog id, 0 for the current site.
	 * @return bool False on a database error.
	 */
	public static function delete_meta_if( $type, $id_values, $meta_key, $blog_id = 0 ) {
		global $wpdb;

		$blog_id = self::resolve_blog_id( $blog_id );
		$ids     = self::clean_ids( array_keys( (array) $id_values ) );

		if ( empty( $ids ) ) {
			return true;
		}

		$targets = self::get_meta_tables( $type, $blog_id );

		foreach ( $targets as $index => $target ) {
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				if ( 0 === $index ) {
					$pairs  = array();
					$values = array( $target[0], $meta_key, $target[1] );

					foreach ( $chunk as $id ) {
						$pairs[]  = '(%d, %s)';
						$values[] = $id;
						$values[] = (string) $id_values[ $id ];
					}

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the pairs are fixed placeholders
					$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s AND (%i, meta_value) IN (' . implode( ', ', $pairs ) . ')', $values ) );
				} else {
					// The other storage follows the authoritative one whatever value it holds: every item whose row is gone there.
					$in = self::int_placeholders( count( $chunk ) );

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
					$deleted = $wpdb->query( $wpdb->prepare( "DELETE t FROM %i t WHERE t.meta_key = %s AND t.%i IN ({$in}) AND NOT EXISTS (SELECT 1 FROM %i a WHERE a.%i = t.%i AND a.meta_key = %s)", array_merge( array( $target[0], $meta_key, $target[1] ), $chunk, array( $targets[0][0], $targets[0][1], $target[1], $meta_key ) ) ) );
				}

				if ( false === $deleted ) {
					self::log_error( 'meta ' . $meta_key . ' not deleted: ' . $wpdb->last_error );

					if ( 0 === $index ) {
						self::flush_meta_cache( $type, $ids, $blog_id );
						return false;
					}
				}
			}
		}

		self::flush_meta_cache( $type, $ids, $blog_id );

		return true;
	}

	/**
	 * Change the value of one meta row of a user or an order of a site, only while it still holds the value that was read.
	 * For orders the other storage follows once the authoritative row changed, whatever value it holds.
	 *
	 * @param string $type     Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $id       User id or order id.
	 * @param string $meta_key Full meta key (usermeta) or order meta key.
	 * @param string $old      Value that was read.
	 * @param string $new      New value.
	 * @param int    $blog_id  Blog id, 0 for the current site.
	 * @return bool True when the row was changed (in the authoritative storage for orders).
	 */
	public static function replace_meta_if( $type, $id, $meta_key, $old, $new, $blog_id = 0 ) {
		global $wpdb;

		$blog_id = self::resolve_blog_id( $blog_id );
		$id      = absint( $id );
		$changed = false;

		foreach ( self::get_meta_tables( $type, $blog_id ) as $index => $target ) {
			if ( 0 === $index ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$rows    = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = %s WHERE meta_key = %s AND %i = %d AND meta_value = %s', $target[0], $new, $meta_key, $target[1], $id, $old ) );
				$changed = ( false !== $rows && $rows > 0 );

				if ( ! $changed ) {
					break;
				}

				continue;
			}

			// The authoritative row changed, so the other storage follows it whatever value it holds.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = %s WHERE meta_key = %s AND %i = %d', $target[0], $new, $meta_key, $target[1], $id ) );
		}

		self::flush_meta_cache( $type, array( $id ), $blog_id );

		return $changed;
	}

	/**
	 * Meta rows of users or orders of the current site whose value, read as a number, is not above a limit; the smallest
	 * values first.
	 *
	 * @param string $type                   Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param string $meta_key               Full meta key (usermeta) or order meta key.
	 * @param int    $max_value              Largest value that is returned.
	 * @param int    $limit                  Number of rows.
	 * @param bool   $skip_legacy_order_mark Orders only: leave out the orders whose mark is the old value "true" (set by 1.2.2, it
	 *                                       is not a valid mark) and that have no valid mark; under the orders table the post meta
	 *                                       of the placeholder post is read too. Leaving an order out does not drop its flag.
	 * @return array[] Each: id (int) and value (string), as stored.
	 */
	public static function list_meta_up_to( $type, $meta_key, $max_value, $limit, $skip_legacy_order_mark = false ) {
		global $wpdb;

		$targets = self::get_meta_tables( $type, 0 );

		list( $table, $column ) = $targets[0];

		$skip_sql  = '';
		$skip_args = array();

		if ( $skip_legacy_order_mark && Yespo_Send_Queue::TYPE_ORDER === $type ) {
			// An order with the old mark "true" and no valid mark waits for the conversion of its mark. Version 1.2.2 wrote "true"
			// to the post meta of the placeholder post of an order even when the orders table is the authoritative storage.
			$legacy_sql  = "EXISTS (SELECT 1 FROM %i m WHERE m.%i = f.%i AND m.meta_key = %s AND m.meta_value = 'true')";
			$legacy_args = array( $table, $column, $column, self::ORDER_KEY );

			if ( self::get_order_storage()['hpos'] ) {
				$legacy_sql  = "({$legacy_sql} OR EXISTS (SELECT 1 FROM %i pm WHERE pm.post_id = f.%i AND pm.meta_key = %s AND pm.meta_value = 'true'))";
				$legacy_args = array_merge( $legacy_args, array( $wpdb->get_blog_prefix() . 'postmeta', $column, self::ORDER_KEY ) );
			}

			$valid_sql  = 'EXISTS (SELECT 1 FROM %i v WHERE v.%i = f.%i AND v.meta_key = %s AND v.meta_value = %s)';
			$valid_args = array( $table, $column, $column, self::ORDER_KEY, self::get_org_id() );

			$skip_sql  = " AND NOT ({$legacy_sql} AND NOT {$valid_sql})";
			$skip_args = array_merge( $legacy_args, $valid_args );
		}

		// The statement is put together from fixed pieces only (every name and value goes in as a placeholder).
		$sql  = 'SELECT f.%i AS id, f.meta_value FROM %i f WHERE f.meta_key = %s AND CAST(f.meta_value AS UNSIGNED) <= %d' . $skip_sql . ' ORDER BY CAST(f.meta_value AS UNSIGNED) ASC, f.%i ASC LIMIT %d';
		$args = array_merge( array( $column, $table, $meta_key, $max_value ), $skip_args, array( $column, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- placeholders and values are built together from fixed pieces
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		$result = array();

		foreach ( (array) $rows as $row ) {
			$result[] = array(
				'id'    => (int) $row['id'],
				'value' => (string) $row['meta_value'],
			);
		}

		return $result;
	}

	/**
	 * Which of the customers or orders of the current site carry a valid mark (equal to the orgId of the site). Orders: the
	 * authoritative storage.
	 *
	 * @param string $type Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param int[]  $ids  User ids or order ids.
	 * @return int[] The ids that are marked.
	 */
	public static function get_marked_ids( $type, $ids ) {
		global $wpdb;

		$org_id = self::get_org_id();
		$ids    = self::clean_ids( $ids );

		if ( '' === $org_id || empty( $ids ) ) {
			return array();
		}

		$targets = self::get_meta_tables( $type, 0 );

		list( $table, $column ) = $targets[0];

		$meta_key = Yespo_Send_Queue::TYPE_CONTACT === $type ? self::get_contact_key() : self::ORDER_KEY;
		$marked   = array();

		foreach ( array_chunk( $ids, self::CHUNK_SIZE ) as $chunk ) {
			$in = self::int_placeholders( count( $chunk ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
			$found = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT %i FROM %i WHERE meta_key = %s AND meta_value = %s AND %i IN ({$in})", array_merge( array( $column, $table, $meta_key, $org_id, $column ), $chunk ) ) );

			foreach ( (array) $found as $id ) {
				$marked[] = (int) $id;
			}
		}

		return $marked;
	}

	/**
	 * @param int[]  $order_ids  Cleaned order ids.
	 * @param string $meta_key   Meta key.
	 * @param string $meta_value Value.
	 * @param int    $blog_id    Resolved blog id.
	 * @param bool   $hpos       True for the orders table, false for posts.
	 * @param bool   $overwrite  False keeps the value of a row that already exists.
	 * @return bool
	 */
	private static function write_order_meta_to_storage( $order_ids, $meta_key, $meta_value, $blog_id, $hpos, $overwrite ) {
		global $wpdb;

		$prefix = $wpdb->get_blog_prefix( $blog_id );

		if ( $hpos ) {
			$table  = "{$prefix}wc_orders_meta";
			$id_col = 'order_id';
			$pk_col = 'id';
			$exists = array( "SELECT %i FROM %i WHERE %i IN (%LIST%) AND type = 'shop_order'", array( 'id', "{$prefix}wc_orders", 'id' ) );
		} else {
			$table  = "{$prefix}postmeta";
			$id_col = 'post_id';
			$pk_col = 'meta_id';
			$exists = array( "SELECT %i FROM %i WHERE %i IN (%LIST%) AND post_type IN ('shop_order', 'shop_order_placehold')", array( 'ID', "{$prefix}posts", 'ID' ) );
		}

		if ( ! self::upsert_rows( $table, $id_col, $pk_col, $exists, $order_ids, $meta_key, $meta_value, $overwrite ) ) {
			self::log_error( ( $hpos ? 'orders table' : 'posts' ) . ' meta ' . $meta_key . ' of site ' . $blog_id . ' not written: ' . $wpdb->last_error );
			return false;
		}

		return true;
	}

	/**
	 * Drop the cached meta of the users after a write by SQL (the user meta cache is shared by the network).
	 *
	 * @param int[] $user_ids User ids.
	 * @return void
	 */
	private static function flush_user_cache( $user_ids ) {
		wp_cache_delete_multiple( $user_ids, 'user_meta' );
	}

	/**
	 * Drop the cached meta of the orders after a write by SQL: the posts meta cache, the WooCommerce order meta cache and,
	 * for the current site, the order objects WooCommerce keeps. The cache of another site is reached by switching the
	 * cache prefix only (not the site), so the order objects that WooCommerce of that site keeps are not cleared: the plugin
	 * reads marks and flags by SQL, and WooCommerce of the other site may show the old meta until its own cache expires.
	 *
	 * @param int[] $order_ids Order ids.
	 * @param int   $blog_id   Resolved blog id.
	 * @return void
	 */
	private static function flush_order_cache( $order_ids, $blog_id ) {
		$current  = (int) get_current_blog_id();
		$switched = self::is_other_site( $blog_id ) && function_exists( 'wp_cache_switch_to_blog' );

		if ( $switched ) {
			wp_cache_switch_to_blog( $blog_id );
		}

		try {
			foreach ( $order_ids as $order_id ) {
				wp_cache_delete( $order_id, 'post_meta' );

				if ( class_exists( 'WC_Data' ) ) {
					wp_cache_delete( \WC_Data::generate_meta_cache_key( $order_id, 'orders' ), 'orders' );
				}
			}
		} finally {
			if ( $switched ) {
				wp_cache_switch_to_blog( $current );
			}
		}

		if ( $blog_id !== $current || ! function_exists( 'wc_get_container' ) ) {
			return;
		}

		try {
			if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
				$order_cache = wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class );

				foreach ( $order_ids as $order_id ) {
					$order_cache->remove( $order_id );
				}
			}

			if (
				class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
				&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_datastore_cache_enabled' )
				&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_datastore_cache_enabled()
			) {
				wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class )->clear_cached_data( $order_ids );
			}
		} catch ( \Throwable $e ) {
			self::log_error( 'order cache not cleared: ' . $e->getMessage() );
		}
	}

	/**
	 * @param mixed $ids Ids.
	 * @return int[] Unique positive integers.
	 */
	private static function clean_ids( $ids ) {
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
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
	 * @param int $blog_id Resolved blog id.
	 * @return bool
	 */
	private static function is_other_site( $blog_id ) {
		return is_multisite() && (int) $blog_id !== (int) get_current_blog_id();
	}

	/**
	 * Option of the current site, or of another site of the network read straight from its options table (so the site
	 * is not switched).
	 *
	 * @param string $name    Option name.
	 * @param int    $blog_id Resolved blog id.
	 * @return mixed False when the option does not exist.
	 */
	private static function read_option( $name, $blog_id ) {
		global $wpdb;

		if ( ! self::is_other_site( $blog_id ) ) {
			return get_option( $name, false );
		}

		$prefix = $wpdb->get_blog_prefix( $blog_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $prefix . 'options', $name ) );

		return null === $value ? false : maybe_unserialize( $value );
	}

	/**
	 * @param string $message Message.
	 * @return void
	 */
	private static function log_error( $message ) {
		( new Yespo_Logger() )->write_to_file( 'MARKS', array( 'blog' => (int) get_current_blog_id() ), $message );
	}

	/**
	 * Meta tables the meta of users or orders of a site is kept in: the authoritative one first and, for orders, the other
	 * storage (with sync on, and with sync off when its table exists).
	 *
	 * @param string $type    Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $blog_id Blog id, 0 for the current site.
	 * @return array[] Each: table and the column that holds the user or order id.
	 */
	public static function get_meta_tables( $type, $blog_id ) {
		global $wpdb;

		if ( Yespo_Send_Queue::TYPE_CONTACT === $type ) {
			return array( array( $wpdb->usermeta, 'user_id' ) );
		}

		$blog_id = self::resolve_blog_id( $blog_id );
		$storage = self::get_order_storage( $blog_id );
		$prefix  = $wpdb->get_blog_prefix( $blog_id );
		$orders  = array( $prefix . 'wc_orders_meta', 'order_id' );
		$posts   = array( $prefix . 'postmeta', 'post_id' );

		if ( ! self::has_other_order_storage( $storage, $blog_id ) ) {
			return array( $storage['hpos'] ? $orders : $posts );
		}

		return $storage['hpos'] ? array( $orders, $posts ) : array( $posts, $orders );
	}

	/**
	 * Sites where the customer has a valid contact mark: the site exists and the mark equals the orgId the
	 * site has now. The idle state of the site (archived, deactivated in Network Admin, key rejected, plugin deactivated...) is not looked at. One query
	 * reads all marks of the customer; the current site comes first. A single site answers with its own mark only.
	 *
	 * @param int  $user_id    User id.
	 * @param bool $first_only Stop at the first valid mark.
	 * @return int[] Blog ids, the current site first.
	 */
	public static function get_valid_mark_sites( $user_id, $first_only = false ) {
		global $wpdb;

		$user_id = absint( $user_id );

		if ( ! $user_id ) {
			return array();
		}

		if ( ! is_multisite() ) {
			return self::is_contact_marked( $user_id ) ? array( (int) get_current_blog_id() ) : array();
		}

		$like = $wpdb->esc_like( $wpdb->base_prefix ) . '%' . $wpdb->esc_like( self::CONTACT_KEY_SUFFIX );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s",
				$user_id,
				$like
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return array();
		}

		$pattern = '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(?:(\d+)_)?' . preg_quote( self::CONTACT_KEY_SUFFIX, '/' ) . '$/';
		$marks   = array();

		foreach ( $rows as $row ) {
			if ( ! preg_match( $pattern, $row['meta_key'], $matches ) ) {
				continue;
			}

			$blog_id = ( isset( $matches[1] ) && '' !== $matches[1] ) ? (int) $matches[1] : 1;

			// Only the key the plugin writes for that site counts (the main site has no number in it).
			if ( $row['meta_key'] !== self::get_contact_key( $blog_id ) ) {
				continue;
			}

			$marks[ $blog_id ][] = (string) $row['meta_value'];
		}

		$current = (int) get_current_blog_id();

		if ( isset( $marks[ $current ] ) ) {
			$marks = array( $current => $marks[ $current ] ) + $marks;
		}

		$sites = array();

		foreach ( $marks as $blog_id => $values ) {
			$site = get_site( $blog_id );

			if ( ! $site ) {
				continue;
			}

			$org_id = self::get_org_id( $blog_id );

			if ( '' === $org_id || ! in_array( $org_id, $values, true ) ) {
				continue;
			}

			$sites[] = (int) $blog_id;

			if ( $first_only ) {
				break;
			}
		}

		return $sites;
	}

	/**
	 * Placeholders of an IN list of integers.
	 *
	 * @param int $count Number of values.
	 * @return string For example "%d, %d, %d".
	 */
	public static function int_placeholders( $count ) {
		return implode( ', ', array_fill( 0, max( 1, (int) $count ), '%d' ) );
	}

	/**
	 * @param string $type    Yespo_Send_Queue::TYPE_CONTACT or TYPE_ORDER.
	 * @param int[]  $ids     User ids or order ids.
	 * @param int    $blog_id Resolved blog id.
	 * @return void
	 */
	private static function flush_meta_cache( $type, $ids, $blog_id ) {
		if ( Yespo_Send_Queue::TYPE_CONTACT === $type ) {
			self::flush_user_cache( $ids );
		} else {
			self::flush_order_cache( $ids, $blog_id );
		}
	}

	/**
	 * Write one meta value to the rows of a meta table, chunk by chunk: the rows that already hold the key are found with one
	 * SELECT and updated by their primary key (when $overwrite is true), the others get a new row in one multi-row INSERT,
	 * but only when the owner exists (the owner query returns the ids that may get a row). The meta tables have no unique
	 * key, so a repeated call finds its rows and writes nothing new; two calls at the same moment can both insert.
	 *
	 * @param string $table       Meta table.
	 * @param string $id_col      Column with the id of the user or order.
	 * @param string $pk_col      Primary key column of the meta table.
	 * @param array  $owner_query SELECT of the ids that exist and its values: array( SQL with %i placeholders and %LIST% in place of the id list, values of the %i placeholders ).
	 * @param int[]  $ids         Cleaned ids.
	 * @param string $meta_key    Meta key.
	 * @param string $meta_value  Value.
	 * @param bool   $overwrite   False keeps the value of a row that already exists.
	 * @return bool False on a database error.
	 */
	private static function upsert_rows( $table, $id_col, $pk_col, $owner_query, $ids, $meta_key, $meta_value, $overwrite ) {
		global $wpdb;

		foreach ( array_chunk( $ids, self::CHUNK_SIZE ) as $chunk ) {
			$in = self::int_placeholders( count( $chunk ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT %i AS pk, %i AS owner FROM %i WHERE meta_key = %s AND %i IN ({$in})", array_merge( array( $pk_col, $id_col, $table, $meta_key, $id_col ), $chunk ) ), ARRAY_A );

			// A database error must not look like "no rows": every id would get a second row.
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				return false;
			}

			$have = array();
			$pks  = array();

			foreach ( $rows as $row ) {
				$have[ (int) $row['owner'] ] = true;
				$pks[]                       = (int) $row['pk'];
			}

			if ( $overwrite && ! empty( $pks ) ) {
				$in_pks = self::int_placeholders( count( $pks ) );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
				if ( false === $wpdb->query( $wpdb->prepare( "UPDATE %i SET meta_value = %s WHERE %i IN ({$in_pks})", array_merge( array( $table, $meta_value, $pk_col ), $pks ) ) ) ) {
					return false;
				}
			}

			$missing = array_diff( $chunk, array_keys( $have ) );

			if ( empty( $missing ) ) {
				continue;
			}

			// The owner query is a fixed statement of the callers (names as %i placeholders) with the id list put in its place.
			$owner_sql = str_replace( '%LIST%', self::int_placeholders( count( $missing ) ), $owner_query[0] );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- placeholders and values are built together from fixed pieces
			$owners = $wpdb->get_col( $wpdb->prepare( $owner_sql, array_merge( $owner_query[1], array_values( $missing ) ) ) );

			if ( ! is_array( $owners ) || ! empty( $wpdb->last_error ) ) {
				return false;
			}

			if ( empty( $owners ) ) {
				continue;
			}

			$rows_sql = array();
			$values   = array( $table, $id_col );

			foreach ( $owners as $owner ) {
				$rows_sql[] = '(%d, %s, %s)';
				$values[]   = (int) $owner;
				$values[]   = $meta_key;
				$values[]   = $meta_value;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the rows are fixed placeholders
			if ( false === $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (%i, meta_key, meta_value) VALUES ' . implode( ', ', $rows_sql ), $values ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Does the other order storage (the one that is not authoritative) take the meta written by SQL: with sync on always, with
	 * sync off when its table exists (a site where the orders table was never created has no other storage).
	 *
	 * @param array $storage Result of get_order_storage().
	 * @param int   $blog_id Resolved blog id.
	 * @return bool
	 */
	private static function has_other_order_storage( $storage, $blog_id ) {
		global $wpdb;

		if ( $storage['sync'] ) {
			return true;
		}

		// The posts tables always exist.
		if ( ! $storage['hpos'] ) {
			return self::table_exists( $wpdb->get_blog_prefix( $blog_id ) . 'wc_orders_meta' );
		}

		return true;
	}

	/**
	 * @param string $table Table name with the prefix.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;

		static $known = array();

		if ( ! isset( $known[ $table ] ) ) {
			// phpcs:ignore WordPress.DB
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

			// The name may come back in another case (a case-insensitive file system).
			$known[ $table ] = is_string( $found ) && 0 === strcasecmp( $table, $found );
		}

		return $known[ $table ];
	}
}
