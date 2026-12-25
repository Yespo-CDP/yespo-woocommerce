<?php

namespace Yespo\Integrations\Esputnik;

/**
 * The initial export of a site: one run at a time, contacts first, then orders.
 *
 * - A run is the pair of rows in the status table of the site (a contacts row, then an orders row). The run is open while
 *   such a row is active, stopped (paused by the administrator) or in an error that goes on by itself (a rejected key, a
 *   temporary error). A site has one open run.
 * - A run is started by try_start(): atomically (a lock row in the options table, taken with INSERT IGNORE as WordPress
 *   core does for updates), never while the data of the site is migrated after an update, and never while a run is open
 *   (a paused run waits for Resume). The lock is held for the whole run, refreshed by every cron step and stale after two
 *   hours (longer than the cap of the account pause); a stale lock is taken over with a compare-and-set.
 * - Starts: the "export pending" state (set by a key save, the update of the plugin and the reactivation) is consumed by the
 *   next start; the page and Resume start a run when something is left to export; the cron starts a run when the pending
 *   state is set, or once a day when something is left to export (the existence of an unmarked customer or order is
 *   looked for, nothing is counted; the count is made once, when the run starts).
 * - The cron step (tick) takes a short lock of its own so that overlapping cron processes do not send the same batch.
 *
 * The class has no constructor: Initialize may instantiate it on every request.
 */
class Yespo_Export_Run
{
	// Option rows (options table of the site) with the expiry time of the run lock and of the cron step lock.
	const LOCK_OPTION = 'yespo_export_lock';
	const TICK_OPTION = 'yespo_export_tick';
	// Time the last run ended (or the daily check found nothing to export).
	const LAST_RUN_OPTION = 'yespo_export_last_run';

	// Seconds: a run lock without a refresh is stale after 2 hours, a cron step lock after 5 minutes.
	const LOCK_TTL = 7200;
	const TICK_TTL = 300;
	// The cron starts a run by itself at most once in this time.
	const DAILY_INTERVAL = 86400;

	/**
	 * Start a run of the current site. A run is not started while the data of the site is migrated, the site cannot send, the
	 * site has no orgId, another run is open (running or paused) or another process holds the lock; a start that is not asked
	 * for by the pending state needs something to export and the last run to be older than a day (the page follows the same rule as the
	 * cron; a resume only needs something to export). A page that opens while a run waits in an error puts it back to work.
	 *
	 * On a start the run row of the contacts is created with the number of customers the selection finds now, both cursors
	 * go back to the start and the pending state is consumed.
	 *
	 * @param string $reason cron, page or resume (for the log of the refusals only).
	 * @return bool True when this call started a run.
	 */
	public static function try_start( $reason ) {
		if ( Yespo_Migration::is_pending() ) {
			return false; // migrating
		}

		if ( ! Yespo_Site_State::can_send() ) {
			return false; // idle
		}

		if ( '' === Yespo_Marks::get_org_id() ) {
			return false; // no_org_id
		}

		$state = self::get_state();

		if ( $state['open'] ) {
			// A run that stopped in an error and the site can send again: the page that opens puts it back to work.
			if ( 'page' === $reason && 'error' === $state['status'] ) {
				self::reopen_row( $state['row'] );
			}

			return false; // running
		}

		$users = new Yespo_Export_Users();

		if ( ! self::is_pending() ) {
			if ( 'resume' !== $reason && ! self::is_daily_due() ) {
				return false; // not_due
			}

			if ( ! $users->has_unexported() && ! ( new Yespo_Export_Orders() )->has_unexported_orders() ) {
				if ( 'resume' !== $reason ) {
					update_option( self::LAST_RUN_OPTION, time(), false );
				}

				return false; // nothing
			}
		}

		// The count is made before the lock is taken: the lock is held only while the run is made.
		$total = $users->get_users_export_count();

		if ( ! self::acquire_lock() ) {
			return false; // locked
		}

		// Rows that an earlier version or a failed run left unfinished are closed, the cursors start again.
		Yespo_Account::close_run_rows();
		self::reset_cursors();

		if ( ! $users->add_run_row( $total ) ) {
			self::release_lock();

			return false; // database
		}

		delete_option( Yespo_Migration::REEXPORT_OPTION );

		return true;
	}

