<?php

namespace Yespo\Integrations\Esputnik;

use Yespo\Integrations\Products\Yespo_Product_Sync_State;
use Yespo\Integrations\Products\Yespo_Products_Api;
use Yespo\Integrations\Products\Yespo_Products_Batcher;
use Yespo\Integrations\Products\Yespo_Products_Queue_Runner;
use Yespo\Integrations\Products\Yespo_Products_Result;
use Yespo\Integrations\Products\Yespo_Products_Sync_Table;
use Yespo\Integrations\Webtracking\Yespo_Logger;
use Yespo\Integrations\Webtracking\Yespo_Logging_Remote;

/**
 * Deletions that wait to be sent to Yespo: a row of the table {prefix}yespo_pending_deletes per deleted item (type and
 * external id), blog-local like the other tables of the plugin. Contacts, orders and products are handled.
 *
 * - Recording: a permanently deleted order that was sent to the account of the site is recorded in the hooks that fire before
 *   the order is gone (woocommerce_before_delete_order, and before_delete_post for the deletions that bypass WooCommerce), when
 *   the site has a key and its account is not held by another site. A row of a repeated deletion only gets a new revision.
 *   The row is written also while the site is idle or Yespo is unavailable; the sender waits for the site.
 * - Contacts: a deleted user that was sent to the account of the site is recorded as a restorable delete (record_contact_delete(),
 *   also for another site of the network, whose table is created when it is missing), an erased user as an erasure
 *   (record_contact_erase()), with or without the mark: the contact may have reached Yespo with an order. The external id is the
 *   user id; a user can have one row of each of the two types.
 * - Products: the runner of the product queue records a product or variation that was sent and is to be deleted (it does not
 *   exist any more, or is not a product of its own any more), and drops the row of one that is wanted again (cancel()). The
 *   sender sends these in one request of the Products API per run (Yespo_Products_Api, at most the batch size; its limit of
 *   requests per minute counts) before the orders, and removes the rows of the table of the product sync. While it does, it
 *   holds the lock of the runner: no product is sent meanwhile.
 * - Sending: one sender for all types (contacts and orders through a handler map: type to request, history entry and remote
 *   log) runs from an Action Scheduler action and from the export cron of the site, under one lock of the site, so a row is
 *   never sent twice.
 *   It checks the site state first, takes at most BATCH rows of contacts and orders together, the oldest first, and stops by
 *   its time budget. A row is deleted at its final answer (2xx or any answer that is not temporary and not 401) when its
 *   revision is still the one that was selected; an order also gets one history row in yespo_order_log. A temporary error (no
 *   response, 429, 5xx) pauses the account as every send does and keeps the row; a 401 makes the site idle and keeps the row.
 * - A key of another account drops the rows (see Yespo_Account::reset_run_state()).
 *
 * The class has no constructor: Initialize may instantiate it on every request.
 */
class Yespo_Pending_Deletes
{
	// Table of the pending rows (without the blog prefix).
	const TABLE = 'yespo_pending_deletes';

	// Types of the rows.
	const TYPE_ORDER   = 'order';
	const TYPE_PRODUCT = 'product';
	// A restorable delete of a contact (erase=false) and a GDPR erasure (erase=true).
	const TYPE_CONTACT_DELETE = 'contact_delete';
	const TYPE_CONTACT_ERASE  = 'contact_erase';

	// Action Scheduler action of the sender and its group.
	const HOOK  = 'yespo_send_pending_deletes';
	const GROUP = 'yespo';

	// Site option with the expiry time of the lock of the sender; seconds after which a lock without a release is stale
	// (above the time budget of a run plus the timeout of a request).
	const LOCK_OPTION = 'yespo_pending_delete_lock';
	const LOCK_TTL    = 300;

	// Rows sent by one run.
	const BATCH = 100;
	// Seconds until the next try of the product deletes while a run of the product queue is at work.
	const PRODUCTS_BUSY_DELAY = 10;
	// Seconds a run may take (the batch limit of Action Scheduler is 30 seconds).
	const BUDGET = 25;
	// Seconds kept for the remote log entry of a failed delete, besides the timeout of a request.
	const LOG_RESERVE = 5;

