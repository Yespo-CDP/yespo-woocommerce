<?php

namespace Yespo\Integrations\Products;

use Yespo\Integrations\Esputnik\Yespo_Account;
use Yespo\Integrations\Esputnik\Yespo_Marks;
use Yespo\Integrations\Esputnik\Yespo_Site_State;
use Yespo\Integrations\Webtracking\Yespo_Logger;
use Yespo\Integrations\Webtracking\Yespo_Logging_Remote;

/**
 * The pass over the whole catalog that turning the product sync on starts, and what the administrator does with it: enable,
 * disable, try again, status.
 *
 * The pass sends nothing by itself: the runner of the product queue (Yespo_Products_Queue_Runner) takes its ids in portions,
 * by turns with the changed products of the queue, and decides about each as about a changed one. Its place is the "cursor"
 * of the state (get_cursor()):
 * - phase "catalog": the published products and variations in ascending order of the ids. What is published or created
 *   behind the cursor meanwhile is queued by the hooks of the product changes.
 * - phase "reconcile", only after the catalog was walked to its end: the rows of the table of the sync the pass did not see
 *   (run_id), so products that were sent and left the catalog are set out of stock or deleted. Then the pass is complete.
 * A request of the pass that Yespo rejects as a whole stops the pass with an error: the cursor stays before its products,
 * so trying again reads them from the shop anew. Changed products are sent all the same.
 *
 * The class has no constructor: Initialize and the class loader may touch it on every request.
 */
class Yespo_Products_Pass
{
	const PHASE_CATALOG   = 'catalog';
	const PHASE_RECONCILE = 'reconcile';

	/**
	 * Turn the product sync on: lock the brand source, pin the language of the catalog and start a pass. Nothing is started
	 * while the sync is on already.
	 *
	 * @return true|\WP_Error Error "no_account" or "not_saved".
	 */
	public static function enable() {
		$org_id = Yespo_Marks::get_org_id();

		// A key saved without the id of its account: the state and the lock of the brand belong to an account.
		if ( '' === $org_id ) {
			( new Yespo_Account() )->set_orgId();

			$org_id = Yespo_Marks::get_org_id();

			if ( '' === $org_id || ! Yespo_Site_State::can_send() ) {
				return new \WP_Error( 'no_account', __( 'The Yespo account of this site is not identified yet. Try again in a few minutes.', 'yespo-cdp' ) );
			}
		}

		$state = Yespo_Product_Sync_State::get_fresh();

		if ( self::is_started( $state ) ) {
			return true;
		}

		$changes = array(
			'enabled'          => true,
			'run'              => Yespo_Product_Sync_State::RUN_IN_PROGRESS,
			// Never the id of an earlier pass, visible or nightly, also not of one before a reset of the account.
			'run_id'           => max( time(), $state['run_id'] + 1, $state['night_run_id'] + 1 ),
			'night_cursor'     => null,
			'total'            => self::estimate_total(),
			'error_code'       => '',
			'cursor'           => self::get_new_cursor(),
			'catalog_language' => Yespo_Product_Mapper::get_language_code(),
		);

		if ( '' === $state['locked_org_id'] ) {
			$changes['locked_org_id'] = $org_id;
		}

		if ( ! Yespo_Product_Sync_State::start_run( $changes ) ) {
			// Another request was first.
			return self::is_started( Yespo_Product_Sync_State::get_fresh() )
				? true
				: new \WP_Error( 'not_saved', __( 'The product sync was not enabled. Try again.', 'yespo-cdp' ) );
		}

		Yespo_Products_Queue::schedule();
		Yespo_Products_Night_Pass::ensure();

		Yespo_Logging_Remote::product_sync_enabled();

		return true;
	}

	/**
	 * Turn the product sync off: no further batch starts, the request on its way finishes and its result is stored. Nothing
	 * is deleted in Yespo and the rows of the table stay.
	 *
	 * @return true|\WP_Error Error "not_saved".
	 */
	public static function disable() {
		$written = Yespo_Product_Sync_State::update_if_enabled(
			array(
				'enabled'      => false,
				'run'          => Yespo_Product_Sync_State::RUN_IDLE,
				'error_code'   => '',
				'cursor'       => null,
				'night_cursor' => null,
			)
		);

		if ( ! $written ) {
			return Yespo_Product_Sync_State::get_fresh()['enabled']
				? new \WP_Error( 'not_saved', __( 'The product sync was not disabled. Try again.', 'yespo-cdp' ) )
				: true;
		}

		Yespo_Products_Queue_Runner::discard();
		Yespo_Products_Queue::unschedule();

		// The sync can be turned off on an idle site, which calls Yespo for nothing: no usable key, or one of another site.
		if ( Yespo_Site_State::can_send() ) {
			Yespo_Logging_Remote::product_sync_disabled();
		}

		return true;
	}