	/**
	 * One step of the export cron (the site can send and is not migrated): continue the open run, or start one when the cron
	 * is due to.
	 *
	 * @return void
	 */
	public static function tick() {
		$state = self::get_state();

		if ( ! $state['open'] ) {
			self::settle_finished_run( $state );

			if ( ! self::try_start( 'cron' ) ) {
				return;
			}

			$state = self::get_state();

			if ( ! $state['open'] ) {
				return;
			}
		}

		// A paused run waits for Resume.
		if ( 'stopped' === $state['status'] ) {
			return;
		}

		$tick = self::take_tick_lock();

		if ( '' === $tick ) {
			return;
		}

		try {
			// The state was read before the lock: a step that held it meanwhile may have finished or reset the run.
			$state = self::get_state();

			if ( ! $state['open'] ) {
				return;
			}

			// An open run without a lock (rows left by version 1.2.2) takes one; a run that ended meanwhile gives it back.
			if ( self::acquire_lock() ) {
				$state = self::get_state();

				if ( ! $state['open'] ) {
					self::release_lock();

					return;
				}
			}

			if ( 'stopped' === $state['status'] ) {
				return;
			}

			self::continue_run( $state );
		} finally {
			self::release_tick_lock( $tick );
		}
	}

	/**
	 * The run is over: the time is stored and the lock released.
	 *
	 * @return void
	 */
	public static function finish() {
		update_option( self::LAST_RUN_OPTION, time(), false );
		self::release_lock();
	}

	/**
	 * Set the "export pending" state: the next start of a run (the cron) consumes it. A run that is open keeps it for after the
	 * run.
	 *
	 * @return void
	 */
	public static function set_pending() {
		update_option( Yespo_Migration::REEXPORT_OPTION, array( 'since' => time() ), false );
	}

	/**
	 * @return bool The "export pending" state is set.
	 */
	public static function is_pending() {
		return false !== get_option( Yespo_Migration::REEXPORT_OPTION, false );
	}

	/**
	 * What the site forgets about the old account when the site starts with a new one: the run lock, the lock of the cron
	 * step (a copy of it would make the first cron steps wait; its owner releases it by its expiry value, so deleting it is
	 * harmless) and the pending state (the key save sets the pending state again for the new account).
	 *
	 * @return void
	 */
	public static function reset() {
		delete_option( self::LOCK_OPTION );
		delete_option( self::TICK_OPTION );
		delete_option( Yespo_Migration::REEXPORT_OPTION );
	}

	/**
	 * Pause the run (the active row of the contacts or the orders).
	 *
	 * @return array Progress, see get_progress().
	 */
	public static function stop() {
		global $wpdb;

		$users  = ( new Yespo_Export_Users() )->stop_export_users();
		$orders = ( new Yespo_Export_Orders() )->stop_export_orders();

		if ( ! $users && ! $orders ) {
			$state = self::get_state();

			// A row in an error that goes on by itself (no response, 429, 5xx) would be reopened by the next step: it is paused too.
			if ( $state['open'] && 'error' === $state['status'] && '401' !== (string) $state['row']->code ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, code = %s, updated_at = %s WHERE id = %d AND status = %s', $wpdb->prefix . 'yespo_export_status_log', 'stopped', '200', gmdate( 'Y-m-d H:i:s' ), (int) $state['row']->id, 'error' ) );
			} elseif ( ! $state['open'] && self::lock_exists() && class_exists( 'WooCommerce' ) ) {
				// Between the end of the contacts and the row of the orders: the row of the orders is made paused.
				$last = self::get_last_row( 'users' );

				if ( $last && 'completed' === $last->status && 'reset' !== $last->code ) {
					$next = self::get_last_row( 'orders' );

					if ( ! $next || (int) $next->id < (int) $last->id ) {
						( new Yespo_Export_Orders() )->add_orders_export_task( 'stopped' );
					}
				}
			}
		}

		return self::get_progress();
	}

	/**
	 * Resume a paused run, go on with a run in an error when the site can send, or start a run when there is none and something
	 * is left to export.
	 *
	 * @return array Progress, see get_progress().
	 */
	public static function resume() {
		$state = self::get_state();

		if ( $state['open'] && 'stopped' === $state['status'] ) {
			( new Yespo_Export_Users() )->resume_export_users();
			( new Yespo_Export_Orders() )->resume_export_orders();
		} elseif ( $state['open'] && 'error' === $state['status'] ) {
			if ( Yespo_Site_State::can_send() ) {
				self::reopen_row( $state['row'] );
			}
		} else {
			self::try_start( 'resume' );
		}

		return self::get_progress();
	}