	// Column sizes of the table.
	const MAX_TYPE_LENGTH = 20;
	const MAX_ID_LENGTH   = 64;

	/**
	 * Deletions recorded by this request (blog id | order id): a nested delete hook of the same order records nothing again.
	 *
	 * @var array
	 */
	private static $recorded = array();

	/**
	 * Sites whose sender action was looked for by this request (a bulk deletion looks once).
	 *
	 * @var array
	 */
	private static $scheduled = array();

	/**
	 * The hook woocommerce_before_delete_order: the order is going to be deleted for good.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function on_before_delete_order( $order_id ) {
		// A failure here must never stop the deletion.
		try {
			self::record_order( $order_id );
		} catch ( \Throwable $e ) {
			self::log( 'PENDING DELETE FAILED', 'order ' . absint( $order_id ) . ': ' . $e->getMessage() );
		}
	}

	/**
	 * The hook before_delete_post: an order deleted by WordPress, bypassing WooCommerce. A placeholder post
	 * (shop_order_placehold) and a refund never count: deleting a placeholder leaves the order in the orders table, and a
	 * refund is never sent. While the orders table is the authoritative storage only the backup post of the sync counts, and
	 * not without WooCommerce: nothing deletes the order of the orders table then.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post, as WordPress passes it.
	 * @return void
	 */
	public static function on_before_delete_post( $post_id, $post = null ) {
		try {
			if ( ! $post instanceof \WP_Post ) {
				$post = get_post( $post_id );
			}

			if ( ! $post instanceof \WP_Post || 'shop_order' !== $post->post_type ) {
				return;
			}

			$storage = Yespo_Marks::get_order_storage();

			if ( $storage['hpos'] && ( ! $storage['sync'] || ! class_exists( 'WooCommerce' ) ) ) {
				return;
			}

			self::record_order( $post->ID );
		} catch ( \Throwable $e ) {
			self::log( 'PENDING DELETE FAILED', 'post ' . absint( $post_id ) . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Record a pending delete. Nothing is recorded for a site without a key or whose account is held by another site (a copy of
	 * a site). The plugin being active on the site is not checked: a deletion caught by a process of another site of the
	 * network is sent when the site can send again.
	 *
	 * @param string $type        Type of the item (one of the TYPE_* constants).
	 * @param string $external_id Id of the item in Yespo.
	 * @param int    $blog_id     Blog id of the site, 0 for the current site.
	 * @return bool The row was written.
	 */
	public static function add( $type, $external_id, $blog_id = 0 ) {
		global $wpdb;

		$blog_id     = absint( $blog_id ) > 0 ? absint( $blog_id ) : (int) get_current_blog_id();
		$type        = (string) $type;
		$external_id = (string) $external_id;

		if ( '' === $type || '' === $external_id || strlen( $type ) > self::MAX_TYPE_LENGTH || strlen( $external_id ) > self::MAX_ID_LENGTH ) {
			self::log( 'PENDING DELETE FAILED', 'the type or the id does not fit the table: ' . substr( $type, 0, 40 ) . ' ' . substr( $external_id, 0, 80 ) );
			return false;
		}

		if ( ! Yespo_Site_State::has_key( $blog_id ) || ( is_multisite() && Yespo_Account_Registry::is_taken_by_other( $blog_id ) ) ) {
			return false;
		}

		$table = $wpdb->get_blog_prefix( $blog_id ) . self::TABLE;

		$suppress = $wpdb->suppress_errors( true );
		$written  = self::upsert( $table, $type, $external_id );
		$wpdb->suppress_errors( $suppress );

		// The table is missing (a site that was not migrated yet, a site of a network created meanwhile): create it and try again.
		if ( false === $written && ! self::table_exists( $table ) ) {
			\Yespo\Backend\ActDeact::create_pending_deletes_table( $wpdb, $wpdb->get_blog_prefix( $blog_id ) );
			$written = self::upsert( $table, $type, $external_id );
		}

		if ( false === $written ) {
			self::log( 'LOG INSERT FAILED', 'the delete of ' . $type . ' ' . $external_id . ' could not be recorded in ' . $table . ': ' . $wpdb->last_error );
			return false;
		}

		return true;
	}

	/**
	 * Queue the async action of the sender of the current site, unless one waits already (a running one does not count: it may
	 * be past its rows). The request looks once per site, so a bulk deletion does not repeat the check for every order.
	 *
	 * @param bool $once False looks again: for a long process that may have run the sender since it looked.
	 * @return void
	 */
	public static function schedule_send( $once = true ) {
		$blog_id = (int) get_current_blog_id();

		if ( $once && isset( self::$scheduled[ $blog_id ] ) ) {
			return;
		}

		self::$scheduled[ $blog_id ] = true;

		self::enqueue_action();
	}

	/**
	 * The plugin is deactivated on the current site: its waiting sender action is cancelled. The rows stay; the export cron
	 * sends them once the plugin is active again.
	 *
	 * @return void
	 */
	public static function unschedule() {
		if ( ! self::can_queue() ) {
			return;
		}

		$ids   = self::get_pending_actions( -1 );
		$store = \ActionScheduler::store();

		foreach ( (array) $ids as $id ) {
			$store->cancel_action( $id );
		}
	}

	/**
	 * The site starts again with a new account: the rows that waited for the old one and the lock of the sender are dropped.
	 *
	 * @return void
	 */
	public static function reset() {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . self::TABLE ) );
		// Contact deletes of an earlier version that were not moved yet (a failed migration step) belong to the old account too.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE action IN ('delete', 'erase') AND yespo = 0", $wpdb->prefix . 'yespo_contact_log' ) );
		$wpdb->suppress_errors( $suppress );

		delete_option( self::LOCK_OPTION );
	}

	/**
	 * The export cron: send what is pending, within the time that is left of the cron run.
	 *
	 * @param float $limit_ends Time (microtime) the time limit of the cron run ends at, 0 for none.
	 * @return void
	 */
	public static function send_in_cron( $limit_ends = 0 ) {
		$deadline = microtime( true ) + self::BUDGET;

		if ( $limit_ends > 0 ) {
			$deadline = min( $deadline, (float) $limit_ends );
		}

		self::run( $deadline, false );
	}

	/**
	 * The Action Scheduler action of the sender: send what is pending and queue the next action when rows remain.
	 *
	 * @return void
	 */
	public static function run_action() {
		self::run( microtime( true ) + self::BUDGET, true );
	}

	/**
	 * @param string $type         Type of the items.
	 * @param int[]  $external_ids Ids of the items.
	 * @return int[] Those of them that have a pending row on the current site.
	 */
	public static function get_waiting( $type, array $external_ids ) {
		global $wpdb;

		if ( empty( $external_ids ) ) {
			return array();
		}

		$in   = implode( ', ', array_fill( 0, count( $external_ids ), '%s' ) );
		$args = array_merge( array( $wpdb->prefix . self::TABLE, $type ), array_map( 'strval', $external_ids ) );

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the IN list holds %s placeholders only
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT external_id FROM %i WHERE type = %s AND external_id IN ({$in})", $args ) );
		$wpdb->suppress_errors( $suppress );

		return array_map( 'intval', (array) $found );
	}

	/**
	 * Drop pending rows of the current site: the items are wanted in Yespo again.
	 *
	 * @param string $type         Type of the items.
	 * @param int[]  $external_ids Ids of the items.
	 * @return void
	 */
	public static function cancel( $type, array $external_ids ) {
		global $wpdb;

		if ( empty( $external_ids ) ) {
			return;
		}

		$in   = implode( ', ', array_fill( 0, count( $external_ids ), '%s' ) );
		$args = array_merge( array( $wpdb->prefix . self::TABLE, $type ), array_map( 'strval', $external_ids ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the IN list holds %s placeholders only
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE type = %s AND external_id IN ({$in})", $args ) );
	}

	/**
	 * A user is being deleted: record a restorable delete of the contact for a site that sent it to its account. Called while
	 * the user and the mark are still there.
	 *
	 * @param int $user_id User id (the externalCustomerId of the contact).
	 * @param int $blog_id Blog id of the site, 0 for the current site.
	 * @return void
	 */
	public static function record_contact_delete( $user_id, $blog_id = 0 ) {
		// A failure here must never stop the deletion of the user.
		try {
			$blog_id = absint( $blog_id ) > 0 ? absint( $blog_id ) : (int) get_current_blog_id();

			if ( Yespo_Marks::is_contact_marked( $user_id, $blog_id ) ) {
				self::record_contact( self::TYPE_CONTACT_DELETE, $user_id, $blog_id );
			}
		} catch ( \Throwable $e ) {
			self::log( 'PENDING DELETE FAILED', 'contact ' . absint( $user_id ) . ': ' . $e->getMessage() );
		}
	}

	/**
	 * The personal data of a user was erased: record an erasure of the contact for the account of the current site. The mark
	 * is not asked: the contact may have reached Yespo with an order.
	 *
	 * @param int $user_id User id of an existing user.
	 * @return void
	 */
	public static function record_contact_erase( $user_id ) {
		try {
			if ( get_userdata( $user_id ) ) {
				self::record_contact( self::TYPE_CONTACT_ERASE, $user_id, (int) get_current_blog_id() );
			}
		} catch ( \Throwable $e ) {
			self::log( 'PENDING DELETE FAILED', 'erasure of contact ' . absint( $user_id ) . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Record the deletion of an order that was sent to the account of the site.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	private static function record_order( $order_id ) {
		$order_id = absint( $order_id );

		if ( ! $order_id ) {
			return;
		}

		$key = (int) get_current_blog_id() . '|' . $order_id;

		// Both hook families fire for one deletion in some storage modes.
		if ( isset( self::$recorded[ $key ] ) ) {
			return;
		}

		// Read before the order is gone; a refund or an order of another account carries no mark of the site.
		if ( ! Yespo_Marks::is_order_marked( $order_id ) ) {
			return;
		}

		if ( ! self::add( self::TYPE_ORDER, (string) $order_id ) ) {
			return;
		}

		self::$recorded[ $key ] = true;

		self::schedule_send();
	}

	/**
	 * Record a pending contact row and, on the current site, queue the sender. Another site of the network is served by its own
	 * cron.
	 *
	 * @param string $type    TYPE_CONTACT_DELETE or TYPE_CONTACT_ERASE.
	 * @param int    $user_id User id.
	 * @param int    $blog_id Blog id of the site.
	 * @return void
	 */
	private static function record_contact( $type, $user_id, $blog_id ) {
		if ( self::add( $type, (string) absint( $user_id ), $blog_id ) && (int) get_current_blog_id() === $blog_id ) {
			self::schedule_send();
		}
	}

	/**
	 * One run of the sender of the current site, under the lock of the site.
	 *
	 * @param float $deadline    Time (microtime) the run has to be over at.
	 * @param bool  $from_action The run is the Action Scheduler action: it queues the next one when rows remain.
	 * @return void
	 */
	private static function run( $deadline, $from_action ) {
		// An idle site or a site without a key sends nothing and queues nothing: the cron goes on when the site can send.
		if ( ! Yespo_Site_State::gate( 'pending deletes' ) ) {
			return;
		}

		$queue = new Yespo_Send_Queue();

		if ( $queue->is_waiting() ) {
			return;
		}

		$lock = self::take_lock();

		if ( '' === $lock ) {
			return;
		}

		$more           = false;
		$products_delay = null;

		try {
			$products_delay = self::send_products( $queue, $deadline );

			// A 401 of the products request made the site idle.
			if ( Yespo_Site_State::can_send() ) {
				$more = self::send_rows( $queue, $deadline );
			}
		} finally {
			self::release_lock( $lock );
		}

		if ( $from_action && $more ) {
			self::enqueue_action();
		} elseif ( null !== $products_delay ) {
			self::enqueue_action( $products_delay );
		}
	}

	/**
	 * Send the pending product deletes while the product sync is on and no run of the product queue is at work.
	 *
	 * @param Yespo_Send_Queue $queue    Send queue of the site.
	 * @param float            $deadline Time (microtime) the run has to be over at.
	 * @return int|null Seconds after which product rows that remain can be sent; null when none remain or something else stops
	 *                  the next run (a temporary error, a 401, an idle site).
	 */
	private static function send_products( $queue, $deadline ) {
		// While the product sync is off nothing is deleted in Yespo: the rows wait until it is on again.
		if ( $queue->is_waiting() ) {
			return null;
		}

		$state = Yespo_Product_Sync_State::get_fresh();

		if ( ! $state['enabled'] ) {
			return null;
		}

		if ( ! self::has_rows( array( self::TYPE_PRODUCT ) ) ) {
			return null;
		}

		if ( microtime( true ) + Yespo_Products_Api::TIMEOUT >= $deadline ) {
			return 0;
		}

		$lock = Yespo_Products_Queue_Runner::hold();

		if ( '' === $lock ) {
			return self::PRODUCTS_BUSY_DELAY;
		}

		try {
			return self::send_product_rows( $state, $deadline );
		} finally {
			Yespo_Products_Queue_Runner::resume( $lock );
		}
	}

	/**
	 * Send the pending product deletes, the oldest first, in one request. Every answer that is not temporary and not 401 is
	 * final: the pending rows go; the row of an accepted product leaves the table of the sync, a rejected one is marked failed
	 * there. Called while no product can be sent; the rows are read now, as a run may just have dropped some.
	 *
	 * @param array $state    State of the sync.
	 * @param float $deadline Time (microtime) the run has to be over at.
	 * @return int|null As send_products().
	 */
	private static function send_product_rows( array $state, $deadline ) {
		$rows = self::get_rows( array( self::TYPE_PRODUCT ), Yespo_Products_Batcher::get_default_size() );

		if ( empty( $rows ) ) {
			return null;
		}

		$date  = Yespo_Product_Sync_State::next_updated_date();
		$items = array();

		foreach ( $rows as $row ) {
			$items[] = array(
				'productId'   => (string) $row->external_id,
				'updatedDate' => $date,
			);
		}

		// The key has to be one of the account the sync is on for: it may have been changed while the rows were read.
		$options = Yespo_Product_Sync_State::get_account_options( $state['org_id'] );

		if ( null === $options || Yespo_Site_State::has_stopped_sending() ) {
			return null;
		}

		// The client keeps the pause and the 401 state of the account itself.
		$result = ( new Yespo_Products_Api() )->delete( $items, $options );

		Yespo_Logging_Remote::products_bulk( $result, array_column( $items, 'productId' ), true, $deadline );

		if ( Yespo_Products_Result::WAIT === $result->status ) {
			return $result->wait;
		}

		if ( Yespo_Products_Result::REFUSED === $result->status || Yespo_Products_Result::UNAUTHORIZED === $result->status ) {
			return null;
		}

		if ( $result->is_temporary() ) {
			foreach ( $rows as $row ) {
				self::keep_row( $row, $result->code );
			}

			return null;
		}

		$accepted = array();
		$rejected = array();

		foreach ( $rows as $row ) {
			if ( isset( $result->items[ $row->external_id ] ) && Yespo_Products_Result::ITEM_ACCEPTED === $result->items[ $row->external_id ]['status'] ) {
				$accepted[] = (int) $row->external_id;
			} else {
				$rejected[] = (int) $row->external_id;
			}

			self::remove_row( $row );
		}

		Yespo_Products_Sync_Table::delete( $accepted );

		if ( ! empty( $rejected ) ) {
			// A rejection during a pass over the catalog counts for it.
			$run_id = Yespo_Product_Sync_State::get_write_run_id( Yespo_Product_Sync_State::get_fresh() );
			$fields = array( 'status' => Yespo_Products_Sync_Table::STATUS_FAILED );

			if ( $run_id > 0 ) {
				$fields['run_id'] = $run_id;
			}

			Yespo_Products_Sync_Table::update_many( $rejected, $fields );
			self::log( 'PENDING DELETE', count( $rejected ) . ' products answered ' . $result->code . ', they are not sent again: ' . implode( ', ', array_slice( $rejected, 0, 20 ) ) );
		}

		return self::has_rows( array( self::TYPE_PRODUCT ) ) ? 0 : null;
	}

	/**
	 * Send the pending rows, the oldest first, at most BATCH.
	 *
	 * @param Yespo_Send_Queue $queue    Send queue of the site.
	 * @param float            $deadline Time (microtime) the run has to be over at.
	 * @return bool Rows remain and nothing stops the next run (not a temporary error, a 401 or an account that waits).
	 */
	private static function send_rows( $queue, $deadline ) {
		$handlers = self::get_handlers();

		foreach ( self::get_rows( array_keys( $handlers ) ) as $row ) {
			if ( $queue->is_waiting() ) {
				return false;
			}

			// A request, and the remote log entry that may follow it, have to end before the deadline.
			if ( microtime( true ) + Yespo_Send_Queue::REQUEST_TIMEOUT + self::LOG_RESERVE >= $deadline ) {
				return true;
			}

			// can_send() does not see what happened since the process started: the plugin deactivated here, the account taken over.
			if ( Yespo_Site_State::has_stopped_sending() ) {
				return false;
			}

			$handler = $handlers[ $row->type ];
			$result  = call_user_func( array( __CLASS__, $handler['request'] ), $row->external_id );

			// The pause, the 401 state and the success of the account; the remote log entry is written here.
			$queue->after_request( $result, '', 1000000, false, false, false );

			$status = Yespo_Send_Queue::classify( $result );

			// The key is rejected and the site is idle now: the row waits until a key works.
			if ( Yespo_Send_Queue::UNAUTHORIZED === $status ) {
				return false;
			}

			if ( Yespo_Send_Queue::TEMPORARY === $status ) {
				self::keep_row( $row, (int) $result['code'] );
				self::log_failure( $handler, $row, $result, $deadline );
				return false;
			}

			self::finish_row( $row, (int) $result['code'], $handler );

			if ( Yespo_Send_Queue::SENT !== $status ) {
				self::log( 'PENDING DELETE', $row->type . ' ' . $row->external_id . ' answered ' . (int) $result['code'] . ', it is not sent again' );
				self::log_failure( $handler, $row, $result, $deadline );
			}
		}

		return self::has_rows( array_keys( $handlers ) );
	}

	/**
	 * Handlers by type of the row: request (DELETE of the item), history (the answer is written to the log table of the type;
	 * left out for a type without one) and remote_log (the failed answer is written to the remote log); names of methods of
	 * this class.
	 *
	 * @return array
	 */
	private static function get_handlers() {
		return array(
			self::TYPE_ORDER          => array(
				'request'    => 'request_order',
				'history'    => 'add_order_history',
				'remote_log' => 'remote_log_order',
			),
			self::TYPE_CONTACT_DELETE => array(
				'request'    => 'request_contact_delete',
				'remote_log' => 'remote_log_contact',
			),
			self::TYPE_CONTACT_ERASE  => array(
				'request'    => 'request_contact_erase',
				'remote_log' => 'remote_log_contact',
			),
		);
	}

	/**
	 * @param string $external_id Order id.
	 * @return array Result of Yespo_Api_Client::request().
	 */
	private static function request_order( $external_id ) {
		return ( new Yespo_Api_Client() )->request(
			'DELETE',
			Yespo_Order::REMOTE_ORDER_YESPO_URL . '?externalOrderId=' . rawurlencode( $external_id ),
			null,
			array(
				'timeout'    => Yespo_Send_Queue::REQUEST_TIMEOUT,
				'remote_log' => false,
			)
		);
	}

	/**
	 * @param string $external_id User id.
	 * @return array Result of Yespo_Api_Client::request().
	 */
	private static function request_contact_delete( $external_id ) {
		return self::request_contact( $external_id, false );
	}

	/**
	 * @param string $external_id User id.
	 * @return array Result of Yespo_Api_Client::request().
	 */
	private static function request_contact_erase( $external_id ) {
		return self::request_contact( $external_id, true );
	}

	/**
	 * @param string $external_id User id (externalCustomerId).
	 * @param bool   $erase       A GDPR erasure, otherwise the contact can be restored in Yespo.
	 * @return array Result of Yespo_Api_Client::request().
	 */
	private static function request_contact( $external_id, $erase ) {
		return ( new Yespo_Api_Client() )->request(
			'DELETE',
			Yespo_Contact::REMOTE_CONTACT_ESPUTNIK_URL . '?externalCustomerId=' . rawurlencode( $external_id ) . '&erase=' . ( $erase ? 'true' : 'false' ),
			null,
			array(
				'timeout'    => Yespo_Send_Queue::REQUEST_TIMEOUT,
				'remote_log' => false,
			)
		);
	}

	/**
	 * One history row of an answered delete in the order log table.
	 *
	 * @param string $external_id Order id.
	 * @param int    $code        HTTP status of the answer.
	 * @return void
	 */
	private static function add_order_history( $external_id, $code ) {
		global $wpdb;

		$table = $wpdb->prefix . 'yespo_order_log';

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$written = $wpdb->insert(
			$table,
			array(
				'order_id'   => (string) $external_id,
				'action'     => 'delete',
				'status'     => (string) (int) $code,
				'created_at' => current_time( 'mysql', 1 ),
			),
			array( '%s', '%s', '%s', '%s' )
		);
		$wpdb->suppress_errors( $suppress );

		if ( ! $written ) {
			// A full id column or a broken table: the history entry is lost, so the local log tells which one.
			self::log( 'LOG INSERT FAILED', 'the delete of order ' . $external_id . ' (answer ' . (int) $code . ') could not be written to ' . $table . ': ' . $wpdb->last_error );
		}
	}

	/**
	 * The remote log entry of a failed delete of an order.
	 *
	 * @param object $row    Row of the sender.
	 * @param array  $result Result of Yespo_Api_Client::request().
	 * @return void
	 */
	private static function remote_log_order( $row, $result ) {
		Yespo_Logging_Remote::delete_order_error( $row->external_id, $result['raw_body'], (int) $result['code'], $result['error'] );
	}

	/**
	 * The remote log entry of a failed delete or erasure of a contact.
	 *
	 * @param object $row    Row of the sender.
	 * @param array  $result Result of Yespo_Api_Client::request().
	 * @return void
	 */
	private static function remote_log_contact( $row, $result ) {
		Yespo_Logging_Remote::delete_contact_error( $row->external_id, self::TYPE_CONTACT_ERASE === $row->type, $result['raw_body'], (int) $result['code'], $result['error'] );
	}

	/**
	 * Write a failed delete to the remote log, in the time that is left of the run (nothing when none is left). A 401 is never
	 * written.
	 *
	 * @param array  $handler  Handler of the type.
	 * @param object $row      Row of the sender.
	 * @param array  $result   Result of Yespo_Api_Client::request().
	 * @param float  $deadline Time (microtime) the run has to be over at.
	 * @return void
	 */
	private static function log_failure( $handler, $row, $result, $deadline ) {
		$left = $deadline - microtime( true );

		if ( $left <= 0 ) {
			return;
		}

		// Logging must not change what the sender does with the answer.
		try {
			Yespo_Logging_Remote::limit_time( $left );
			call_user_func( array( __CLASS__, $handler['remote_log'] ), $row, $result );
		} catch ( \Throwable $e ) {
			unset( $e );
		} finally {
			Yespo_Logging_Remote::limit_time( null );
		}
	}

	/**
	 * A final answer: the row is deleted, but only while it has the revision that was selected (a deletion recorded again meanwhile
	 * keeps its row), and the answer goes to the history of the type, when it has one.
	 *
	 * @param object $row     Row of the sender.
	 * @param int    $code    HTTP status of the answer.
	 * @param array  $handler Handler of the type.
	 * @return void
	 */
	private static function finish_row( $row, $code, $handler ) {
		self::remove_row( $row );

		if ( isset( $handler['history'] ) ) {
			call_user_func( array( __CLASS__, $handler['history'] ), $row->external_id, $code );
		}
	}

	/**
	 * Delete a row, only while it has the revision that was selected.
	 *
	 * @param object $row Row of the sender.
	 * @return void
	 */
	private static function remove_row( $row ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE type = %s AND external_id = %s AND rev = %d', $wpdb->prefix . self::TABLE, $row->type, $row->external_id, (int) $row->rev ) );
	}

	/**
	 * A temporary error: the row stays, with the code of the answer.
	 *
	 * @param object $row  Row of the sender.
	 * @param int    $code HTTP status of the answer, 0 without a response.
	 * @return void
	 */
	private static function keep_row( $row, $code ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET code = %d, updated_at = %s WHERE type = %s AND external_id = %s AND rev = %d', $wpdb->prefix . self::TABLE, $code, gmdate( 'Y-m-d H:i:s' ), $row->type, $row->external_id, (int) $row->rev ) );
	}

	/**
	 * @param string[] $types Types of the rows.
	 * @param int      $limit Rows at most.
	 * @return array Rows (type, external_id, rev) of the current site, the oldest first.
	 */
	private static function get_rows( $types, $limit = self::BATCH ) {
		global $wpdb;

		$list = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the IN list holds %s placeholders only, the replacements are merged into one array
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT type, external_id, rev FROM %i WHERE type IN ({$list}) ORDER BY created_at ASC, external_id ASC LIMIT %d", array_merge( array( $wpdb->prefix . self::TABLE ), $types, array( (int) $limit ) ) ) );
		$wpdb->suppress_errors( $suppress );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param string[] $types Types the sender handles.
	 * @return bool A row of the types is pending on the current site.
	 */
	private static function has_rows( $types ) {
		global $wpdb;

		$list = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the IN list holds %s placeholders only
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE type IN ({$list}) LIMIT 1", array_merge( array( $wpdb->prefix . self::TABLE ), $types ) ) );
		$wpdb->suppress_errors( $suppress );

		return null !== $found;
	}

	/**
	 * Insert the row, or give a row that is there a new revision.
	 *
	 * @param string $table       Table with the blog prefix.
	 * @param string $type        Type of the item.
	 * @param string $external_id Id of the item.
	 * @return int|false Rows affected, false on a database error.
	 */
	private static function upsert( $table, $type, $external_id ) {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (type, external_id, code, rev, created_at, updated_at) VALUES (%s, %s, %d, %d, %s, %s) ON DUPLICATE KEY UPDATE rev = rev + 1, updated_at = %s', $table, $type, $external_id, 0, 1, $now, $now, $now ) );
	}

	/**
	 * Queue the action of the sender of the current site when none waits and Action Scheduler is there.
	 *
	 * @param int $delay Seconds the action waits, 0 for an async action.
	 * @return void
	 */
	private static function enqueue_action( $delay = 0 ) {
		if ( ! self::can_queue() || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		if ( array() !== self::get_pending_actions( 1 ) ) {
			return;
		}

		if ( $delay > 0 ) {
			as_schedule_single_action( time() + (int) $delay, self::HOOK, array(), self::GROUP );
		} else {
			as_enqueue_async_action( self::HOOK, array(), self::GROUP );
		}
	}

	/**
	 * Action Scheduler is started on the current site: WooCommerce is active there (a site of a network without it has no
	 * Action Scheduler tables) and the action action_scheduler_init has run.
	 *
	 * @return bool
	 */
	private static function can_queue() {
		return ( new Yespo_Send_Queue() )->can_queue() && Yespo_Site_State::is_plugin_active_on_site( 'woocommerce/woocommerce.php' );
	}

	/**
	 * @param int $per_page Number of ids at most, -1 for all.
	 * @return int[] Ids of the actions of the sender that wait (status pending only).
	 */
	private static function get_pending_actions( $per_page ) {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => $per_page,
			),
			'ids'
		);

		return is_array( $ids ) ? array_values( $ids ) : array();
	}

	/**
	 * Take the lock of the sender (INSERT IGNORE, a stale lock is taken over with a compare-and-set).
	 *
	 * @return string The expiry that identifies the lock, empty when another run holds it.
	 */
	private static function take_lock() {
		global $wpdb;

		$now    = time();
		$expiry = (string) ( $now + self::LOCK_TTL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$added = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, self::LOCK_OPTION, $expiry ) );

		if ( 1 === $added ) {
			return $expiry;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$current = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK_OPTION ) );

		if ( null === $current || (int) $current >= $now ) {
			return '';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$taken = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $expiry, self::LOCK_OPTION, $current ) );

		return 1 === $taken ? $expiry : '';
	}

	/**
	 * Release the lock this run holds (a lock that was taken over meanwhile is left alone).
	 *
	 * @param string $expiry The value take_lock() returned.
	 * @return void
	 */
	private static function release_lock( $expiry ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK_OPTION, $expiry ) );
	}

	/**
	 * @param string $table Table name with the prefix.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	/**
	 * Write a line to the local log file.
	 *
	 * @param string $property Short name of the entry.
	 * @param string $detail   What happened.
	 * @return void
	 */
	private static function log( $property, $detail ) {
		( new Yespo_Logger() )->write_to_file( $property, array( 'blog' => (int) get_current_blog_id() ), $detail );
	}
}
