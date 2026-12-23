<?php

namespace Yespo\Integrations\Products;

/**
 * The Action Scheduler action that queues the products of a changed term (and their variations) in the background: a category
 * with the categories under it, a brand, a value of an attribute, or every value of an attribute.
 *
 * The products are read in pages of CHUNK_SIZE by id; no product is loaded. A run stops by its time budget and queues an
 * action that goes on after the last id. An action is described by taxonomy, term and that id: a term whose pass from the
 * start still waits gets no second one, and a pass that is under way stops when a pass from the start waits.
 *
 * The class has no constructor: Initialize and the class loader may touch it on every request.
 */
class Yespo_Products_Term_Expansion
{
	// Action Scheduler action; its group is Yespo_Product_Sync_State::ACTION_GROUP.
	const HOOK = 'yespo_products_expand_term';

	// Seconds a run may take (the batch limit of Action Scheduler is 30 seconds).
	const BUDGET = 20;

	// Seconds until the next try after a database error, or when this process does not know the taxonomy yet.
	const ERROR_DELAY = 60;

	/**
	 * Queue the pass over the products of a term of the current site.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int    $term_id  Term, 0 for every term of the taxonomy.
	 * @return void
	 */
	public static function schedule( $taxonomy, $term_id ) {
		if ( ! Yespo_Products_Queue::can_schedule() ) {
			return;
		}

		$args = array( (string) $taxonomy, (int) $term_id, 0 );

		if ( ! self::is_pending( $args ) ) {
			as_enqueue_async_action( self::HOOK, $args, Yespo_Product_Sync_State::ACTION_GROUP );
		}
	}

	/**
	 * The action of the current site. Nothing is done while the product sync is off, without WooCommerce, or when the
	 * taxonomy is gone.
	 *
	 * The taxonomies of attributes are registered when a process starts. A process that was running while an attribute was
	 * created or renamed does not know its taxonomy and would send the products without it: the action is queued again, so
	 * that a later process does the pass, which also repairs what was sent meanwhile.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int    $term_id  Term, 0 for every term of the taxonomy.
	 * @param int    $after    Product id the pass goes on after.
	 * @return void
	 */
	public static function run( $taxonomy, $term_id, $after = 0 ) {
		$taxonomy = (string) $taxonomy;
		$term_id  = (int) $term_id;
		$after    = (int) $after;

		if ( ! Yespo_Products_Queue::can_schedule() || ! Yespo_Product_Sync_State::is_enabled() ) {
			return;
		}

		// The pass from the start that waits covers what is left of this one.
		if ( $after > 0 && self::is_pending( array( $taxonomy, $term_id, 0 ) ) ) {
			return;
		}

		if ( ! taxonomy_exists( $taxonomy ) ) {
			if ( self::may_be_attribute( $taxonomy ) ) {
				self::retry( $taxonomy, $term_id, $after );
			}

			return;
		}

		$term_ids = self::get_term_ids( $taxonomy, $term_id );
		$deadline = microtime( true ) + self::BUDGET;

		do {
			$ids = self::get_products( $taxonomy, $term_ids, $after );

			if ( null === $ids ) {
				self::retry( $taxonomy, $term_id, $after );

				return;
			}

			if ( empty( $ids ) ) {
				return;
			}

			Yespo_Products_Queue::add( array_merge( $ids, Yespo_Product_Hooks::get_variation_ids( $ids ) ) );
			$after = (int) end( $ids );

			if ( count( $ids ) < Yespo_Products_Queue::CHUNK_SIZE ) {
				return;
			}
		} while ( microtime( true ) < $deadline );

		as_enqueue_async_action( self::HOOK, array( $taxonomy, $term_id, $after ), Yespo_Product_Sync_State::ACTION_GROUP );
	}

	/**
	 * The terms whose products are concerned: the path of a category is part of every category under it.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int    $term_id  Term, 0 for every term of the taxonomy.
	 * @return int[] Empty for every term.
	 */
	private static function get_term_ids( $taxonomy, $term_id ) {
		if ( 0 === $term_id ) {
			return array();
		}

		$children = Yespo_Product_Hooks::CATEGORY_TAXONOMY === $taxonomy ? get_term_children( $term_id, $taxonomy ) : array();

		return array_merge( array( $term_id ), is_array( $children ) ? array_map( 'intval', $children ) : array() );
	}

	/**
	 * One page of the products that have one of the terms.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int[]  $term_ids Terms, empty for every term of the taxonomy.
	 * @param int    $after    Product id the page starts after.
	 * @return int[]|null Ids in ascending order; null when the database could not be asked.
	 */
	private static function get_products( $taxonomy, array $term_ids, $after ) {
		global $wpdb;

		$args  = array( $wpdb->term_relationships, $wpdb->term_taxonomy, $taxonomy );
		$terms = '';

		if ( ! empty( $term_ids ) ) {
			$terms = 'AND tt.term_id IN (' . implode( ', ', array_fill( 0, count( $term_ids ), '%d' ) ) . ')';
			$args  = array_merge( $args, $term_ids );
		}

		$args[] = $after;
		$args[] = Yespo_Products_Queue::CHUNK_SIZE;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the term list holds %d placeholders only
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT tr.object_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = %s {$terms} AND tr.object_id > %d ORDER BY tr.object_id ASC LIMIT %d", $args ) );

		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		return array_map( 'intval', $ids );
	}

	/**
	 * Is the taxonomy that of a global attribute, by the table of WooCommerce: the cached list of this process may be old.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool True also when the database could not be asked.
	 */
	private static function may_be_attribute( $taxonomy ) {
		global $wpdb;

		if ( 0 !== strpos( $taxonomy, 'pa_' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE attribute_name = %s LIMIT 1', $wpdb->prefix . 'woocommerce_attribute_taxonomies', substr( $taxonomy, 3 ) ) );

		return null !== $found || '' !== $wpdb->last_error;
	}

	/**
	 * Queue the same action again, later: not at once, or the process that runs now would take it again.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int    $term_id  Term, 0 for every term of the taxonomy.
	 * @param int    $after    Product id the pass goes on after.
	 * @return void
	 */
	private static function retry( $taxonomy, $term_id, $after ) {
		$args = array( $taxonomy, $term_id, $after );

		if ( ! self::is_pending( $args ) ) {
			as_schedule_single_action( time() + self::ERROR_DELAY, self::HOOK, $args, Yespo_Product_Sync_State::ACTION_GROUP );
		}
	}

	/**
	 * @param array $args Arguments of an action.
	 * @return bool An action with these arguments waits.
	 */
	private static function is_pending( array $args ) {
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => $args,
				'group'    => Yespo_Product_Sync_State::ACTION_GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);

		return ! empty( $pending );
	}
}
