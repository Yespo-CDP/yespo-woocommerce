<?php

namespace Yespo\Integrations\Products;

use Yespo\Integrations\Esputnik\Yespo_Pending_Deletes;
use Yespo\Integrations\Esputnik\Yespo_Send_Queue;
use Yespo\Integrations\Esputnik\Yespo_Site_State;
use Yespo\Integrations\Webtracking\Yespo_Logger;
use Yespo\Integrations\Webtracking\Yespo_Logging_Remote;

/**
 * The Action Scheduler action of the product sync: sends the products of the queue (Yespo_Products_Queue) of the current
 * site and those of a pass over the catalog (Yespo_Products_Pass, or the nightly Yespo_Products_Night_Pass), a portion of
 * each by turns, so neither holds the other back.
 *
 * What happens with an id is decided from the product as it is now:
 * - it belongs to the catalog (Yespo_Product_Eligibility): it is sent, unless Yespo already accepted the same data;
 * - it does not, it was sent before (it has a row in the table of the sync) and it still exists: the action of the reason
 *   (Yespo_Product_Eligibility::get_unavailable_action()): it is set out of stock, deleted, or nothing is told to Yespo;
 * - it does not exist any more and was sent before, or its action is to delete it: its deletion is recorded in the pending
 *   deletes, which send it;
 * - anything else: nothing.
 *
 * The variations that were sent for a product and are not its variations any more (a change of its type) are queued when
 * the product is taken. A pending deletion of a product that is wanted again is dropped. The sender of the pending deletes
 * holds the lock of the run while it sends products (hold()), so a deletion and a send of a product never cross.
 *
 * One run works at a time on a site (a lock option). It takes the products in portions of the batch size and stops by its
 * time budget; while products remain, or a pass is in progress, it queues the next action. It waits for the limit of requests per minute and for the send
 * pause of the account: a temporary error keeps the products and they are sent after the pause, however often it happens.
 * A site that is idle (also after a 401) sends nothing and queues nothing, the rows stay. While the product sync is off the
 * queue is emptied.
 *
 * The class has no constructor: Initialize and the class loader may touch it on every request.
 */
class Yespo_Products_Queue_Runner
{
	// Site option with the expiry time of the lock; seconds after which a lock without a release is stale (far above the time
	// budget of a run, the mapping of a full batch and the timeout of a request together).
	const LOCK_OPTION = 'yespo_products_queue_lock';
	const LOCK_TTL    = 300;

	// Site option: size of the next batch and temporary failures in a row, only while the size or the count differ from the
	// normal ones (Yespo_Products_Batcher::get_next_size()).
	const STATE_OPTION = 'yespo_products_queue_state';

	// Seconds a run may take (the batch limit of Action Scheduler is 30 seconds). A further request is started only while the
	// timeout of a request is left.
	const BUDGET = 25;

	// Seconds until the next run after a database error.
	const ERROR_DELAY = 60;

	/**
	 * The action of the current site.
	 *
	 * @return void
	 */
	public static function run() {
		// An idle site keeps its rows and queues nothing: the minute cron queues the action again when the site can send.
		if ( ! Yespo_Site_State::gate( 'products queue' ) ) {
			return;
		}

		if ( ! class_exists( 'WooCommerce' ) || ! Yespo_Site_State::is_plugin_active_on_site( 'woocommerce/woocommerce.php' ) ) {
			return;
		}

		if ( ! Yespo_Product_Sync_State::is_enabled() ) {
			self::discard();

			return;
		}

		$lock = self::take_lock();

		// The run that holds the lock looks for rows after it releases it.
		if ( '' === $lock ) {
			return;
		}

		$delay = null;

		try {
			$delay = self::process( microtime( true ) + self::BUDGET );
		} finally {
			self::release_lock( $lock );
		}

		// Looked at after the release: rows queued meanwhile may have had their action turned away by the lock.
		if ( null !== $delay && ( Yespo_Products_Queue::has_rows() || Yespo_Products_Pass::is_running() || Yespo_Products_Night_Pass::is_running() ) && ! Yespo_Site_State::has_stopped_sending() ) {
			Yespo_Products_Queue::schedule( $delay );
		}
	}

