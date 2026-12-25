<?php

namespace Yespo\Integrations\Products;

use Yespo\Integrations\Esputnik\Yespo_Send_Queue;
use Yespo\Integrations\Esputnik\Yespo_Site_State;

/**
 * Products that wait to be sent to Yespo: the table "{prefix}yespo_products_queue" of the current site, one row per changed
 * product or variation, and the Action Scheduler action that empties it (Yespo_Products_Queue_Runner).
 *
 * A row holds only the id: what happens with it is decided from the product as it is when it is sent, so several changes of
 * one product are one send with the newest data. product_id is the key; queued_at is the time of the first change that still
 * waits (the oldest go first); rev counts the changes since then, and a row is removed only while it has the revision that
 * was read, so a change made while its product is being sent keeps the row.
 *
 * Ids are accepted only while the product sync is on. Deactivating the plugin cancels the actions and keeps the rows;
 * activating it with the sync on queues the catalog again (add_catalog()), as the changes made meanwhile are not known. A new
 * account drops rows and actions. One action is enough for any number of rows: an action is queued only
 * when none waits. A running one does not count (it may be past its rows), so "unique" actions of Action Scheduler are not
 * used.
 *
 * The class has no constructor and calls no WooCommerce function: Initialize and the class loader may touch it on every
 * request.
 */
class Yespo_Products_Queue
{
	// Name of the table without the prefix of the site.
	const TABLE = 'yespo_products_queue';

	// Action Scheduler action that sends the queued products; its group is Yespo_Product_Sync_State::ACTION_GROUP.
	const HOOK = 'yespo_products_process_queue';

	// Ids per query.
	const CHUNK_SIZE = 500;

	/**
	 * Name of the table of the current site.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Queue changed products and variations of the current site and make sure an action will send them.
	 *
	 * @param int[] $product_ids Ids of products and variations.
	 * @return int Number of ids queued; 0 while the product sync is off.
	 */
	public static function add( array $product_ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );

		if ( empty( $ids ) || ! Yespo_Product_Sync_State::is_enabled() ) {
			return 0;
		}

		$now   = gmdate( 'Y-m-d H:i:s' );
		$added = 0;

		foreach ( array_chunk( $ids, self::CHUNK_SIZE ) as $chunk ) {
			if ( self::insert( $chunk, $now ) ) {
				$added += count( $chunk );
			}
		}

		if ( $added > 0 ) {
			self::schedule();
		}

