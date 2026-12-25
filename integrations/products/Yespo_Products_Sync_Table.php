<?php

namespace Yespo\Integrations\Products;

/**
 * The table of the product sync of the current site ("{prefix}yespo_products_sync"): one row per product or variation, the
 * state of its last send.
 *
 * - product_id is the key; parent_id is the id of the parent product of a variation, 0 for any other product.
 * - status: "pending" (the row is written before the request), "accepted" (Yespo took the payload) or "failed". Only an
 *   accepted row keeps payload_hash (the hash of the accepted payload, to skip an unchanged product): a failed row has none,
 *   so a rejected product that did not change is sent again. A pending row keeps what the row held before.
 * - tag_keys: JSON list of the tag keys of the last accepted send (what "remove.tags" has to name next time).
 * - run_id: the full pass that last saw the row; the live counters count by it. 0 = none.
 * - retries: the nightly re-sends of a failed row; set to 0 when the row is accepted.
 *
 * The table is created by the activation and by a step of the migration (Yespo_Migration). A write that finds the table
 * missing (a site that was not migrated yet, a site created meanwhile) creates it and tries again; that is a fallback only.
 * Reads of a missing table answer "nothing".
 *
 * The class has no constructor and calls no WooCommerce function: Initialize and the class loader may touch it on every
 * request.
 */
class Yespo_Products_Sync_Table
{
	// Name of the table without the prefix of the site.
	const TABLE = 'yespo_products_sync';

	const STATUS_PENDING  = 'pending';
	const STATUS_ACCEPTED = 'accepted';
	const STATUS_FAILED   = 'failed';

	const STATUSES = array(
		self::STATUS_PENDING,
		self::STATUS_ACCEPTED,
		self::STATUS_FAILED,
	);

	// Columns a writer may set (product_id and parent_id are the arguments).
	const FIELDS = array( 'status', 'payload_hash', 'tag_keys', 'run_id', 'retries' );

	// Length of payload_hash.
	const HASH_LENGTH = 40;

	// Highest value of retries (tinyint unsigned).
	const MAX_RETRIES = 255;

	// Ids per query.
	const CHUNK_SIZE = 1000;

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
	 * Write a row: insert it, or change the given fields of the row that exists (the fields that are not given stay).
	 *
	 * An accepted row also gets retries 0 unless the caller sets it; a failed row loses its hash.
	 *
	 * @param int   $product_id Id of the product or variation.
	 * @param int   $parent_id  Id of the parent product, 0 for any other product.
	 * @param array $fields     Any of: status, payload_hash (string|null), tag_keys (string[]|null), run_id (int), retries (int).
	 * @return bool False when a value does not fit the table or the database refused the write.
	 */
	public static function upsert( $product_id, $parent_id = 0, array $fields = array() ) {
		$product_id = absint( $product_id );
		$fields     = self::prepare_fields( $fields );

		if ( $product_id < 1 || false === $fields ) {
			return false;
		}

		$columns    = array_merge( array( 'product_id' => $product_id, 'parent_id' => absint( $parent_id ) ), $fields );
		$names      = array();
		$values     = array();
		$updates    = array();
		$value_args = array();

		foreach ( $columns as $name => $value ) {
			$names[]  = '%i';
			$values[] = self::placeholder( $value, $value_args );

			if ( 'product_id' !== $name ) {
				$updates[] = '%i = VALUES(%i)';
			}
		}

		$updated = array_values( array_diff( array_keys( $columns ), array( 'product_id' ) ) );
		$args    = array_merge( array( self::get_table_name() ), array_keys( $columns ), $value_args );

		foreach ( $updated as $name ) {
			$args[] = $name;
			$args[] = $name;
		}

		return false !== self::write( 'INSERT INTO %i (' . implode( ', ', $names ) . ') VALUES (' . implode( ', ', $values ) . ') ON DUPLICATE KEY UPDATE ' . implode( ', ', $updates ), $args );
	}