	/**
	 * Go on with a pass that stopped with an error, from the products it could not send. Nothing happens without such an error.
	 *
	 * @return true|\WP_Error Error "not_saved".
	 */
	public static function retry() {
		$written = Yespo_Product_Sync_State::update_if_failed(
			array(
				'run'        => Yespo_Product_Sync_State::RUN_IN_PROGRESS,
				'error_code' => '',
			)
		);

		if ( ! $written ) {
			$state = Yespo_Product_Sync_State::get_fresh();

			return $state['enabled'] && Yespo_Product_Sync_State::RUN_ERROR === $state['run']
				? new \WP_Error( 'not_saved', __( 'The product sync was not resumed. Try again.', 'yespo-cdp' ) )
				: true;
		}

		Yespo_Products_Queue::schedule();

		return true;
	}

	/**
	 * What the section of the product sync shows.
	 *
	 * @return array{enabled: bool, ever_enabled: bool, run: string, error_code: string, message: string, idle_reason: string,
	 *               connected: bool, account_changed: bool, summary: string, brand: array, total: int, synchronized: int,
	 *               failed: int, counter_texts: array} idle_reason is empty when the site can send (Yespo_Site_State);
	 *               connected: the site has a key (without one there is no section); account_changed: the sync is off because
	 *               the account of the site changed, or was taken over; summary: the line under the counters; brand: as
	 *               Yespo_Product_Brand_Source::get_settings_data(), with the "label" of the source in force; counter_texts:
	 *               total, synchronized and failed as the page shows them.
	 */
	public static function get_status() {
		$state       = Yespo_Product_Sync_State::get();
		$counters    = Yespo_Product_Sync_State::get_counters();
		$idle_reason = Yespo_Site_State::get_idle_reason();
		$brand       = Yespo_Product_Brand_Source::get_settings_data();

		$brand['label'] = Yespo_Product_Brand_Source::get_label( $brand['source'] );

		return array(
			'enabled'         => $state['enabled'],
			'ever_enabled'    => $state['ever_enabled'],
			'run'             => $state['run'],
			'error_code'      => $state['error_code'],
			'message'         => Yespo_Product_Sync_State::RUN_ERROR === $state['run']
				? __( 'Unable to load products. Try again. If the problem persists, contact support', 'yespo-cdp' )
				: '',
			'idle_reason'     => $idle_reason,
			'connected'       => Yespo_Site_State::has_key(),
			// Only a reset of the state leaves a sync that was on before without any pass.
			'account_changed' => ! $state['enabled'] && $state['ever_enabled'] && 0 === $state['run_id'] && '' === $idle_reason,
			'summary'         => sprintf(
				/* translators: %s: number of catalog items. */
				_n( 'These products were synchronized with Yespo as %s catalog item.', 'These products were synchronized with Yespo as %s catalog items.', $counters['synchronized'], 'yespo-cdp' ),
				self::format_number( $counters['synchronized'] )
			),
			'brand'           => $brand,
			'counter_texts'   => array_map( array( self::class, 'format_number' ), $counters ),
		) + $counters;
	}

	/**
	 * @return bool A pass of the current site has products to go through.
	 */
	public static function is_running() {
		$state = Yespo_Product_Sync_State::get();

		return $state['enabled'] && Yespo_Product_Sync_State::RUN_IN_PROGRESS === $state['run'];
	}

	/**
	 * The place of the unfinished pass of a state.
	 *
	 * @param array $state State of the sync.
	 * @return array|null Null when no pass is unfinished; otherwise: phase, after (every id up to it is done), size and
	 *                    failures (of its next batch, as Yespo_Products_Batcher::get_next_size(), 0 = default) and queue_turn
	 *                    (the next portion is taken from the changed products).
	 */
	public static function get_cursor( array $state ) {
		if ( 0 === Yespo_Product_Sync_State::get_unfinished_run_id( $state ) ) {
			return null;
		}

		return self::read_cursor( $state['cursor'] );
	}

	/**
	 * A stored cursor with every field present and typed, see get_cursor().
	 *
	 * @param mixed $stored Stored value; anything else than an array is a cursor at the start.
	 * @return array
	 */
	public static function read_cursor( $stored ) {
		$stored = is_array( $stored ) ? $stored : array();
		$cursor = array_merge( self::get_new_cursor(), array_intersect_key( $stored, self::get_new_cursor() ) );

		$cursor['phase']      = self::PHASE_RECONCILE === $cursor['phase'] ? self::PHASE_RECONCILE : self::PHASE_CATALOG;
		$cursor['after']      = max( 0, (int) $cursor['after'] );
		$cursor['size']       = max( 0, (int) $cursor['size'] );
		$cursor['failures']   = max( 0, (int) $cursor['failures'] );
		$cursor['queue_turn'] = (bool) $cursor['queue_turn'];

		return $cursor;
	}