	/**
	 * Send portions until there is nothing left, something makes the run wait or the time is used up.
	 *
	 * @param float $deadline Time (microtime) the run should be over at.
	 * @return int|null Seconds until the next run is due if rows remain; null when no run is to be queued.
	 */
	private static function process( $deadline ) {
		$queue = new Yespo_Send_Queue();

		while ( true ) {
			if ( $queue->is_waiting() ) {
				return max( 1, $queue->get_pause_until() - time() );
			}

			$wait = Yespo_Products_Limiter::get_wait();

			if ( $wait > 0 ) {
				return $wait;
			}

			$outcome = self::process_next( $queue, $deadline );

			if ( false !== $outcome ) {
				return $outcome;
			}

			if ( microtime( true ) + Yespo_Products_Api::TIMEOUT >= $deadline ) {
				return Yespo_Products_Limiter::get_wait();
			}

			// The sync may have been turned off, and the site may have become idle, while the portion was sent.
			self::flush_cache();

			if ( ! Yespo_Product_Sync_State::get_fresh()['enabled'] ) {
				self::discard();

				return null;
			}

			if ( ! Yespo_Site_State::can_send() ) {
				return null;
			}
		}
	}

	/**
	 * Take one portion of the queue, decide what each id needs and send what has to be sent.
	 *
	 * @param Yespo_Send_Queue $queue    Send queue of the site.
	 * @param array            $state    State of the sync.
	 * @param float            $deadline Time (microtime) the run should be over at.
	 * @return int|false|null As process_next().
	 */
	private static function process_queue_portion( Yespo_Send_Queue $queue, array $state, $deadline ) {
		$progress = self::read_progress();
		$size     = self::get_portion_size( $progress['size'] );
		$queued   = Yespo_Products_Queue::get_next( $size );

		if ( empty( $queued ) ) {
			return 0;
		}

		$portion = self::prepare( array_keys( $queued ), $state );

		if ( null === $portion ) {
			return self::ERROR_DELAY;
		}

		// The account or the run changed while the products were read: nothing of this portion counts.
		if ( false === $portion ) {
			return 0;
		}

		$done = array_intersect_key( $queued, array_flip( $portion['done'] ) );

		Yespo_Products_Queue::remove( $done );

		if ( empty( $portion['items'] ) ) {
			// Nothing left the queue: a deletion could not be recorded.
			return empty( $done ) ? self::ERROR_DELAY : false;
		}

		return self::send( $queue, $portion['items'], $size, $state, $deadline, $queued );
	}

	/**
	 * What an existing product needs.
	 *
	 * @param Yespo_Product_Mapper $mapper     Mapper of the portion.
	 * @param int                  $product_id Id of the product or variation.
	 * @param array|null           $row        Its row of the table of the sync.
	 * @return array|string|null As Yespo_Product_Mapper::map(); the action of Yespo_Product_Eligibility when the product is to
	 *                           be deleted or kept as it was sent; null when there is nothing to do.
	 */
	private static function map( Yespo_Product_Mapper $mapper, $product_id, $row ) {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product ) {
			self::log( 'PRODUCT NOT SENT', 'product ' . $product_id . ' cannot be loaded' );

			return null;
		}

		$reason = Yespo_Product_Eligibility::check( $product );

		if ( Yespo_Product_Eligibility::ELIGIBLE === $reason ) {
			return $mapper->map( $product, $row );
		}

		if ( ! $row ) {
			return null;
		}

		$action = Yespo_Product_Eligibility::get_unavailable_action( $reason, $product );

		if ( Yespo_Product_Eligibility::ACTION_OUT_OF_STOCK !== $action ) {
			return $action;
		}