	/**
	 * Change the given fields of existing rows (a batch of the same result: a hash skip, a whole request accepted). Rows that
	 * do not exist are not created. The same value written again changes nothing, so a repeated batch counts once.
	 *
	 * @param int[] $product_ids Ids of the rows.
	 * @param array $fields      As in upsert().
	 * @return int|false Rows changed; false when a value does not fit the table or the database refused the write.
	 */
	public static function update_many( array $product_ids, array $fields ) {
		$fields = self::prepare_fields( $fields );

		if ( false === $fields || empty( $fields ) ) {
			return false;
		}

		$set  = array();
		$args = array( self::get_table_name() );

		foreach ( $fields as $name => $value ) {
			$args[] = $name;
			$set[]  = '%i = ' . self::placeholder( $value, $args );
		}

		$changed = 0;

		foreach ( array_chunk( self::sanitize_ids( $product_ids ), self::CHUNK_SIZE ) as $chunk ) {
			$result = self::write( 'UPDATE %i SET ' . implode( ', ', $set ) . ' WHERE product_id IN (' . self::int_placeholders( count( $chunk ) ) . ')', array_merge( $args, $chunk ) );

			if ( false === $result ) {
				return false;
			}

			$changed += (int) $result;
		}

		return $changed;
	}

	/**
	 * @param int $product_id Id of the product or variation.
	 * @return array|null The row (ids, run_id and retries as integers, tag_keys as a list); null when there is none.
	 */
	public static function get( $product_id ) {
		$rows = self::get_many( array( $product_id ) );

		return isset( $rows[ absint( $product_id ) ] ) ? $rows[ absint( $product_id ) ] : null;
	}

	/**
	 * @param int[] $product_ids Ids of the rows.
	 * @return array[] Rows by product id (see get()); ids without a row are missing.
	 */
	public static function get_many( array $product_ids ) {
		global $wpdb;

		$rows = array();

		foreach ( array_chunk( self::sanitize_ids( $product_ids ), self::CHUNK_SIZE ) as $chunk ) {
			$in = self::int_placeholders( count( $chunk ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
			foreach ( self::read( $wpdb->prepare( "SELECT * FROM %i WHERE product_id IN ({$in})", array_merge( array( self::get_table_name() ), $chunk ) ) ) as $row ) {
				$row                        = self::normalize_row( $row );
				$rows[ $row['product_id'] ] = $row;
			}
		}

		return $rows;
	}

	/**
	 * Rows of the variations of a product.
	 *
	 * @param int $parent_id Id of the parent product.
	 * @return array[] Rows by product id, in the order of the ids.
	 */
	public static function get_by_parent( $parent_id ) {
		global $wpdb;

		$rows = array();

		foreach ( self::read( $wpdb->prepare( 'SELECT * FROM %i WHERE parent_id = %d ORDER BY product_id ASC', self::get_table_name(), absint( $parent_id ) ) ) as $row ) {
			$row                        = self::normalize_row( $row );
			$rows[ $row['product_id'] ] = $row;
		}

		return $rows;
	}

	/**
	 * Ids of the rows with a status, in the order of the ids (a page of them: pass the last id of the previous page).
	 *
	 * @param string $status   One of STATUSES.
	 * @param int    $limit    Ids per call.
	 * @param int    $after_id Only ids above this one.
	 * @return int[]
	 */
	public static function get_ids_by_status( $status, $limit = self::CHUNK_SIZE, $after_id = 0 ) {
		global $wpdb;

		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return array();
		}

		return array_map( 'intval', self::read_column( $wpdb->prepare( 'SELECT product_id FROM %i WHERE status = %s AND product_id > %d ORDER BY product_id ASC LIMIT %d', self::get_table_name(), $status, absint( $after_id ), max( 1, (int) $limit ) ) ) );
	}

	/**
	 * Ids of all rows, in the order of the ids, a page at a time (the reconciliation walks them).
	 *
	 * @param int $limit    Ids per call.
	 * @param int $after_id Only ids above this one.
	 * @return int[]
	 */
	public static function get_ids( $limit = self::CHUNK_SIZE, $after_id = 0 ) {
		global $wpdb;

		return array_map( 'intval', self::read_column( $wpdb->prepare( 'SELECT product_id FROM %i WHERE product_id > %d ORDER BY product_id ASC LIMIT %d', self::get_table_name(), absint( $after_id ), max( 1, (int) $limit ) ) ) );
	}

	/**
	 * Delete rows (an accepted DELETE, a product that does not exist any more).
	 *
	 * @param int|int[] $product_ids Id or ids of the rows.
	 * @return int Rows deleted.
	 */
	public static function delete( $product_ids ) {
		global $wpdb;

		$deleted = 0;

		foreach ( array_chunk( self::sanitize_ids( (array) $product_ids ), self::CHUNK_SIZE ) as $chunk ) {
			$in       = self::int_placeholders( count( $chunk ) );
			$suppress = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
			$result = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE product_id IN ({$in})", array_merge( array( self::get_table_name() ), $chunk ) ) );
			$wpdb->suppress_errors( $suppress );

			$deleted += (int) $result;
		}

		return $deleted;
	}

	/**
	 * Delete every row of the site (the account changed). A missing table is not created.
	 *
	 * @return int Rows deleted.
	 */
	public static function delete_all() {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::get_table_name() ) );
		$wpdb->suppress_errors( $suppress );

