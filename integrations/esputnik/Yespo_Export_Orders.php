<?php

namespace Yespo\Integrations\Esputnik;

class Yespo_Export_Orders
{
	// Site option: the place the real-time orders window has reached, "Y-m-d H:i:s|order id" (modified time in GMT, order id).
	const WINDOW_OPTION = 'yespo_orders_window_since';
	// Orders of the window are taken when they were changed at least this many seconds ago (a change that is being saved is left alone).
	const WINDOW_DELAY = 30;
	// How far back (seconds) a new or reset window starts: changes older than that go by flags and by the export.
	const WINDOW_START = 300;
	// Orders sent by one run of the window.
	const WINDOW_BATCH = 50;
	// Seconds of a cron run (60) the window keeps for the sends after it; the window itself works for the rest, 40 seconds.
	const WINDOW_RESERVE = 20;
	private $period_selection = 300;
	private $number_for_export = 1000;
	private $export_time = 7.5;
	private $table_name;
	private $table_yespo_queue_orders;
	private $wpdb;
	private $shop_order = 'shop_order';
	private $shop_order_placehold = 'shop_order_placehold';

	private $table_yespo_curl_json;
	private $table_yespo_removed;
	private $id_more_then;
	// API key the cursor was read with: a key saved in the meantime keeps the cursor of the old account out.
	private $started_with_key;

	public function __construct(){
		global $wpdb;
		$this->wpdb = $wpdb;
		$this->table_name = $this->wpdb->prefix . 'yespo_export_status_log';
		$this->table_yespo_queue_orders = $this->wpdb->prefix . 'yespo_queue_orders';

		$this->table_yespo_curl_json = $wpdb->prefix . 'yespo_curl_json';
		$this->table_yespo_removed = $this->wpdb->prefix . 'yespo_removed_users';
		$this->id_more_then = $this->get_exported_order_id();
		$options = get_option('yespo_options', array());
		$this->started_with_key = (is_array($options) && isset($options['yespo_api_key'])) ? (string) $options['yespo_api_key'] : '';
	}

	/**
	 * Add the orders row of the run: the total is the number of orders the selection finds now (the cursor is read at the same
	 * moment). When there is nothing to send, or WooCommerce is not loaded, the phase ends at once: a completed row with the
	 * total 0 (the progress shows 100). Rows of the export queue table that version 1.2.2 left open are closed here, they have
	 * no use any more.
	 *
	 * @param string $row_status active, or stopped when the run is paused at the switch from the contacts (a phase with nothing
	 *                           to send is completed all the same).
	 * @return bool True when the row was added, false when it was not (an orders row is active already, or the insert failed).
	 */
	public function add_orders_export_task($row_status = 'active'){
		$this->close_stale_queue_items();

		$status = $this->get_order_export_status_processed('active');
		if(!empty($status)) return false;

		$total = class_exists('WooCommerce') ? intval( $this->count_unexported() ) : 0;
		$data = [
			'export_type' => 'orders',
			'total' => $total,
			'exported' => 0,
			'status' => $total < 1 ? 'completed' : ($row_status === 'stopped' ? 'stopped' : 'active')
		];

		return $this->insert_export_orders_data($data) === true;
	}

