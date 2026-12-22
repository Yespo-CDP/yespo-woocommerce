<?php

namespace Yespo\Integrations\Products;

use Yespo\Integrations\Esputnik\Yespo_Pending_Deletes;
use Yespo\Integrations\Esputnik\Yespo_Send_Queue;
use Yespo\Integrations\Esputnik\Yespo_Site_State;
use Yespo\Integrations\Webtracking\Yespo_Logger;

/**
 * The Action Scheduler action of the product sync: sends the products of the queue (Yespo_Products_Queue) of the current site.
 *
 * What happens with a queued id is decided from the product as it is now:
 * - it belongs to the catalog (Yespo_Product_Eligibility): it is sent, unless Yespo already accepted the same data;
 * - it does not, it was sent before (it has a row in the table of the sync) and it still exists: it is set out of stock;
 * - it does not exist any more and was sent before: its deletion is recorded in the pending deletes, which send it;
 * - anything else: nothing.
 *
 * One run works at a time on a site (a lock option). It takes the products in portions of the batch size and stops by its
 * time budget; while products remain it queues the next action. It waits for the limit of requests per minute and for the send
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
		if ( null !== $delay && Yespo_Products_Queue::has_rows() ) {
			Yespo_Products_Queue::schedule( $delay );
		}
	}

	/**
	 * Send portions of the queue until it is empty, something makes the run wait or the time is used up.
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

			$outcome = self::process_portion( $queue, $deadline );

			if ( false !== $outcome ) {
				return $outcome;
			}

			if ( microtime( true ) + Yespo_Products_Api::TIMEOUT >= $deadline ) {
				return Yespo_Products_Limiter::get_wait();
			}

			// The sync may have been turned off, and the site may have become idle, while the portion was sent.
			self::flush_cache();

			if ( ! Yespo_Product_Sync_State::is_enabled() ) {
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
	 * @param Yespo_Send_Queue $queue    Send queue of the site (the pause of the account).
	 * @param float            $deadline Time (microtime) the run should be over at.
	 * @return int|false|null False when the next portion may follow; otherwise as process().
	 */
	private static function process_portion( Yespo_Send_Queue $queue, $deadline ) {
		// Nothing of the previous portion, and no older copy of a product, stays in memory.
		self::flush_cache();

		$state    = Yespo_Product_Sync_State::get();
		$progress = self::read_progress();
		$default  = Yespo_Products_Batcher::get_default_size();
		$size     = $progress['size'] > 0 ? min( $progress['size'], $default ) : $default;
		$queued   = Yespo_Products_Queue::get_next( $size );

		if ( empty( $queued ) ) {
			return 0;
		}

		$ids      = array_keys( $queued );
		$existing = self::get_existing( $ids );

		// Without a reliable answer every product would look deleted.
		if ( null === $existing ) {
			return self::ERROR_DELAY;
		}

		Yespo_Product_Mapper::prime_caches( $existing );

		$rows      = Yespo_Products_Sync_Table::get_many( $ids );
		$existing  = array_flip( $existing );
		$mapper    = new Yespo_Product_Mapper();
		$items     = array();
		$done      = array();
		$gone      = array();
		$unchanged = array();
		$broken    = array();

		foreach ( $ids as $id ) {
			$row = isset( $rows[ $id ] ) ? $rows[ $id ] : null;

			if ( ! isset( $existing[ $id ] ) ) {
				if ( $row ) {
					$gone[] = $id;
				} else {
					$done[ $id ] = $queued[ $id ];
				}

				continue;
			}

			// One product that cannot be read must not hold back the queue.
			try {
				$mapped = self::map( $mapper, $id, $row );
			} catch ( \Throwable $e ) {
				self::log( 'PRODUCT NOT SENT', 'product ' . $id . ': ' . $e->getMessage() );

				$broken[]    = $id;
				$done[ $id ] = $queued[ $id ];

				continue;
			}

			if ( null === $mapped ) {
				$done[ $id ] = $queued[ $id ];
			} elseif ( $row && Yespo_Products_Sync_Table::STATUS_ACCEPTED === $row['status'] && $row['payload_hash'] === $mapped['payload_hash'] ) {
				$unchanged[] = $id;
				$done[ $id ] = $queued[ $id ];
			} else {
				$items[ $id ] = $mapped;
			}
		}

		// The account or the run changed while the products were read: nothing of this portion counts.
		if ( ! Yespo_Product_Sync_State::is_current( $state['run_id'], $state['org_id'] ) ) {
			return 0;
		}

		// Rows seen by a full pass in progress are counted for it.
		$run = Yespo_Product_Sync_State::RUN_IN_PROGRESS === $state['run'] ? array( 'run_id' => $state['run_id'] ) : array();

		if ( ! empty( $unchanged ) && ! empty( $run ) ) {
			Yespo_Products_Sync_Table::update_many( $unchanged, $run );
		}

		foreach ( $broken as $id ) {
			Yespo_Products_Sync_Table::upsert( $id, isset( $rows[ $id ] ) ? $rows[ $id ]['parent_id'] : 0, array( 'status' => Yespo_Products_Sync_Table::STATUS_FAILED ) + $run );
		}

		$recorded = false;

		foreach ( $gone as $id ) {
			if ( Yespo_Pending_Deletes::add( Yespo_Pending_Deletes::TYPE_PRODUCT, (string) $id ) ) {
				$done[ $id ] = $queued[ $id ];
				$recorded    = true;
			}
		}

		if ( $recorded ) {
			Yespo_Pending_Deletes::schedule_send( false );
		}

		Yespo_Products_Queue::remove( $done );

		if ( empty( $items ) ) {
			// Nothing left the queue: a deletion could not be recorded.
			return empty( $done ) ? self::ERROR_DELAY : false;
		}

		return self::send( $queue, $items, $queued, $size, $state, $deadline );
	}

	/**
	 * What an existing product needs.
	 *
	 * @param Yespo_Product_Mapper $mapper     Mapper of the portion.
	 * @param int                  $product_id Id of the product or variation.
	 * @param array|null           $row        Its row of the table of the sync.
	 * @return array|null As Yespo_Product_Mapper::map(); null when there is nothing to send.
	 */
	private static function map( Yespo_Product_Mapper $mapper, $product_id, $row ) {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product ) {
			self::log( 'PRODUCT NOT SENT', 'product ' . $product_id . ' cannot be loaded' );

			return null;
		}

		if ( Yespo_Product_Eligibility::ELIGIBLE === Yespo_Product_Eligibility::check( $product ) ) {
			return $mapper->map( $product, $row );
		}

		if ( ! $row ) {
			return null;
		}

		return $mapper->map_out_of_stock( $product_id, $product instanceof \WC_Product_Variation ? $product->get_parent_id() : 0 );
	}

	/**
	 * Send the products of a portion, in as many requests as their size needs, and store the results.
	 *
	 * @param Yespo_Send_Queue $queue    Send queue of the site.
	 * @param array            $items    Product id => result of the mapper.
	 * @param array            $queued   Product id => revision of the queue row.
	 * @param int              $size     Batch size of the portion.
	 * @param array            $state    State of the sync the portion was built with.
	 * @param float            $deadline Time (microtime) the run should be over at.
	 * @return int|false|null As process_portion().
	 */
	private static function send( Yespo_Send_Queue $queue, array $items, array $queued, $size, array $state, $deadline ) {
		$language = Yespo_Product_Mapper::get_language_code();
		$run      = Yespo_Product_Sync_State::RUN_IN_PROGRESS === $state['run'] ? array( 'run_id' => $state['run_id'] ) : array();
		$api      = new Yespo_Products_Api();

		foreach ( Yespo_Products_Batcher::split( array_column( $items, 'payload' ), $size ) as $number => $batch ) {
			// What does not fit the time stays in the queue.
			if ( $number > 0 && microtime( true ) + Yespo_Products_Api::TIMEOUT >= $deadline ) {
				return false;
			}

			$ids = array_map( 'intval', array_column( $batch, 'productId' ) );

			// The row is there before the request: a product Yespo may hold is known even if this process dies.
			foreach ( $ids as $id ) {
				Yespo_Products_Sync_Table::upsert( $id, $items[ $id ]['parent_id'], array( 'status' => Yespo_Products_Sync_Table::STATUS_PENDING ) + $run );
			}

			$result = $api->send( $batch, $language );

			switch ( $result->status ) {
				case Yespo_Products_Result::WAIT:
					return $result->wait;

				case Yespo_Products_Result::REFUSED:
				case Yespo_Products_Result::UNAUTHORIZED:
					// The site is idle now; the rows wait until it can send.
					return null;
			}

			if ( $result->is_temporary() ) {
				self::write_progress( $result, $size, count( $batch ) );

				return max( 1, $queue->get_pause_until() - time() );
			}

			// A request that is too large is sent again in halves; one product that is too large is a rejected product.
			if ( $result->wants_smaller_batch() && count( $batch ) > 1 ) {
				self::write_progress( $result, $size, count( $batch ) );

				return 0;
			}

			if ( ! Yespo_Product_Sync_State::is_current( $state['run_id'], $state['org_id'] ) ) {
				return 0;
			}

			self::write_results( $result, $ids, $items, $run );
			Yespo_Products_Queue::remove( array_intersect_key( $queued, array_flip( $ids ) ) );
			delete_option( self::STATE_OPTION );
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
	 * Keep the size of the next batch and the failures in a row after a request that keeps its products.
	 *
	 * @param Yespo_Products_Result $result Result of the request.
	 * @param int                   $size   Batch size of the portion.
	 * @param int                   $sent   Number of products of the request.
	 * @return void
	 */
	private static function write_progress( Yespo_Products_Result $result, $size, $sent ) {
		$failures = self::read_progress()['failures'];

		// 429 is not a failure of the batch.
		if ( in_array( $result->status, array( Yespo_Products_Result::SERVER_ERROR, Yespo_Products_Result::NETWORK ), true ) ) {
			$failures++;
		}

		$next = Yespo_Products_Batcher::get_next_size( $result, $size, $sent, $failures );

		// The count starts again when the size changes.
		update_option(
			self::STATE_OPTION,
			array(
				'size'     => $next,
				'failures' => $next === $size ? $failures : 0,
			),
			false
		);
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
}