		return (int) $result;
	}

	/**
	 * Rows per status.
	 *
	 * @param int|null $run_id Only the rows of this run; null for all rows.
	 * @return array<string, int> Every status, 0 when it has no row.
	 */
	public static function count_by_status( $run_id = null ) {
		global $wpdb;

		$counts = array_fill_keys( self::STATUSES, 0 );

		if ( null === $run_id ) {
			$sql = $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', self::get_table_name() );
		} else {
			$sql = $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i WHERE run_id = %d GROUP BY status', self::get_table_name(), absint( $run_id ) );
		}

		foreach ( self::read( $sql ) as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}

		return $counts;
	}

	/**
	 * @return int All rows of the site.
	 */
	public static function count_all() {
		return array_sum( self::count_by_status() );
	}

	/**
	 * Ids of the rows a pass did not see, in the order of the ids, a page at a time.
	 *
	 * @param int $run_id   The pass.
	 * @param int $limit    Ids per call.
	 * @param int $after_id Only ids above this one.
	 * @return int[]|null Null when the table could not be read: that is not the end of the rows.
	 */
	public static function get_ids_outside_run( $run_id, $limit = self::CHUNK_SIZE, $after_id = 0 ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids    = $wpdb->get_col( $wpdb->prepare( 'SELECT product_id FROM %i WHERE run_id <> %d AND product_id > %d ORDER BY product_id ASC LIMIT %d', self::get_table_name(), absint( $run_id ), absint( $after_id ), max( 1, (int) $limit ) ) );
		$failed = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );

		return $failed ? null : array_map( 'intval', $ids );
	}

	/**
	 * Rows of the variations of several products.
	 *
	 * @param int[] $parent_ids Ids of parent products.
	 * @return array<int, int> Variation id => parent id.
	 */
	public static function get_parent_ids( array $parent_ids ) {
		global $wpdb;

		$parents = array();

		foreach ( array_chunk( self::sanitize_ids( $parent_ids ), self::CHUNK_SIZE ) as $chunk ) {
			$in = self::int_placeholders( count( $chunk ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
			foreach ( self::read( $wpdb->prepare( "SELECT product_id, parent_id FROM %i WHERE parent_id IN ({$in})", array_merge( array( self::get_table_name() ), $chunk ) ) ) as $row ) {
				$parents[ (int) $row['product_id'] ] = (int) $row['parent_id'];
			}
		}

		return $parents;
	}

	/**
	 * Check the fields of a write and bring them to what the table stores.
	 *
	 * @param array $fields Fields as the caller gave them.
	 * @return array|false Column => value (string, int or null); false when a field is unknown or does not fit.
	 */
	private static function prepare_fields( array $fields ) {
		$prepared = array();

		foreach ( $fields as $name => $value ) {
			if ( ! in_array( $name, self::FIELDS, true ) ) {
				return false;
			}

			switch ( $name ) {
				case 'status':
					if ( ! in_array( $value, self::STATUSES, true ) ) {
						return false;
					}
					break;

				case 'payload_hash':
					if ( null !== $value && ( ! is_string( $value ) || strlen( $value ) > self::HASH_LENGTH ) ) {
						return false;
					}
					break;

				case 'tag_keys':
					if ( null !== $value ) {
						if ( ! is_array( $value ) ) {
							return false;
						}

						$value = wp_json_encode( array_values( array_map( 'strval', $value ) ) );

						if ( false === $value ) {
							return false;
						}
					}
					break;

				case 'run_id':
					if ( ! is_numeric( $value ) || (int) $value < 0 ) {
						return false;
					}

					$value = (int) $value;
					break;

				case 'retries':
					if ( ! is_numeric( $value ) || (int) $value < 0 || (int) $value > self::MAX_RETRIES ) {
						return false;
					}

					$value = (int) $value;
					break;
			}

			$prepared[ $name ] = $value;
		}

		if ( isset( $prepared['status'] ) ) {
			if ( self::STATUS_FAILED === $prepared['status'] ) {
				// A rejected product that did not change has to be sent again: no hash.
				$prepared['payload_hash'] = null;
			} elseif ( self::STATUS_ACCEPTED === $prepared['status'] && ! array_key_exists( 'retries', $prepared ) ) {
				$prepared['retries'] = 0;
			}
		}

		return $prepared;
	}

	/**
	 * Row of the database as the callers use it.
	 *
	 * @param array $row Row as wpdb returned it.
	 * @return array
	 */
	private static function normalize_row( array $row ) {
		$tag_keys = isset( $row['tag_keys'] ) && is_string( $row['tag_keys'] ) ? json_decode( $row['tag_keys'], true ) : null;

		return array(
			'product_id'   => (int) $row['product_id'],
			'parent_id'    => (int) $row['parent_id'],
			'status'       => (string) $row['status'],
			'payload_hash' => isset( $row['payload_hash'] ) ? (string) $row['payload_hash'] : null,
			'tag_keys'     => is_array( $tag_keys ) ? array_map( 'strval', $tag_keys ) : array(),
			'run_id'       => (int) $row['run_id'],
			'retries'      => (int) $row['retries'],
		);
	}

	/**
	 * @param int[] $ids Ids as the caller gave them.
	 * @return int[] Positive, unique.
	 */
	private static function sanitize_ids( array $ids ) {
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/**
	 * Placeholder of a value in a statement; the value goes to the arguments (null is written as NULL, without an argument).
	 *
	 * @param mixed $value Integer, string or null.
	 * @param array $args  The arguments of the statement, by reference.
	 * @return string
	 */
	private static function placeholder( $value, array &$args ) {
		if ( null === $value ) {
			return 'NULL';
		}

		$args[] = $value;

		return is_int( $value ) ? '%d' : '%s';
	}

	/**
	 * @param int $count Number of values.
	 * @return string For example "%d, %d, %d".
	 */
	private static function int_placeholders( $count ) {
		return implode( ', ', array_fill( 0, max( 1, (int) $count ), '%d' ) );
	}

	/**
	 * Run a write; a table that is missing is created and the write is repeated once.
	 *
	 * @param string $format Statement with placeholders (%i for the names, %d and %s for the values).
	 * @param array  $args   Its arguments.
	 * @return int|false Rows affected, false on an error.
	 */
	private static function write( $format, array $args ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the format is built from placeholders only
		$sql      = $wpdb->prepare( $format, $args );
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above
		$result = $wpdb->query( $sql );

		if ( false === $result && ! self::table_exists() ) {
			\Yespo\Backend\ActDeact::create_products_sync_table( $wpdb );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above
			$result = $wpdb->query( $sql );
		}

		$wpdb->suppress_errors( $suppress );

		return $result;
	}

	/**
	 * @param string $sql Query.
	 * @return array[] Rows; empty on an error (a missing table).
	 */
	private static function read( $sql ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the statement is prepared by the caller
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		$wpdb->suppress_errors( $suppress );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param string $sql Query.
	 * @return string[] First column; empty on an error (a missing table).
	 */
	private static function read_column( $sql ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the statement is prepared by the caller
		$column = $wpdb->get_col( $sql );
		$wpdb->suppress_errors( $suppress );

		return is_array( $column ) ? $column : array();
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