		return $added;
	}

	/**
	 * The rows that wait longest.
	 *
	 * @param int $limit Number of rows at most.
	 * @return array<int, int> Product id => revision.
	 */
	public static function get_next( $limit ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, rev FROM %i ORDER BY queued_at ASC, product_id ASC LIMIT %d', self::get_table_name(), max( 1, (int) $limit ) ) );
		$wpdb->suppress_errors( $suppress );

		$next = array();

		foreach ( (array) $rows as $row ) {
			$next[ (int) $row->product_id ] = (int) $row->rev;
		}

		return $next;
	}

	/**
	 * Remove rows that are done. A row that was queued again since it was read stays.
	 *
	 * @param array<int, int> $revisions Product id => revision, as get_next() gave it.
	 * @return void
	 */
	public static function remove( array $revisions ) {
		global $wpdb;

		$by_revision = array();

		foreach ( $revisions as $product_id => $revision ) {
			$by_revision[ (int) $revision ][] = (int) $product_id;
		}

		foreach ( $by_revision as $revision => $ids ) {
			foreach ( array_chunk( $ids, self::CHUNK_SIZE ) as $chunk ) {
				$in = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
				$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE rev = %d AND product_id IN ({$in})", array_merge( array( self::get_table_name(), $revision ), $chunk ) ) );
			}
		}
	}

	/**
	 * @return bool A product of the current site waits.
	 */
	public static function has_rows() {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', self::get_table_name() ) );
		$wpdb->suppress_errors( $suppress );

		return null !== $found;
	}

	/**
	 * Drop every row of the current site. A missing table is not created.
	 *
	 * @return void
	 */
	public static function clear() {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::get_table_name() ) );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Queue the action of the current site, unless one waits already. Nothing is done without Action Scheduler or on a site
	 * without WooCommerce: the rows stay and the minute cron of the site queues the action later (watch()).
	 *
	 * @param int $delay Seconds the action waits, 0 to run as soon as possible.
	 * @return void
	 */
	public static function schedule( $delay = 0 ) {
		if ( ! self::can_schedule() ) {
			return;
		}

		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'group'    => Yespo_Product_Sync_State::ACTION_GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);

		if ( ! empty( $pending ) ) {
			return;
		}

		if ( $delay > 0 ) {
			as_schedule_single_action( time() + (int) $delay, self::HOOK, array(), Yespo_Product_Sync_State::ACTION_GROUP );
		} else {
			as_enqueue_async_action( self::HOOK, array(), Yespo_Product_Sync_State::ACTION_GROUP );
		}
	}

	/**
	 * The minute cron of the site: rows, or a pass over the catalog (visible or nightly) in progress, without a waiting action
	 * get one. That is the case after the site was idle, after a run that died and for rows queued while Action Scheduler was
	 * not there. While the sync is on the daily action of the nightly pass is brought back too.
	 *
	 * @return void
	 */
	public static function watch() {
		if ( Yespo_Product_Sync_State::is_enabled() ) {
			Yespo_Products_Night_Pass::ensure();
		}

		// A pass over the catalog needs the action also while no changed product waits.
		if ( ( ! self::has_rows() && ! Yespo_Products_Pass::is_running() && ! Yespo_Products_Night_Pass::is_running() ) || ! Yespo_Site_State::can_send() ) {
			return;
		}

		self::schedule( max( 0, ( new Yespo_Send_Queue() )->get_pause_until() - time() ) );
	}

	/**
	 * Queue everything that may have changed unnoticed: every published product and variation and every product of the table
	 * of the product sync (deleted or no longer in the catalog meanwhile). What did not change is not sent again (the hash of
	 * the accepted data). Ids are read and written in pages, no product is loaded. Nothing happens while the sync is off.
	 * With a pass over the catalog unfinished only what it is past is queued: it reaches the rest itself.
	 *
	 * @return void
	 */
	public static function add_catalog() {
		global $wpdb;

		if ( ! Yespo_Product_Sync_State::is_enabled() ) {
			return;
		}

		$now    = gmdate( 'Y-m-d H:i:s' );
		$after  = 0;
		$cursor = Yespo_Products_Pass::get_cursor( Yespo_Product_Sync_State::get() );
		$up_to  = null !== $cursor && Yespo_Products_Pass::PHASE_CATALOG === $cursor['phase'] ? $cursor['after'] : PHP_INT_MAX;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type IN ('product', 'product_variation') AND post_status = 'publish' AND ID > %d AND ID <= %d ORDER BY ID ASC LIMIT %d", $wpdb->posts, $after, $up_to, self::CHUNK_SIZE ) );

			if ( ! empty( $ids ) ) {
				self::insert( $ids, $now );
				$after = (int) end( $ids );
			}
		} while ( count( $ids ) === self::CHUNK_SIZE );

		$after = 0;

		do {
			$ids  = Yespo_Products_Sync_Table::get_ids( self::CHUNK_SIZE, $after );
			$read = count( $ids );
			$ids  = array_values(
				array_filter(
					$ids,
					static function ( $id ) use ( $up_to ) {
						return $id <= $up_to;
					}
				)
			);

			if ( ! empty( $ids ) ) {
				self::insert( $ids, $now );
				$after = (int) end( $ids );
			}
		} while ( self::CHUNK_SIZE === $read && count( $ids ) === $read );

		if ( self::has_rows() || Yespo_Products_Pass::is_running() ) {
			self::schedule();
		}

		// The deactivation cancelled the daily action of the nightly pass.
		Yespo_Products_Night_Pass::ensure();
	}

	/**
	 * Cancel the waiting actions of the product sync of the current site. The rows stay.
	 *
	 * @return void
	 */
	public static function unschedule() {
		if ( ! self::can_schedule() ) {
			return;
		}

		as_unschedule_all_actions( '', array(), Yespo_Product_Sync_State::ACTION_GROUP );
	}

	/**
	 * Action Scheduler is started and WooCommerce is active on the current site (a site of a network without it has no
	 * Action Scheduler tables).
	 *
	 * @return bool
	 */
	public static function can_schedule() {
		return ( new Yespo_Send_Queue() )->can_queue()
			&& function_exists( 'as_enqueue_async_action' )
			&& Yespo_Site_State::is_plugin_active_on_site( 'woocommerce/woocommerce.php' );
	}

	/**
	 * Insert the ids, or give the rows that are there a new revision. A missing table (a site that was not migrated yet, a
	 * site created meanwhile) is created and the insert is repeated once.
	 *
	 * @param int[]  $ids Ids, at most CHUNK_SIZE.
	 * @param string $now Time of the change (UTC).
	 * @return bool
	 */
	private static function insert( array $ids, $now ) {
		global $wpdb;

		$args = array( self::get_table_name() );

		foreach ( $ids as $id ) {
			$args[] = $id;
			$args[] = $now;
		}

		$values = implode( ', ', array_fill( 0, count( $ids ), '(%d, 1, %s)' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the list holds placeholders only
		$sql = $wpdb->prepare( "INSERT INTO %i (product_id, rev, queued_at) VALUES {$values} ON DUPLICATE KEY UPDATE rev = rev + 1", $args );

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above
		$result = $wpdb->query( $sql );

		if ( false === $result && ! self::table_exists() ) {
			\Yespo\Backend\ActDeact::create_products_queue_table( $wpdb );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above
			$result = $wpdb->query( $sql );
		}

		$wpdb->suppress_errors( $suppress );

		return false !== $result;
	}

	/**
	 * @return bool
	 */
	private static function table_exists() {
		global $wpdb;

		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}
}