		return $mapper->map_out_of_stock( $product_id, $product instanceof \WC_Product_Variation ? $product->get_parent_id() : 0 );
	}

	/**
	 * Send the products of a portion, in as many requests as their size needs, and store the results. No further request is
	 * started once the sync is off, or, for the pass, once the pass is not in progress.
	 *
	 * @param Yespo_Send_Queue $queue    Send queue of the site.
	 * @param array            $items    Product id => result of the mapper.
	 * @param int              $size     Batch size of the portion.
	 * @param array            $state    State of the sync the portion was built with.
	 * @param float            $deadline Time (microtime) the run should be over at.
	 * @param array|null       $queued   Product id => revision of the queue row; null for a portion of the pass.
	 * @param array|null       $cursor   Cursor of the pass; null for a portion of the queue.
	 * @return int|false|null As process_next().
	 */
	private static function send( Yespo_Send_Queue $queue, array $items, $size, array $state, $deadline, $queued, $cursor = null ) {
		$language = Yespo_Product_Mapper::get_language_code();
		$run      = self::get_run_fields( $state );
		$night    = null !== $cursor && self::is_night( $state );
		$api      = new Yespo_Products_Api();

		foreach ( Yespo_Products_Batcher::split( array_column( $items, 'payload' ), $size ) as $number => $batch ) {
			// What does not fit the time stays for the next run.
			if ( $number > 0 && microtime( true ) + Yespo_Products_Api::TIMEOUT >= $deadline ) {
				return false;
			}

			// Another process may have turned the sync off or started anew while the products were read or sent.
			if ( ! self::may_request( $state, $cursor ) ) {
				return false;
			}

			$ids = array_map( 'intval', array_column( $batch, 'productId' ) );

			// The row is there before the request: a product Yespo may hold is known even if this process dies.
			// A rejected product that is sent again has its row and stays rejected until Yespo says otherwise.
			foreach ( $ids as $id ) {
				if ( ! $items[ $id ]['was_failed'] ) {
					Yespo_Products_Sync_Table::upsert( $id, $items[ $id ]['parent_id'], array( 'status' => Yespo_Products_Sync_Table::STATUS_PENDING ) );
				}
			}

			// The last look before the request, after the rows are written: meanwhile the account may have been changed or taken
			// over by another site, or the plugin deactivated.
			$options = self::may_request( $state, $cursor ) && ! Yespo_Site_State::has_stopped_sending()
				? Yespo_Product_Sync_State::get_account_options( $state['org_id'] )
				: null;

			if ( null === $options ) {
				// The table was emptied for another account: what was written into it just now does not belong there.
				if ( self::was_reset( $state ) ) {
					Yespo_Products_Sync_Table::delete( $ids );

					return false;
				}

				// Turned off or started anew: the next look sees it. Otherwise the run stops: the site no longer sends, or the key
				// saved now is not known to be one of the account (no orgId yet; the minute cron comes back).
				return self::may_request( $state, $cursor ) ? null : false;
			}

			$result = $api->send( $batch, $language, $options );

			Yespo_Logging_Remote::products_bulk( $result, $ids, false, $deadline );

			switch ( $result->status ) {
				case Yespo_Products_Result::WAIT:
					return $result->wait;

				case Yespo_Products_Result::REFUSED:
				case Yespo_Products_Result::UNAUTHORIZED:
					// The site is idle now; what is not sent waits until it can send.
					return null;
			}

			if ( $result->is_temporary() ) {
				self::write_progress( $result, $size, count( $batch ), $state, $cursor );

				return max( 1, $queue->get_pause_until() - time() );
			}

			// A request that is too large is sent again in halves; one product that is too large is a rejected product.
			if ( $result->wants_smaller_batch() && count( $batch ) > 1 ) {
				self::write_progress( $result, $size, count( $batch ), $state, $cursor );

				return 0;
			}

			if ( ! Yespo_Product_Sync_State::is_current( $state['run_id'], $state['org_id'] ) ) {
				return 0;
			}

			// The visible pass stops at a request rejected as a whole and keeps its products; changed products and those of the
			// nightly pass are marked as rejected.
			if ( null !== $cursor && ! $night && in_array( $result->status, array( Yespo_Products_Result::BAD_REQUEST, Yespo_Products_Result::FORBIDDEN ), true ) ) {
				// The log of the stopped pass takes what is left of the run, one second at least.
				Yespo_Logging_Remote::limit_time( max( 1, $deadline - microtime( true ) ) );
				Yespo_Products_Pass::fail( $state, $result );
				Yespo_Logging_Remote::limit_time( null );

				return false;
			}

			self::write_results( $result, $ids, $items, $run );

			// A reset that came while the results were written.
			if ( self::was_reset( $state ) ) {
				Yespo_Products_Sync_Table::delete( $ids );

				return false;
			}

			if ( null === $cursor ) {
				Yespo_Products_Queue::remove( array_intersect_key( $queued, array_flip( $ids ) ) );
				delete_option( self::STATE_OPTION );
			} else {
				// The ids of the pass are in ascending order: everything up to the last of the request is done.
				$cursor['after']    = max( $ids );
				$cursor['size']     = 0;
				$cursor['failures'] = 0;

				self::store_cursor( $state, $cursor );
			}
		}

		return false;
	}

	/**
	 * Store the answer about the products of one request. An answer that says nothing about the single products (the request
	 * was rejected as a whole) fails all of them: it would be rejected again as it is.
	 *
	 * @param Yespo_Products_Result $result Result of the request.
	 * @param int[]                 $ids    Ids of the sent products.
	 * @param array                 $items  Product id => result of the mapper.
	 * @param array                 $run    Run fields of the rows.
	 * @return void
	 */
	private static function write_results( Yespo_Products_Result $result, array $ids, array $items, array $run ) {
		$rejected = array();

		foreach ( $ids as $id ) {
			$accepted = isset( $result->items[ $id ] ) && Yespo_Products_Result::ITEM_ACCEPTED === $result->items[ $id ]['status'];

			if ( $accepted ) {
				$fields = array(
					'status'       => Yespo_Products_Sync_Table::STATUS_ACCEPTED,
					'payload_hash' => $items[ $id ]['payload_hash'],
				);

				// An out-of-stock update names no tags: the ones of the last full send stay.
				if ( null !== $items[ $id ]['tag_keys'] ) {
					$fields['tag_keys'] = $items[ $id ]['tag_keys'];
				}
			} else {
				$fields     = array( 'status' => Yespo_Products_Sync_Table::STATUS_FAILED );
				$rejected[] = $id . ( isset( $result->items[ $id ] ) ? ' ' . $result->items[ $id ]['code'] : '' );

				if ( null !== $items[ $id ]['retries'] ) {
					$fields['retries'] = $items[ $id ]['retries'];
				}
			}

			Yespo_Products_Sync_Table::upsert( $id, $items[ $id ]['parent_id'], $fields + $run );
		}

		if ( ! empty( $rejected ) ) {
			self::log( 'PRODUCTS REJECTED', 'answer ' . $result->code . ', ' . count( $rejected ) . ' of ' . count( $ids ) . ': ' . implode( ', ', array_slice( $rejected, 0, 20 ) ) );
		}
	}

	/**
	 * Which of the ids are products or variations that exist (in the trash too).
	 *
	 * @param int[] $ids Ids.
	 * @return int[]|null Null when the database could not be asked.
	 */
	private static function get_existing( array $ids ) {
		global $wpdb;

		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE ID IN ({$in}) AND post_type IN ('product', 'product_variation')", array_merge( array( $wpdb->posts ), $ids ) ) );

		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		return array_map( 'intval', $found );
	}

	/**
	 * Nothing waits for the product sync any more (it is off, or the account of the site is a new one): the rows of the queue
	 * and the kept batch size are dropped.
	 *
	 * @return void
	 */
	public static function discard() {
		Yespo_Products_Queue::clear();
		delete_option( self::STATE_OPTION );
	}

	/**
	 * Keep the runs of the current site from sending while the caller sends something that must not cross a product send.
	 *
	 * @return string The lock to give back to resume(), empty when a run is at work.
	 */
	public static function hold() {
		return self::take_lock();
	}

	/**
	 * Give the lock of hold() back. A run that found it taken has queued nothing, so the action is looked after here.
	 *
	 * @param string $lock The value hold() returned.
	 * @return void
	 */
	public static function resume( $lock ) {
		self::release_lock( $lock );
		Yespo_Products_Queue::watch();
	}

	/**
	 * Drop the object cache of this process (a persistent cache keeps its data).
	 *
	 * @return void
	 */
	private static function flush_cache() {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * @return array{size: int, failures: int} Size 0 means the default.
	 */
	private static function read_progress() {
		$stored = get_option( self::STATE_OPTION );

		return array(
			'size'     => isset( $stored['size'] ) ? (int) $stored['size'] : 0,
			'failures' => isset( $stored['failures'] ) ? (int) $stored['failures'] : 0,
		);
	}

	/**
	 * Keep the size of the next batch and the failures in a row after a request that keeps its products. The queue and the
	 * pass keep their own: a success of one says nothing about the batch of the other.
	 *
	 * @param Yespo_Products_Result $result Result of the request.
	 * @param int                   $size   Batch size of the portion.
	 * @param int                   $sent   Number of products of the request.
	 * @param array                 $state  State of the sync the portion was built with.
	 * @param array|null            $cursor Cursor of the pass; null for a portion of the queue.
	 * @return void
	 */
	private static function write_progress( Yespo_Products_Result $result, $size, $sent, array $state, $cursor ) {
		$failures = null === $cursor ? self::read_progress()['failures'] : $cursor['failures'];

		// 429 is not a failure of the batch.
		if ( in_array( $result->status, array( Yespo_Products_Result::SERVER_ERROR, Yespo_Products_Result::NETWORK ), true ) ) {
			$failures++;
		}

		$next = Yespo_Products_Batcher::get_next_size( $result, $size, $sent, $failures );

		// The count starts again when the size changes.
		$progress = array(
			'size'     => $next,
			'failures' => $next === $size ? $failures : 0,
		);

		if ( null === $cursor ) {
			update_option( self::STATE_OPTION, $progress, false );
		} else {
			self::store_cursor( $state, $progress + $cursor );
		}
	}

	/**
	 * Take the lock of the run (INSERT IGNORE, a stale lock is taken over with a compare-and-set).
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
	 * Write a line to the local log file.
	 *
	 * @param string $property Short name of the entry.
	 * @param string $detail   What happened.
	 * @return void
	 */
	private static function log( $property, $detail ) {
		( new Yespo_Logger() )->write_to_file( $property, array( 'blog' => (int) get_current_blog_id() ), $detail );
	}

	/**
	 * Take one portion, from the unfinished pass over the catalog or from the queue, by turns while both have something.
	 *
	 * @param Yespo_Send_Queue $queue    Send queue of the site (the pause of the account).
	 * @param float            $deadline Time (microtime) the run should be over at.
	 * @return int|false|null False when the next portion may follow; otherwise as process().
	 */
	private static function process_next( Yespo_Send_Queue $queue, $deadline ) {
		// Nothing of the previous portion, and no older copy of a product, stays in memory.
		self::flush_cache();

		$state  = Yespo_Product_Sync_State::get_fresh();
		$cursor = self::get_pass_cursor( $state );

		if ( null === $cursor ) {
			return self::process_queue_portion( $queue, $state, $deadline );
		}

		$from_queue = $cursor['queue_turn'] && Yespo_Products_Queue::has_rows();

		// Stored before the portion is worked on: a run that dies does not give the same side the next turn again.
		$cursor['queue_turn'] = ! $from_queue;

		self::store_cursor( $state, $cursor );

		return $from_queue ? self::process_queue_portion( $queue, $state, $deadline ) : self::process_pass_portion( $queue, $state, $cursor, $deadline );
	}

	/**
	 * Take the next ids of the pass, decide what each needs, send what has to be sent and move the cursor past what is done.
	 *
	 * @param Yespo_Send_Queue $queue    Send queue of the site.
	 * @param array            $state    State of the sync.
	 * @param array            $cursor   Cursor of the pass.
	 * @param float            $deadline Time (microtime) the run should be over at.
	 * @return int|false|null As process_next().
	 */
	private static function process_pass_portion( Yespo_Send_Queue $queue, array $state, array $cursor, $deadline ) {
		$night = self::is_night( $state );
		$size  = self::get_portion_size( $cursor['size'] );
		$ids   = Yespo_Products_Pass::get_next_ids( $cursor, $night ? $state['night_run_id'] : $state['run_id'], $size );

		if ( null === $ids ) {
			return self::ERROR_DELAY;
		}

		if ( empty( $ids ) ) {
			if ( $night ) {
				Yespo_Products_Night_Pass::finish_phase( $state, $cursor );
			} else {
				Yespo_Products_Pass::finish_phase( $state, $cursor );
			}

			return false;
		}

		$portion = self::prepare( $ids, $state, $night );

		if ( null === $portion ) {
			return self::ERROR_DELAY;
		}

		if ( false === $portion ) {
			return 0;
		}

		if ( ! empty( $portion['items'] ) ) {
			// The cursor moves with every answered request.
			$outcome = self::send( $queue, $portion['items'], $size, $state, $deadline, null, $cursor );

			if ( false !== $outcome ) {
				return $outcome;
			}

			// Stopped between two requests, or by an error: the rest of the portion is read again.
			$rest   = Yespo_Product_Sync_State::get_fresh();
			$cursor = self::get_pass_cursor( $rest );

			if ( null === $cursor || self::is_night( $rest ) !== $night || $cursor['after'] < max( array_keys( $portion['items'] ) ) ) {
				return false;
			}
		}

		// A deletion that could not be recorded is tried again from the same place.
		if ( count( $portion['done'] ) + count( $portion['items'] ) < count( $ids ) ) {
			return self::ERROR_DELAY;
		}

		$cursor['after'] = max( $ids );

		self::store_cursor( $state, $cursor );

		return false;
	}

	/**
	 * Decide what each id needs from the product as it is now, and do what needs no request: a skip of an unchanged product,
	 * the result of a product that cannot be read, the pending deletion of one that is gone or is to be deleted.
	 *
	 * "retries" of a rejected row count the nightly re-sends. The nightly pass leaves a row that reached the limit alone and
	 * adds one when it sends a rejected row again. A changed product (the queue) and the visible pass, which the
	 * administrator starts anew, send every rejected row and set the count back to 0.
	 *
	 * @param int[] $ids   Ids of a portion.
	 * @param array $state State of the sync.
	 * @param bool  $night The portion is one of the nightly pass.
	 * @return array|false|null items (id => result of the mapper, to be sent, with was_failed and the retries to store if it
	 *                          is rejected, null to keep them) and done (ids that need nothing more); false when the account or
	 *                          the run changed meanwhile; null when the database could not be asked.
	 */
	private static function prepare( array $ids, array $state, $night = false ) {
		$existing = self::get_existing( $ids );

		// Without a reliable answer every product would look deleted.
		if ( null === $existing ) {
			return null;
		}

		Yespo_Product_Mapper::prime_caches( $existing );

		self::queue_left_variations( $ids );

		$rows      = Yespo_Products_Sync_Table::get_many( $ids );
		$awaiting  = array_flip( Yespo_Pending_Deletes::get_waiting( Yespo_Pending_Deletes::TYPE_PRODUCT, $ids ) );
		$wanted    = array();
		$existing  = array_flip( $existing );
		$mapper    = new Yespo_Product_Mapper();
		$items     = array();
		$done      = array();
		$gone      = array();
		$unchanged = array();
		$broken    = array();

		foreach ( $ids as $id ) {
			$row    = isset( $rows[ $id ] ) ? $rows[ $id ] : null;
			$failed = $row && Yespo_Products_Sync_Table::STATUS_FAILED === $row['status'];

			if ( ! isset( $existing[ $id ] ) ) {
				if ( $row ) {
					$gone[] = $id;
				} else {
					$done[] = $id;
				}

				continue;
			}

			// A deletion that waits may have reached Yespo already (a request without an answer): the data is not skipped as
			// unchanged.
			if ( $row && isset( $awaiting[ $id ] ) ) {
				$row['payload_hash'] = null;
			}

			// One product that cannot be read must not hold back the others.
			try {
				$mapped = self::map( $mapper, $id, $row );
			} catch ( \Throwable $e ) {
				self::log( 'PRODUCT NOT SENT', 'product ' . $id . ': ' . $e->getMessage() );

				$broken[ $id ] = $row ? $row['parent_id'] : 0;
				$done[]        = $id;

				continue;
			}

			if ( Yespo_Product_Eligibility::ACTION_DELETE === $mapped ) {
				$gone[] = $id;

				continue;
			}

			// Yespo is to have it: a deletion that waits for it must not be sent any more.
			if ( null !== $mapped && isset( $awaiting[ $id ] ) ) {
				$wanted[] = $id;
			}

			if ( null === $mapped ) {
				$done[] = $id;
			} elseif ( Yespo_Product_Eligibility::ACTION_KEEP === $mapped || ( $night && $failed && $row['retries'] >= Yespo_Products_Night_Pass::MAX_RETRIES ) ) {
				// Nothing to send: the product is left as it was sent, or it was rejected as often as the nightly pass tries and
				// waits for a change. The pass has seen it.
				$unchanged[] = $id;
				$done[]      = $id;
			} elseif ( false === wp_json_encode( $mapped['payload'] ) ) {
				// A value a request cannot carry (NAN or INF from a filter) would have the whole request refused.
				self::log( 'PRODUCT NOT SENT', 'product ' . $id . ': its data cannot be encoded as JSON' );

				$broken[ $id ] = $mapped['parent_id'];
				$done[]        = $id;
			} elseif ( $row && Yespo_Products_Sync_Table::STATUS_ACCEPTED === $row['status'] && $row['payload_hash'] === $mapped['payload_hash'] ) {
				$unchanged[] = $id;
				$done[]      = $id;
			} else {
				$retries = 0;

				if ( $night ) {
					$retries = $failed ? $row['retries'] + 1 : null;
				}

				$items[ $id ] = $mapped + array(
					'was_failed' => $failed,
					'retries'    => $retries,
				);
			}
		}

		if ( ! Yespo_Product_Sync_State::is_current( $state['run_id'], $state['org_id'] ) ) {
			return false;
		}

		// The hash goes first: the product has to be sent again also when this run does not get to it.
		if ( ! empty( $wanted ) ) {
			Yespo_Products_Sync_Table::update_many( $wanted, array( 'payload_hash' => null ) );
			Yespo_Pending_Deletes::cancel( Yespo_Pending_Deletes::TYPE_PRODUCT, $wanted );
		}

		$run = self::get_run_fields( $state );

		if ( ! empty( $unchanged ) && ! empty( $run ) ) {
			Yespo_Products_Sync_Table::update_many( $unchanged, $run );
		}

		foreach ( $broken as $id => $parent_id ) {
			$fields = array( 'status' => Yespo_Products_Sync_Table::STATUS_FAILED ) + $run;

			Yespo_Products_Sync_Table::upsert( $id, $parent_id, $night ? $fields : $fields + array( 'retries' => 0 ) );
		}

		if ( ! empty( $broken ) && self::was_reset( $state ) ) {
			Yespo_Products_Sync_Table::delete( array_keys( $broken ) );

			return false;
		}

		$recorded = false;

		foreach ( $gone as $id ) {
			if ( Yespo_Pending_Deletes::add( Yespo_Pending_Deletes::TYPE_PRODUCT, (string) $id ) ) {
				$done[]   = $id;
				$recorded = true;
			}
		}

		if ( $recorded ) {
			Yespo_Pending_Deletes::schedule_send( false );
		}

		return array(
			'items' => $items,
			'done'  => $done,
		);
	}

	/**
	 * Queue the variations that were sent for the products among the ids and are not their variations any more, so that each
	 * is decided as any other id: the type of the product changed, or the variation was removed without a hook. Those that
	 * are in the portion are decided already.
	 *
	 * @param int[] $ids Ids of a portion.
	 * @return void
	 */
	private static function queue_left_variations( array $ids ) {
		$parents = Yespo_Products_Sync_Table::get_parent_ids( $ids );

		if ( empty( $parents ) ) {
			return;
		}

		$current  = array_flip( Yespo_Product_Hooks::get_variation_ids( array_values( array_unique( $parents ) ) ) );
		$variable = array();
		$left     = array();

		foreach ( $parents as $id => $parent_id ) {
			if ( ! isset( $variable[ $parent_id ] ) ) {
				// A product that cannot be read must not hold back the others.
				try {
					$variable[ $parent_id ] = Yespo_Product_Eligibility::has_variations( $parent_id );
				} catch ( \Throwable $e ) {
					self::log( 'PRODUCT NOT SENT', 'product ' . $parent_id . ': ' . $e->getMessage() );

					$variable[ $parent_id ] = true;
				}
			}

			if ( ! $variable[ $parent_id ] || ! isset( $current[ $id ] ) ) {
				$left[] = $id;
			}
		}

		$left = array_diff( $left, $ids );

		if ( ! empty( $left ) ) {
			Yespo_Products_Queue::add( $left );
		}
	}

	/**
	 * @param int $kept Kept size of the next batch, 0 for the default.
	 * @return int
	 */
	private static function get_portion_size( $kept ) {
		$default = Yespo_Products_Batcher::get_default_size();

		return $kept > 0 ? min( (int) $kept, $default ) : $default;
	}

	/**
	 * @param array $state State of the sync.
	 * @return array Fields a result sets on a row to mark it for the unfinished pass; empty without one.
	 */
	private static function get_run_fields( array $state ) {
		$run_id = Yespo_Product_Sync_State::get_write_run_id( $state );

		return $run_id > 0 ? array( 'run_id' => $run_id ) : array();
	}

	/**
	 * May a request for a portion be made now: the sync is on, the account and the run are those the portion was built with,
	 * and for a portion of a pass that pass is still unfinished and not stopped.
	 *
	 * @param array      $state  State of the sync the portion was built with.
	 * @param array|null $cursor Cursor of the pass; null for a portion of the queue.
	 * @return bool
	 */
	private static function may_request( array $state, $cursor ) {
		$now = Yespo_Product_Sync_State::get_fresh();

		if ( ! $now['enabled'] || $now['run_id'] !== $state['run_id'] || $now['org_id'] !== $state['org_id'] ) {
			return false;
		}

		if ( null === $cursor ) {
			return true;
		}

		if ( self::is_night( $state ) ) {
			return $now['night_run_id'] === $state['night_run_id'] && null !== Yespo_Products_Night_Pass::get_cursor( $now );
		}

		return Yespo_Product_Sync_State::RUN_IN_PROGRESS === $now['run'];
	}

	/**
	 * Was the state reset for an account since the portion was built (another orgId, or a takeover, which leaves no run)? Turning
	 * the sync off and on again is not a reset.
	 *
	 * @param array $state State of the sync the portion was built with.
	 * @return bool
	 */
	private static function was_reset( array $state ) {
		$now = Yespo_Product_Sync_State::get_fresh();

		return $now['org_id'] !== $state['org_id'] || ( $state['run_id'] > 0 && 0 === $now['run_id'] );
	}

	/**
	 * The cursor of the pass that goes on: the visible one while it is in progress, else the nightly one.
	 *
	 * @param array $state State of the sync.
	 * @return array|null As Yespo_Products_Pass::get_cursor().
	 */
	private static function get_pass_cursor( array $state ) {
		return Yespo_Product_Sync_State::RUN_IN_PROGRESS === $state['run'] ? Yespo_Products_Pass::get_cursor( $state ) : Yespo_Products_Night_Pass::get_cursor( $state );
	}

	/**
	 * @param array $state State a portion of a pass was taken with.
	 * @return bool It was one of the nightly pass.
	 */
	private static function is_night( array $state ) {
		return Yespo_Product_Sync_State::RUN_IN_PROGRESS !== $state['run'];
	}

	/**
	 * Store the cursor of the pass a portion belongs to, while that pass is still the one of the site.
	 *
	 * @param array $state  State the portion was taken with.
	 * @param array $cursor Cursor.
	 * @return void
	 */
	private static function store_cursor( array $state, array $cursor ) {
		if ( self::is_night( $state ) ) {
			Yespo_Product_Sync_State::update_night( $state['night_run_id'], $state['org_id'], array( 'night_cursor' => $cursor ) );
		} else {
			Yespo_Product_Sync_State::update_run( $state['run_id'], $state['org_id'], array( 'cursor' => $cursor ) );
		}
	}
}