	/**
	 * Real-time orders export: the orders changed since the last run are sent one by one, each change once.
	 *
	 * The window keeps a place (WINDOW_OPTION: modified time and id of the last order handled) and takes the orders after it
	 * that were changed at least WINDOW_DELAY seconds ago, the oldest change first, up to WINDOW_BATCH. The place moves after
	 * the outcome of each order (sent, rejected or nothing to send, queued for a retry job), so a late cron run loses no change
	 * and a change is not sent again by the next run. The run stops, with the place left after the last order handled, when the
	 * key is rejected, the site cannot send, the account waits after a temporary error (or an order was queued for a retry job), or its time is over.
	 *
	 * @param float $limit_ends Time (microtime) the time limit of the cron run ends at, 0 when not known.
	 */
	public function schedule_export_orders($limit_ends = 0){

		if (!$this->is_woocommerce_loaded('schedule orders export')) return;

		// Without the orgId of the account nothing can be marked as sent: the window waits for it.
		if (Yespo_Marks::get_org_id() === '') {
			Yespo_Site_State::log_not_sent('schedule orders export', 'the site has no orgId yet');
			return;
		}

		// An account that waits after a temporary error gets no request; the place stays and the window goes on when the pause ends.
		if ($this->is_account_waiting()) return;

		$deadline = ($limit_ends > 0 ? $limit_ends : microtime(true) + 60) - self::WINDOW_RESERVE;
		$cursor = $this->get_window_cursor();
		$orders = $this->get_window_orders($cursor);

		foreach ($orders as $row) {
			// An order is started only when its contact and its request, each up to the request timeout, end before the deadline.
			if (microtime(true) + 2 * Yespo_Send_Queue::REQUEST_TIMEOUT > $deadline) break;

			if (!Yespo_Site_State::can_send()) break;

			$outcome = Yespo_Send_Queue::MISSING;
			$item = wc_get_order((int) $row->ID);

			// An order that is gone, and the order of a customer who has just been removed, are passed by.
			if ($item instanceof \WC_Order && !$this->is_email_in_removed_users($item->get_billing_email())) {
				$outcome = (new Yespo_Order())->create_order_on_yespo($item, 'update');
			}

			// The key is rejected or the site cannot send: the order is left for the next run.
			if ($outcome === Yespo_Send_Queue::UNAUTHORIZED || $outcome === Yespo_Send_Queue::REFUSED) break;

			// Another run took the place meanwhile: it handles what comes next.
			$next = $row->modified . '|' . (int) $row->ID;
			if (!$this->move_window_cursor($cursor['raw'], $next)) break;
			$cursor['raw'] = $next;

			// The order was queued for a retry job (the pause is on, or it has ended and no request has succeeded yet, so the job is
			// the probe): the orders after it stay after the place and are not queued one by one.
			if ($outcome === Yespo_Send_Queue::TEMPORARY || $this->is_account_waiting()) break;
		}
	}

	/**
	 * One step of the orders phase of the run (the cron): up to 3 batches of 1000 orders or 7.5 seconds.
	 *
	 * The orders are taken by the cursor (the last order id of the batch), never by the count. A batch that Yespo took (200) or
	 * answered with a data error (400, other 4xx), and a batch the order builder left out completely, moves the cursor on; a
	 * temporary error or a refusal of the site leaves the cursor, the counters and the row as they are for the next step; a
	 * rejected key ends the step with the code 401. An order that is selected but cannot be built (no email, no customer, no
	 * valid phone) is not sent and not marked: it is counted as processed and found again by the next run.
	 * The pass is complete when the selection has nothing after the cursor.
	 */
	public function start_bulk_export_orders(){
		if (!$this->is_woocommerce_loaded('bulk orders export')) return;

		// Without the orgId of the account nothing can be marked as sent: the export waits for it.
		if (Yespo_Marks::get_org_id() === '') {
			Yespo_Site_State::log_not_sent('bulk orders export', 'the site has no orgId yet');
			return;
		}

		$status = $this->get_order_export_status_processed('active');

		// The account waits after a temporary error (see Yespo_Send_Queue): the export goes on when the pause ends.
		if (empty($status) || $this->is_account_waiting()) return;

		$this->close_stale_queue_items();

		// The cursor is read again from the database: another step that took the cron lock later must not start from a value
		// the options cache of this request kept from before the step before it.
		$this->id_more_then = intval($this->get_fresh_options_value('yespo_highest_exported_order', 0));

		// The lock of the run is refreshed once per step by Yespo_Export_Run (its expiry is far beyond the time of a step), not per batch.
		$startTime = microtime(true);
		$total = intval($status->total);
		$exported = intval($status->exported);
		$current_status = 'active';
		// NULL stays NULL (a row that has not been written yet), see save_pass().
		$code = $status->code;
		$processed = 0;
		$export_quantity = 0;

		do {
			$export_quantity++;

			// A key saved meanwhile: what this step has read belongs to the old account, nothing more is sent.
			if ($this->is_key_replaced()) break;

			$orders = $this->get_bulk_export_orders();

			if (empty($orders)) {
				$current_status = 'completed';
				break;
			}

			$last_element = intval(end($orders)->ID);
			$is_last_batch = count($orders) < $this->number_for_export;
			$payload = Yespo_Order_Mapping::create_bulk_order_export_array($orders);
			$built_ids = isset($payload['orders']) ? array_map('intval', array_column($payload['orders'], 'externalOrderId')) : array();
			$left_out = array_values(array_diff(array_map('intval', array_column($orders, 'ID')), $built_ids));

			if (!empty($left_out)) {
				Yespo_Site_State::log_not_sent('bulk orders', 'orders that cannot be built (no customer, email or valid phone) are not sent and not marked', count($left_out) . ' orders in the batch, e.g. ' . implode(', ', array_slice($left_out, 0, 10)));
			}

			if (!empty($payload['orders'])) {
				$batch = (new Yespo_Order())->create_bulk_orders_on_yespo($payload, 'update', $last_element);

				// No response, 429 or 5xx (the pause of the account is set), or nothing was sent: the cursor and the counters stay.
				if ($batch['result'] === Yespo_Order::RESULT_TEMPORARY || $batch['result'] === Yespo_Order::RESULT_REFUSED) break;

				// The key is rejected: the run ends with the code 401 (a working key continues it), the cursor stays.
				if ($batch['result'] === Yespo_Order::RESULT_UNAUTHORIZED) {
					$current_status = 'error';
					$code = '401';
					break;
				}
			}

			// A taken batch, a batch Yespo answered with an error and a batch of left-out orders: the cursor moves on.
			$processed += count($orders);
			$this->set_exported_order_id($last_element);
			$this->id_more_then = $last_element;
			$code = '200';

			if ($is_last_batch) {
				$current_status = 'completed';
				break;
			}

		} while ( !$this->is_account_waiting() && (microtime(true) - $startTime) <= $this->export_time && $export_quantity < 3);

		$exported += $processed;

		// A finished pass counts the whole total, but only on a row that is still active: a row paused meanwhile keeps its counters
		// and its cursor, Resume goes on from the cursor.
		$exported_done = $current_status === 'completed' ? max($total, $exported) : $exported;

		$this->save_pass($status->id, $exported_done, $exported, $current_status, $code);

		if ($current_status === 'completed' && $this->get_order_export_status_by_id($status->id) === 'completed') {
			$this->set_exported_order_id(0);
		}
	}