	/**
	 * The current or the last run as the page shows it, read from the status rows (nothing is counted).
	 *
	 * status: none (no run yet), active, stopped, error or completed; phase: contacts or orders; code: the code of the row;
	 * total: customers (contacts) or orders the phase counted when it started; exported: processed so far; percent: of the
	 * phase, 100 for a phase with nothing to export.
	 *
	 * For the plugin page also: connected (the site has a key), idle_reason (empty when the site can send,
	 * Yespo_Site_State), pause_text (the account waits after a temporary error) and migrating_text (the plugin data is being
	 * updated), both empty otherwise and on an idle site, and blocks: contacts and orders of the current or the last run,
	 * see get_block().
	 *
	 * @return array
	 */
	public static function get_progress() {
		$users  = self::get_last_row( 'users' );
		$orders = self::get_last_row( 'orders' );
		$state  = self::get_state_of_rows( $users, $orders );
		$row    = $state['row'];

		$total    = $row ? (int) $row->total : 0;
		$exported = $row ? (int) $row->exported : 0;
		$percent  = $total > 0 ? min( 100, (int) floor( $exported * 100 / $total ) ) : 100;

		$idle_reason = Yespo_Site_State::get_idle_reason();
		$pause_until = '' === $idle_reason ? ( new Yespo_Send_Queue() )->get_pause_until() : 0;

		$now        = time();
		$pause_left = max( 0, $pause_until - $now );
		$migrating  = '' === $idle_reason && Yespo_Migration::is_pending();

		// An orders row older than the last contacts row belongs to an earlier run: this run has not come to the orders.
		if ( $users && $orders && (int) $orders->id < (int) $users->id ) {
			$orders = null;
		}

		return array(
			'status'         => $state['status'],
			'phase'          => $state['phase'],
			'code'           => $row && '' !== (string) $row->code ? (string) $row->code : null,
			'total'          => $total,
			'exported'       => $exported,
			'percent'        => $percent,
			'connected'      => Yespo_Site_State::has_key(),
			'idle_reason'    => $idle_reason,
			'pause_text'     => $pause_left > 0 ? Yespo_Admin_State::get_pause_text( $pause_until ) : '',
			// Seconds, not a time: the clock of the browser may differ.
			'pause_left'     => $pause_left,
			'migrating_text' => $migrating ? Yespo_Admin_State::get_migrating_text() : '',
			'woocommerce'    => class_exists( 'WooCommerce' ),
			'status_lines'   => Yespo_Admin_State::get_sending_lines(
				array(
					'reason'      => $idle_reason,
					'pause_until' => $pause_left > 0 ? $pause_until : 0,
					'migrating'   => $migrating,
				)
			),
			'blocks'         => array(
				'contacts' => self::get_block( $users ),
				'orders'   => self::get_block( $orders ),
			),
		);
	}

	/**
	 * The state of the run of the site, from the last rows of the status table: open (a row is active, paused or in an error
	 * that goes on by itself), status and phase of the row that decides, and the row. Without an open run the last row of a
	 * finished run is reported as completed; rows closed for a new account and rows of errors that nothing continues are not.
	 *
	 * @return array open, status, phase (contacts or orders, empty without a row), row (null without a row).
	 */
	public static function get_state() {
		return self::get_state_of_rows( self::get_last_row( 'users' ), self::get_last_row( 'orders' ) );
	}

	/**
	 * get_state() for rows that are already read.
	 *
	 * @param object|null $users  Last row of the contacts.
	 * @param object|null $orders Last row of the orders.
	 * @return array
	 */
	private static function get_state_of_rows( $users, $orders ) {
		$state = array(
			'open'   => false,
			'status' => 'none',
			'phase'  => '',
			'row'    => null,
		);

		if ( self::is_open_row( $users ) ) {
			return array(
				'open'   => true,
				'status' => $users->status,
				'phase'  => 'contacts',
				'row'    => $users,
			);
		}

		// An orders row older than the last contacts row belongs to an earlier run (or to version 1.2.2): not part of this one.
		if ( self::is_open_row( $orders ) && ( ! $users || (int) $orders->id > (int) $users->id ) ) {
			return array(
				'open'   => true,
				'status' => $orders->status,
				'phase'  => 'orders',
				'row'    => $orders,
			);
		}

		$last = $users;
		$type = 'contacts';

		if ( $orders && ( ! $users || (int) $orders->id > (int) $users->id ) ) {
			$last = $orders;
			$type = 'orders';
		}

		if ( $last && 'completed' === $last->status && 'reset' !== $last->code ) {
			$state['status'] = 'completed';
			$state['phase']  = $type;
			$state['row']    = $last;
		}

		return $state;
	}

