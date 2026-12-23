<?php

namespace Yespo\Integrations\Products;

use Yespo\Integrations\Esputnik\Yespo_Site_State;

/**
 * The nightly pass over the whole catalog, for what the hooks of the product changes do not catch (products written by SQL,
 * imports of other plugins) and for rejected products: a daily Action Scheduler action of the current site starts it.
 *
 * It is the pass of Yespo_Products_Pass (the same cursor, phases, runner, limit of requests and send pause) in the
 * background: it has its own run_id and cursor in the state ("night_run_id", "night_cursor"), so the section, its counters
 * and its status do not change, and it writes no remote log event. A request rejected as a whole marks its products as
 * rejected and the pass goes on. A rejected product is sent again at most MAX_RETRIES times ("retries" of its row); a change
 * of the product gives it these times anew.
 *
 * The action is there while the sync is on. Turning the sync off, another account and the deactivation of the plugin cancel
 * it with every action of the product sync; the minute cron brings it back when it is missing.
 *
 * The class has no constructor: Initialize and the class loader may touch it on every request.
 */
class Yespo_Products_Night_Pass
{
	// Action Scheduler action that starts the pass; its group is Yespo_Product_Sync_State::ACTION_GROUP.
	const HOOK = 'yespo_products_nightly_pass';

	// Times the nightly pass sends a rejected product again.
	const MAX_RETRIES = 3;

	// The night of a site, in its time zone: the first hour, and the minutes the sites are spread over.
	const FIRST_HOUR = 1;
	const WINDOW     = 240;

	/**
	 * Make sure the current site has its daily action, and only one. Nothing is done without Action Scheduler.
	 *
	 * @return void
	 */
	public static function ensure() {
		if ( ! Yespo_Products_Queue::can_schedule() || ! function_exists( 'as_schedule_cron_action' ) ) {
			return;
		}

		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'group'    => Yespo_Product_Sync_State::ACTION_GROUP,
				'status'   => 'pending',
				'per_page' => 2,
			),
			'ids'
		);

		if ( 1 === count( $pending ) ) {
			return;
		}

		// Two: a look like this one fell between a run of the action and the next one Action Scheduler adds.
		if ( ! empty( $pending ) ) {
			as_unschedule_all_actions( self::HOOK, array(), Yespo_Product_Sync_State::ACTION_GROUP );
		}

		// Unique: nothing is added while the action runs (its next one follows) or when another process was first.
		as_schedule_cron_action( time(), self::get_schedule(), self::HOOK, array(), Yespo_Product_Sync_State::ACTION_GROUP, true );
	}

	/**
	 * The daily action: start the pass, or bring back the runner of the one that is not finished. Nothing is started while the
	 * sync is off, the site is idle or without WooCommerce, or a pass of the administrator is not finished.
	 *
	 * @return void
	 */
	public static function start() {
		if ( ! Yespo_Site_State::gate( 'products nightly pass' ) || ! class_exists( 'WooCommerce' ) || ! Yespo_Site_State::is_plugin_active_on_site( 'woocommerce/woocommerce.php' ) ) {
			return;
		}

		$state = Yespo_Product_Sync_State::get_fresh();

		if ( ! $state['enabled'] || Yespo_Product_Sync_State::get_unfinished_run_id( $state ) > 0 ) {
			return;
		}

		if ( null === $state['night_cursor'] ) {
			Yespo_Product_Sync_State::start_night(
				array(
					// Never the id of another pass of the site.
					'night_run_id' => max( time(), $state['run_id'] + 1, $state['night_run_id'] + 1 ),
					'night_cursor' => Yespo_Products_Pass::read_cursor( null ),
				)
			);
		}

		Yespo_Products_Queue::schedule();
	}

	/**
	 * @return bool A nightly pass of the current site has products to go through.
	 */
	public static function is_running() {
		return null !== self::get_cursor( Yespo_Product_Sync_State::get() );
	}

	/**
	 * The place of the unfinished nightly pass of a state.
	 *
	 * @param array $state State of the sync.
	 * @return array|null As Yespo_Products_Pass::get_cursor(); null when no nightly pass is unfinished.
	 */
	public static function get_cursor( array $state ) {
		if ( ! $state['enabled'] || null === $state['night_cursor'] || Yespo_Product_Sync_State::get_unfinished_run_id( $state ) > 0 ) {
			return null;
		}

		return Yespo_Products_Pass::read_cursor( $state['night_cursor'] );
	}

	/**
	 * A phase has no ids left: the walk of the catalog is followed by the reconciliation, and after it the pass is over.
	 *
	 * @param array $state  State the portion was taken with.
	 * @param array $cursor Its cursor.
	 * @return void
	 */
	public static function finish_phase( array $state, array $cursor ) {
		$next = null;

		if ( Yespo_Products_Pass::PHASE_CATALOG === $cursor['phase'] ) {
			$next = array(
				'phase' => Yespo_Products_Pass::PHASE_RECONCILE,
				'after' => 0,
			) + $cursor;
		}

		Yespo_Product_Sync_State::update_night( $state['night_run_id'], $state['org_id'], array( 'night_cursor' => $next ) );
	}

	/**
	 * A minute of the night of the site that depends on its address, so the sites of a network do not start together.
	 *
	 * @return string Cron expression of one run a day; its time is UTC.
	 */
	private static function get_schedule() {
		$minutes = absint( crc32( home_url() ) ) % self::WINDOW;
		$time    = ( new \DateTime( 'today', wp_timezone() ) )->setTime( self::FIRST_HOUR, 0 )->getTimestamp() + $minutes * MINUTE_IN_SECONDS;

		return sprintf( '%d %d * * *', (int) gmdate( 'i', $time ), (int) gmdate( 'G', $time ) );
	}
}