	public function get_process_orders_exported(){
		return $this->get_order_export_status();
	}

	public function stop_export_orders(){
		global $wpdb;

		$status = $this->get_order_export_status_processed('active');
		if(!empty($status) && $status->status == 'active'){
			// Only a row that is still active is paused (a step that has just completed it is not turned back), and the counter
			// the step writes is not touched.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$paused = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = %s, code = %s, updated_at = %s WHERE id = %d AND status = %s AND (code IS NULL OR code <> %s)",
					esc_sql($this->table_name),
					'stopped',
					'200',
					gmdate('Y-m-d H:i:s', time()),
					intval($status->id),
					'active',
					'reset'
				)
			);
			if($paused > 0) return $status;
		}
	}

	public function check_orders_for_stopped(){
		$status = $this->get_order_export_status_processed('stopped');
		if($status) return true;
		return false;
	}

	public function resume_export_orders(){
		$status = $this->get_order_export_status_processed('stopped');
		if(!empty($status) && $status->status == 'stopped'){
			$this->update_table_data($status->id, intval($status->exported), 'active', '200');
			return $status;
		}
	}

	public function get_order_export_status(){
		global $wpdb;
		$table_name = esc_sql($this->table_name);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE export_type = %s ORDER BY id DESC LIMIT 1",
				$table_name,
				'orders'
			)
		);
	}

	public function get_order_export_status_processed($action){
		global $wpdb;
		$table_name = esc_sql($this->table_name);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE export_type = %s AND status = %s ORDER BY id DESC LIMIT 1",
				$table_name,
				'orders',
				$action
			)
		);
	}

	public function update_table_data($id, $exported, $status, $code = null){
		global $wpdb;

		$table_name = esc_sql($this->table_name);
		$id = intval($id);
		$exported = intval($exported);
		$status = sanitize_text_field($status);
		$code = sanitize_text_field($code);
		$updated_at = gmdate('Y-m-d H:i:s', time());

		// A row closed for a new account (code "reset", see Yespo_Account::reset_run_state()) is never written again: a batch that
		// started before the key was saved ends with its old status.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query(
			$wpdb->prepare(
				"
					UPDATE %i
					SET exported = %d, status = %s, code = %s, updated_at = %s 
					WHERE id = %d AND (code IS NULL OR code <> %s)
				",
				$table_name, $exported, $status, $code, $updated_at, $id, 'reset'
			)
		);
	}

	public function get_total_orders(){
		global $wpdb;
		$query = Yespo_Marks::order_query('SELECT COUNT(*) FROM {from} WHERE {eligible}');

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders and values are built together from fixed pieces
		return $wpdb->get_var($wpdb->prepare($query['sql'], $query['args']));
	}

	/**
	 * Number of the orders the export sends from the cursor on: shop orders without a valid mark, older than the selection
	 * period, with someone to attach them to (see get_export_where()).
	 *
	 * @return int
	 */
	public function count_unexported(){
		global $wpdb;
		$where = $this->get_export_where(true);
		$query = Yespo_Marks::order_query('SELECT COUNT({id}) FROM {from_unmarked} WHERE ' . $where['template'], $where['args']);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders and values are built together from fixed pieces
		return (int) $wpdb->get_var($wpdb->prepare($query['sql'], $query['args']));
	}

	/**
	 * The one condition of the orders the export sends (an alias o as in Yespo_Marks::get_order_sql()): eligible, reachable
	 * (a customer, an email or a phone), without a valid mark, created before the selection period and, with the cursor,
	 * after the last exported order.
	 *
	 * @param bool $with_cursor Only the orders after the cursor.
	 * @return array array( 'template' => condition with {pieces} and placeholders, 'args' => values ), for Yespo_Marks::order_query().
	 */
	private function get_export_where($with_cursor){
		$template = '{eligible} AND {reachable} AND {unmarked} AND {created} < %s';
		$args = array(gmdate('Y-m-d H:i:s', time() - absint($this->period_selection)));

		if ($with_cursor) {
			$template .= ' AND {id} > %d';
			$args[] = absint($this->id_more_then);
		}

		return array('template' => $template, 'args' => $args);
	}

	/**
	 * Close the rows of the export queue table that are still open (version 1.2.2 left one open for every batch that did not
	 * end well, and such a row blocked its export). The table is not written any more.
	 */
	private function close_stale_queue_items() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET yespo_status = %s WHERE yespo_status = %s",
				esc_sql($this->table_yespo_queue_orders),
				'FINISHED',
				'STARTED'
			)
		);
	}


	public function get_bulk_export_orders(){
		global $wpdb;
		$number_for_export = absint($this->number_for_export);
		$where = $this->get_export_where(true);
		$query = Yespo_Marks::order_query('SELECT {id} AS ID FROM {from_unmarked} WHERE ' . $where['template'] . ' ORDER BY {id} ASC LIMIT %d', array_merge($where['args'], array($number_for_export)));

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders and values are built together from fixed pieces
		return $wpdb->get_results($wpdb->prepare($query['sql'], $query['args']), OBJECT);
	}

	public function is_email_in_removed_users($email) {
		global $wpdb;
		$current_timestamp = strtotime(current_time('mysql'));
		$searched_time = gmdate('Y-m-d H:i:s', $current_timestamp - 360);
		$table_yespo_removed = esc_sql($this->table_yespo_removed);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count = $wpdb->get_var(
			$wpdb->prepare(
			"SELECT COUNT(*) FROM %i WHERE email = %s AND time >= %s",
				$table_yespo_removed,
				$email,
				$searched_time
			)
		);
		return $count > 0;
	}

	//add json of exported orders
	public function add_json_log_entry($orders) {
		global $wpdb;
		$json = wp_json_encode($orders);
		$table_yespo_curl_json = esc_sql($this->table_yespo_curl_json);

		if ($json !== false) {
			$created_at = gmdate('Y-m-d H:i:s');

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i (text, created_at) VALUES (%s, %s)",
					$table_yespo_curl_json,
					$json,
					$created_at
				)
			);
		}

		return false;
	}

	private function get_exported_order_id(){
		if ( get_option( 'yespo_options' ) !== false ) {
			$options = get_option('yespo_options', array());
			$yespo_api_key = 0;
			if (isset($options['yespo_highest_exported_order'])) $yespo_api_key = intval($options['yespo_highest_exported_order']);

			return $yespo_api_key;
		}
		return 0;
	}

	private function set_exported_order_id($order_id){
		yespo_update_options_key('yespo_highest_exported_order', intval($order_id), $this->started_with_key);
	}

	private function insert_export_orders_data($data) {
		global $wpdb;

		$table_name = esc_sql($this->table_name);
		$data['export_type'] = sanitize_text_field($data['export_type']);
		$data['total'] = absint($data['total']);
		$data['exported'] = absint($data['exported']);
		$data['status'] = sanitize_text_field($data['status']);

		// One statement: the row is not added when an active or paused row of the orders newer than the last row of the
		// contacts exists (a pause pressed meanwhile has made it), so two processes never leave two rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$added = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (export_type, total, exported, status)
				SELECT %s, %d, %d, %s FROM DUAL
				WHERE NOT EXISTS (
					SELECT 1 FROM %i e WHERE e.export_type = %s AND e.status IN ('active', 'stopped')
					AND e.id > COALESCE((SELECT MAX(u.id) FROM %i u WHERE u.export_type = %s), 0)
				)",
				$table_name,
				$data['export_type'],
				$data['total'],
				$data['exported'],
				$data['status'],
				$table_name,
				$data['export_type'],
				$table_name,
				'users'
			)
		);

		return $added === false ? false : $added > 0;

	}

	// Remove json entries older than 30 days
	public function remove_old_json_log_entries() {
		global $wpdb;
		$table_yespo_curl_json = esc_sql($this->table_yespo_curl_json);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cleanup of the plugin's own log table
		return $wpdb->query(
			$wpdb->prepare('DELETE FROM %i WHERE created_at < NOW() - INTERVAL 30 DAY', $table_yespo_curl_json)
		);
	}

	/**
	 * Does the site have an order that is not marked as sent (older than the selection period; the cursor is not used, an order
	 * below it still counts). One row is looked for, nothing is counted.
	 *
	 * @return bool
	 */
	public function has_unexported_orders(){
		global $wpdb;

		if (!class_exists('WooCommerce')) return false;

		$where = $this->get_export_where(false);
		$query = Yespo_Marks::order_query('SELECT {id} FROM {from_unmarked} WHERE ' . $where['template'] . ' LIMIT 1', $where['args']);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders and values are built together from fixed pieces
		return $wpdb->get_var($wpdb->prepare($query['sql'], $query['args'])) !== null;
	}

	/**
	 * The window starts again from now: used when the plugin is activated on a site and when the site gets another account.
	 * Changes older than WINDOW_START seconds are sent by the flags and by the export.
	 *
	 * @return void
	 */
	public static function reset_window_cursor(){
		update_option(self::WINDOW_OPTION, self::get_window_start(), false);
		wp_cache_delete(self::WINDOW_OPTION, 'options');
	}

	/**
	 * Result of a cron step: the counters always move; the status, the code and the finished-pass counter only while the row is
	 * still active (a pause pressed while the step was running is kept). Written code first: the status test of the next
	 * assignment sees the new status. A null code is stored as NULL.
	 *
	 * @param int         $id            Row id.
	 * @param int         $exported_done Counter for a row that is still active.
	 * @param int         $exported      Counter for a row that was paused meanwhile.
	 * @param string      $status        New status of an active row.
	 * @param string|null $code          New code of an active row.
	 */
	private function save_pass($id, $exported_done, $exported, $status, $code){
		global $wpdb;
		$table_name = esc_sql($this->table_name);
		$updated_at = gmdate('Y-m-d H:i:s', time());

		// A null code is stored as NULL: the same statement with a fixed NULL in place of the placeholder.
		if (null === $code) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $wpdb->query($wpdb->prepare("UPDATE %i SET exported = IF(status = 'active', %d, %d), code = IF(status = 'active', NULL, code), status = IF(status = 'active', %s, status), updated_at = %s WHERE id = %d AND (code IS NULL OR code <> %s)", $table_name, intval($exported_done), intval($exported), sanitize_text_field($status), $updated_at, intval($id), 'reset'));
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query($wpdb->prepare("UPDATE %i SET exported = IF(status = 'active', %d, %d), code = IF(status = 'active', %s, code), status = IF(status = 'active', %s, status), updated_at = %s WHERE id = %d AND (code IS NULL OR code <> %s)", $table_name, intval($exported_done), intval($exported), sanitize_text_field($code), sanitize_text_field($status), $updated_at, intval($id), 'reset'));
	}

	/**
	 * @param int $id Row id.
	 * @return string Status of the row, empty when it does not exist.
	 */
	private function get_order_export_status_by_id($id){
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (string) $wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %d', esc_sql($this->table_name), intval($id)));
	}

	/**
	 * The key of the site was replaced after this step began (read from the table, not from the cache of the request).
	 *
	 * @return bool
	 */
	private function is_key_replaced(){
		return (string) $this->get_fresh_options_value('yespo_api_key', '') !== $this->started_with_key;
	}

	/**
	 * One value of yespo_options read from the table, not from the cache of the request.
	 *
	 * @param string $name    Key of yespo_options.
	 * @param mixed  $default Value when the key or the option is missing.
	 * @return mixed
	 */
	private function get_fresh_options_value($name, $default){
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'yespo_options'));
		$options = null === $raw ? array() : maybe_unserialize($raw);

		return is_array($options) && isset($options[$name]) ? $options[$name] : $default;
	}

	/**
	 * Orders are selected and mapped with WooCommerce; without it the step is skipped, export cursors and order marks stay as they are.
	 */
	private function is_woocommerce_loaded($where) {
		if (class_exists('WooCommerce')) {
			return true;
		}

		Yespo_Site_State::log_not_sent($where, 'WooCommerce is not loaded');

		return false;
	}

	/**
	 * The account of the site waits after a temporary error of Yespo: bulk exports do not send until the pause ends.
	 */
	private function is_account_waiting() {
		return (new Yespo_Send_Queue())->is_waiting();
	}

	/**
	 * @return string The value a new or reset window starts with: WINDOW_START seconds ago, no order.
	 */
	private static function get_window_start(){
		return gmdate('Y-m-d H:i:s', time() - self::WINDOW_START) . '|0';
	}

	/**
	 * The place of the window, read from the table (not from the cache of the request); a missing or damaged value starts
	 * the window.
	 *
	 * @return array raw: the stored value; modified: GMT time of the last order handled; id: its id.
	 */
	private function get_window_cursor(){
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::WINDOW_OPTION));

		if (!is_string($raw) || !preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d+)$/', $raw, $found)) {
			self::reset_window_cursor();
			$raw = self::get_window_start();
			preg_match('/^(.+)\|(\d+)$/', $raw, $found);
		}

		return array('raw' => $raw, 'modified' => $found[1], 'id' => (int) $found[2]);
	}

	/**
	 * Orders changed after the place of the window and at least WINDOW_DELAY seconds ago, the oldest change first (the id
	 * decides between equal times), by the modification date of the storage in use (GMT in both). The same eligibility as the
	 * export, with an order that has someone to be attached to.
	 *
	 * @param array $cursor Result of get_window_cursor().
	 * @return array Rows with ID and modified.
	 */
	private function get_window_orders($cursor){
		global $wpdb;
		$query = Yespo_Marks::order_query(
			'SELECT {id} AS ID, {modified} AS modified FROM {from} WHERE {eligible} AND {reachable} AND ({modified} > %s OR ({modified} = %s AND {id} > %d)) AND {modified} <= %s ORDER BY {modified} ASC, {id} ASC LIMIT %d',
			array(
				$cursor['modified'],
				$cursor['modified'],
				$cursor['id'],
				gmdate('Y-m-d H:i:s', time() - self::WINDOW_DELAY),
				self::WINDOW_BATCH,
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders and values are built together from fixed pieces
		$orders = $wpdb->get_results($wpdb->prepare($query['sql'], $query['args']));

		return is_array($orders) ? $orders : array();
	}

	/**
	 * Move the place of the window, only while it still has the value that was read (a run that overlaps this one does not
	 * go back or send the same order again).
	 *
	 * @param string $old Value that was read.
	 * @param string $new New value.
	 * @return bool The place was moved.
	 */
	private function move_window_cursor($old, $new){
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$moved = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new, self::WINDOW_OPTION, $old));

		wp_cache_delete(self::WINDOW_OPTION, 'options');

		return $moved === 1;
	}

}