	/**
	 * Continue the open run: the contacts, then (the contacts pass is over) the orders.
	 *
	 * @param array $state State of the run, see get_state().
	 * @return void
	 */
	private static function continue_run( $state ) {
		// Lost to a process that took the stale lock over, or the lock row vanished meanwhile.
		if ( ! self::keep_lock() ) {
			return;
		}

		// A run that stopped for a rejected key or a temporary error goes on: the site passed the gate of the cron.
		if ( 'error' === $state['status'] ) {
			self::reopen_row( $state['row'] );
			$state = self::get_state();
		}

		if ( 'contacts' === $state['phase'] ) {
			( new Yespo_Export_Users() )->start_active_bulk_export_users();

			$users = self::get_last_row( 'users' );

			// Not over yet: the rest goes in the next step.
			if ( ! $users || 'completed' !== $users->status || 'reset' === $users->code ) {
				return;
			}

			// The orders row is made here, with the number of orders the selection finds now (a completed row with the total 0 when there is nothing to send or WooCommerce is not loaded).
			// A pause pressed at this point has already made the row (stopped): no second one.
			$orders = self::get_last_row( 'orders' );

			if ( ! ( $orders && (int) $orders->id > (int) $users->id ) ) {
				( new Yespo_Export_Orders() )->add_orders_export_task();
			}

			$state = self::get_state();

			if ( ! $state['open'] ) {
				self::finish();

				return;
			}

			// The run was paused at the switch: it waits for Resume.
			if ( 'stopped' === $state['status'] ) {
				return;
			}
		}

		if ( 'orders' === $state['phase'] ) {
			( new Yespo_Export_Orders() )->start_bulk_export_orders();

			$state = self::get_state();

			if ( ! $state['open'] && 'completed' === $state['status'] ) {
				self::finish();
			}
		}
	}

	/**
	 * A run whose last row was completed outside the step of the run (the step ended before it could finish the run, or rows of
	 * version 1.2.2) still has its lock: the run is finished now. A lock that was taken after the row was completed belongs to a
	 * run that is just starting and is left alone.
	 *
	 * @param array $state State of the run, see get_state().
	 * @return void
	 */
	private static function settle_finished_run( $state ) {
		global $wpdb;

		if ( 'completed' !== $state['status'] || ! $state['row'] ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$expiry = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );

		if ( null === $expiry ) {
			return;
		}

		$completed_at = strtotime( $state['row']->updated_at . ' UTC' );

		if ( $completed_at && $completed_at >= (int) $expiry - self::LOCK_TTL ) {
			self::finish();
		}
	}