	/**
	 * The next ids of the pass after its cursor.
	 *
	 * @param array $cursor Result of get_cursor().
	 * @param int   $run_id The pass.
	 * @param int   $limit  Ids at most.
	 * @return int[]|null Ascending ids, empty at the end of the phase; null when the database could not be asked.
	 */
	public static function get_next_ids( array $cursor, $run_id, $limit ) {
		global $wpdb;

		if ( self::PHASE_RECONCILE === $cursor['phase'] ) {
			return Yespo_Products_Sync_Table::get_ids_outside_run( $run_id, $limit, $cursor['after'] );
		}

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type IN ('product', 'product_variation') AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d", $wpdb->posts, $cursor['after'], max( 1, (int) $limit ) ) );
		$failed = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );

		return $failed ? null : array_map( 'intval', $ids );
	}

	/**
	 * A phase has no ids left: the walk of the catalog is followed by the reconciliation, and after it the pass is complete.
	 *
	 * @param array $state  State the portion was taken with.
	 * @param array $cursor Its cursor.
	 * @return void
	 */
	public static function finish_phase( array $state, array $cursor ) {
		if ( self::PHASE_CATALOG === $cursor['phase'] ) {
			$changes = array(
				'cursor' => array(
					'phase' => self::PHASE_RECONCILE,
					'after' => 0,
				) + $cursor,
			);
		} else {
			$changes = array(
				'run'    => Yespo_Product_Sync_State::RUN_COMPLETE,
				'cursor' => null,
			);
		}

		Yespo_Product_Sync_State::update_run( $state['run_id'], $state['org_id'], $changes );
	}

	/**
	 * A request of the pass was rejected as a whole: the pass stops, its cursor stays before the products of the request.
	 *
	 * @param array                 $state  State the portion was taken with.
	 * @param Yespo_Products_Result $result Result of the request.
	 * @return void
	 */
	public static function fail( array $state, Yespo_Products_Result $result ) {
		$written = Yespo_Product_Sync_State::update_run(
			$state['run_id'],
			$state['org_id'],
			array(
				'run'        => Yespo_Product_Sync_State::RUN_ERROR,
				'error_code' => $result->status,
			)
		);

		if ( ! $written ) {
			return;
		}

		( new Yespo_Logger() )->write_to_file( 'PRODUCT SYNC FAILED', array( 'blog' => (int) get_current_blog_id() ), 'a batch of the pass was answered ' . $result->code . ' (' . $result->status . '), the pass stops' );

		Yespo_Logging_Remote::product_sync_failed( $result->status, $result->body, $result->code );
	}

	/**
	 * @param array $state State of the sync.
	 * @return bool The sync is on and a pass was started since it was turned on.
	 */
	private static function is_started( array $state ) {
		return $state['enabled'] && Yespo_Product_Sync_State::RUN_IDLE !== $state['run'];
	}

	/**
	 * @return array Cursor at the start of a pass, see get_cursor().
	 */
	private static function get_new_cursor() {
		return array(
			'phase'      => self::PHASE_CATALOG,
			'after'      => 0,
			'size'       => 0,
			'failures'   => 0,
			'queue_turn' => false,
		);
	}

	/**
	 * About how many products and variations the catalog holds: the published ones, without the variable and grouped
	 * products (they are not sent themselves) and the variations of unpublished products. No product is loaded, so prices,
	 * visibility and filters are not looked at: the exact number is known when the pass is complete.
	 *
	 * @return int
	 */
	private static function estimate_total() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i AS p WHERE p.post_status = 'publish' AND (
					( p.post_type = 'product' AND NOT EXISTS (
						SELECT 1 FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = tt.term_id
						WHERE tr.object_id = p.ID AND tt.taxonomy = 'product_type' AND t.slug IN ('variable', 'grouped')
					) )
					OR ( p.post_type = 'product_variation' AND EXISTS ( SELECT 1 FROM %i AS parent WHERE parent.ID = p.post_parent AND parent.post_status = 'publish' ) )
				)",
				$wpdb->posts,
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$wpdb->terms,
				$wpdb->posts
			)
		);
	}

	/**
	 * @param int $number A count of products.
	 * @return string The number as the language of the admin writes it, plain text: WordPress gives a space between
	 *                thousands as an HTML entity and the page inserts these as text.
	 */
	private static function format_number( $number ) {
		return html_entity_decode( number_format_i18n( $number ), ENT_QUOTES, 'UTF-8' );
	}
}