	/**
	 * @param string $type users or orders.
	 * @return object|null Last row of the type in the status table of the site.
	 */
	private static function get_last_row( $type ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE export_type = %s ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'yespo_export_status_log', $type ) );
	}

	/**
	 * A row is part of an open run: active, paused, or in an error that goes on by itself.
	 *
	 * @param object|null $row Row of the status table.
	 * @return bool
	 */
	private static function is_open_row( $row ) {
		if ( empty( $row ) ) {
			return false;
		}

		if ( in_array( $row->status, array( 'active', 'stopped' ), true ) ) {
			return true;
		}

		return 'error' === $row->status && self::is_continuable_code( $row->code );
	}

	/**
	 * An error that the run recovers from: the key is rejected (the cron goes on when a key works again) or Yespo did not
	 * answer, answered 429 or 5xx (the account waits, then the run goes on).
	 *
	 * @param string|null $code Code of the status row.
	 * @return bool
	 */
	private static function is_continuable_code( $code ) {
		$code = (string) $code;

		return in_array( $code, array( '0', '401', '429' ), true ) || ( is_numeric( $code ) && (int) $code >= 500 && (int) $code <= 599 );
	}

	/**
	 * Put a row that stopped in an error back to active.
	 *
	 * @param object $row Row of the status table.
	 * @return void
	 */
	private static function reopen_row( $row ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, code = %s, updated_at = %s WHERE id = %d AND status = %s', $wpdb->prefix . 'yespo_export_status_log', 'active', '200', gmdate( 'Y-m-d H:i:s' ), (int) $row->id, 'error' ) );
	}

	/**
	 * @return bool The last run ended more than a day ago, or there is no record of one.
	 */
	private static function is_daily_due() {
		$last = (int) get_option( self::LAST_RUN_OPTION, 0 );

		return 0 === $last || time() - $last > self::DAILY_INTERVAL;
	}

	/**
	 * Both cursors of the export go back to the start (the options helper writes only for the key the site has now).
	 *
	 * @return void
	 */
	private static function reset_cursors() {
		$options = get_option( Yespo_Marks::OPTIONS_NAME, array() );

		if ( ! is_array( $options ) || empty( $options['yespo_api_key'] ) ) {
			return;
		}

		yespo_change_options(
			array(
				'yespo_highest_exported_user'  => 0,
				'yespo_highest_exported_order' => 0,
			),
			array(),
			(string) $options['yespo_api_key']
		);
	}

	/**
	 * Take the lock of a new run: the row is added, or a stale one is taken over. A lock that is not stale is not taken.
	 *
	 * @return bool
	 */
	private static function acquire_lock() {
		global $wpdb;

		$now    = time();
		$expiry = (string) ( $now + self::LOCK_TTL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$added = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $expiry ) );

		if ( 1 === $added ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );

		if ( null === $current || (int) $current >= $now ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $expiry, self::LOCK_OPTION, $current ) );
	}

	/**
	 * The lock of the run that goes on: its expiry is moved ahead, a stale one is taken over (compare-and-set: of several
	 * processes only one wins). A missing lock is never added: the run was finished or reset, the step stops.
	 *
	 * @return bool
	 */
	private static function keep_lock() {
		global $wpdb;

		$expiry = (string) ( time() + self::LOCK_TTL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );

		if ( null === $current ) {
			return false;
		}

		if ( (string) $current === $expiry ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $expiry, self::LOCK_OPTION, $current ) );
	}

	/**
	 * @return void
	 */
	private static function release_lock() {
		delete_option( self::LOCK_OPTION );
	}

	/**
	 * @return bool A run lock is stored (a run is in progress or its lock has not been released yet).
	 */
	private static function lock_exists() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
	}

	/**
	 * Take the lock of a cron step (INSERT IGNORE, a stale lock is taken over with a compare-and-set).
	 *
	 * @return string The expiry that identifies the lock, empty when another step holds it.
	 */
	private static function take_tick_lock() {
		global $wpdb;

		$now    = time();
		$expiry = (string) ( $now + self::TICK_TTL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$added = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::TICK_OPTION, $expiry ) );

		if ( 1 === $added ) {
			return $expiry;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::TICK_OPTION ) );

		if ( null === $current || (int) $current >= $now ) {
			return '';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $expiry, self::TICK_OPTION, $current ) );

		return 1 === $taken ? $expiry : '';
	}

	/**
	 * Release the lock of the cron step this process holds (a lock that was taken over meanwhile is left alone).
	 *
	 * @param string $expiry The value take_tick_lock() returned.
	 * @return void
	 */
	private static function release_tick_lock( $expiry ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::TICK_OPTION, $expiry ) );
	}

	/**
	 * One block of the plugin page, contacts or orders, from its row of the status table.
	 *
	 * @param object|null $row Last row of the type that belongs to the current or the last run.
	 * @return array status: none (no row, a row closed for a new account or an error nothing continues), active, stopped,
	 *               error or completed; counters: total, processed (items Yespo rejected included) and left as the page
	 *               shows them, null for none.
	 */
	private static function get_block( $row ) {
		$status = 'none';

		if ( self::is_open_row( $row ) ) {
			$status = $row->status;
		} elseif ( $row && 'completed' === $row->status && 'reset' !== $row->code ) {
			$status = 'completed';
		}

		if ( 'none' === $status ) {
			return array(
				'status'   => $status,
				'counters' => null,
			);
		}

		$total     = (int) $row->total;
		// A run taken over from an earlier version can count some items twice: the page never shows more processed than the total.
		// The row keeps its number.
		$processed = min( $total, (int) $row->exported );

		return array(
			'status'   => $status,
			'counters' => array(
				'total'     => self::format_number( $total ),
				'processed' => self::format_number( $processed ),
				'left'      => self::format_number( max( 0, $total - $processed ) ),
			),
		);
	}

	/**
	 * @param int $number Counter.
	 * @return string The number in the format of the site, as plain text (some locales separate thousands with an entity).
	 */
	private static function format_number( $number ) {
		return html_entity_decode( number_format_i18n( $number ), ENT_QUOTES, 'UTF-8' );
	}
}
