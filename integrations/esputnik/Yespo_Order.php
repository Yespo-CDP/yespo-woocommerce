<?php

namespace Yespo\Integrations\Esputnik;

use WP_Query;

class Yespo_Order
{
	const REMOTE_ORDER_YESPO_URL = 'https://yespo.io/api/v1/orders';
	const CUSTOM_ORDER_REQUEST = 'POST';
	// Result of create_bulk_orders_on_yespo() when Yespo rejected the key of the site (401).
	const RESULT_UNAUTHORIZED = 'unauthorized';
	// Result of create_bulk_orders_on_yespo() when Yespo took the batch (2xx); the orders it accepted are marked.
	const RESULT_SENT = 'sent';
	// Result of create_bulk_orders_on_yespo() when the batch was answered but not taken (400, other 4xx, an empty batch,
	// marks not written): nothing is marked.
	const RESULT_DATA = 'data';
	// Result of create_bulk_orders_on_yespo() when Yespo did not take the batch for a temporary reason (the account waits).
	const RESULT_TEMPORARY = 'temporary';
	// Result of create_bulk_orders_on_yespo() when nothing was sent (the site cannot send, no WooCommerce).
	const RESULT_REFUSED = 'refused';
	private $wpdb;
	private $blog_id;

	public function __construct(){
		global $wpdb;
		$this->wpdb = $wpdb;
		$this->blog_id = get_current_blog_id();
	}
	/**
	 * One order of the cron window (the runtime send): the order of a registered customer who has no valid contact mark on this
	 * site is preceded by the contact of the customer. A temporary error (of the contact or of the order), or an outage that goes
	 * on, queues the order for a retry job (the job sends the contact first again); an order that has nothing to send (a guest
	 * without e-mail and phone) is not sent and not marked: it goes when it is changed with the data added.
	 *
	 * @param \WC_Order $order     Order.
	 * @param string    $operation Name of the operation for the log.
	 * @return string Outcome constant of Yespo_Send_Queue: sent, data (rejected or nothing to send), temporary (queued for a retry
	 *                job), unauthorized (the key is rejected, the order was not sent) or refused (the site cannot send).
	 */
	public function create_order_on_yespo($order, $operation = 'update'){

		// An object built on one site never sends from another one (and so never to the wrong account).
		if (!Yespo_Site_State::is_built_on_current_site($this->blog_id, 'order ' . $operation)) {
			return Yespo_Send_Queue::REFUSED;
		}

		// Backstop: an entry point that did not check the site state sends nothing either. The idle site flags the order.
		if (!Yespo_Site_State::gate('order ' . $operation, ['type' => Yespo_Send_Queue::TYPE_ORDER, 'id' => $order->get_id()])) {
			return Yespo_Send_Queue::REFUSED;
		}

		// Without WooCommerce an order cannot be read or mapped; it stays unmarked.
		if (!class_exists('WooCommerce')) {
			Yespo_Site_State::log_not_sent('order ' . $operation, 'WooCommerce is not loaded');
			return Yespo_Send_Queue::REFUSED;
		}

		if (empty(get_option('yespo_options'))) {
			return Yespo_Send_Queue::REFUSED;
		}

		$data = Yespo_Order_Mapping::order_woo_to_yes($order);

		if(!$data){
			// Nothing to attach the order to: it is not marked (the data may be added later) and a flag would only ask again.
			Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_ORDER, Yespo_Change_Flags::read(Yespo_Send_Queue::TYPE_ORDER, [$order->get_id()]));
			return Yespo_Send_Queue::DATA;
		}

		$queue = new Yespo_Send_Queue();

		// During an outage nothing is sent: the order is queued (the cron window sends no more orders while the account waits).
		if ($queue->should_queue_at_once()) {
			$queue->queue_item(Yespo_Send_Queue::TYPE_ORDER, $order->get_id());
			return Yespo_Send_Queue::TEMPORARY;
		}

		$contact = $this->send_first_order_contact($order, false);

		if ($contact === Yespo_Send_Queue::TEMPORARY) {
			// The retry job sends the contact first and then the order.
			$queue->queue_item(Yespo_Send_Queue::TYPE_ORDER, $order->get_id());
			return Yespo_Send_Queue::TEMPORARY;
		}

		// The key is rejected and the site is idle now: the order is not sent, the window stops and sends it when a key works.
		if ($contact === Yespo_Send_Queue::UNAUTHORIZED) {
			return Yespo_Send_Queue::UNAUTHORIZED;
		}

		$outcome = $this->send_order($order, $data, $operation, false);

		if ($outcome['status'] === Yespo_Send_Queue::TEMPORARY) {
			$queue->queue_item(Yespo_Send_Queue::TYPE_ORDER, $order->get_id());
		}

		return $outcome['status'];

	}

	/**
	 * One batch of the initial export (POST /v1/orders). After a 200 the orders of the batch are marked as sent, except those
	 * that Yespo lists in failedOrders; the "change not sent" flags are cleared only for the marked ones. Any other answer marks
	 * nothing: a data error (400, other 4xx) is logged and left to the next run, a temporary error leaves the batch where it is
	 * (the pause of the account is set), a 401 puts the site idle.
	 *
	 * @param array $orders    Request body ("orders" key).
	 * @param string $operation Name of the operation for the log.
	 * @param int   $offset    Id of the last order of the batch (for the logs).
	 * @return array result: an outcome constant of this class; marked: orders marked.
	 */
	public function create_bulk_orders_on_yespo($orders, $operation = 'update', $offset = 1){
		$batch = ['result' => self::RESULT_REFUSED, 'marked' => 0];

		if (!Yespo_Site_State::is_built_on_current_site($this->blog_id, 'bulk orders ' . $operation)) {
			return $batch;
		}

		// Backstop: an entry point that did not check the site state sends nothing either.
		// RESULT_REFUSED tells the callers that nothing was sent and nothing was decided about the orders.
		if (!Yespo_Site_State::gate('bulk orders ' . $operation)) {
			return $batch;
		}

		if (!class_exists('WooCommerce')) {
			Yespo_Site_State::log_not_sent('bulk orders ' . $operation, 'WooCommerce is not loaded');
			return $batch;
		}

		// Backstop: a bulk send that did not check the pause sends nothing while the account waits after a temporary error.
		if ((new Yespo_Send_Queue())->is_waiting()) {
			return $batch;
		}

		if (empty(get_option('yespo_options'))) {
			return $batch;
		}

		if (empty($orders['orders'])) {
			$batch['result'] = self::RESULT_DATA;
			return $batch;
		}

		$ids = array_values(array_unique(array_map('intval', array_column($orders['orders'], 'externalOrderId'))));
		$pending_flags = Yespo_Change_Flags::read(Yespo_Send_Queue::TYPE_ORDER, $ids);

		// An export batch writes a temporary error to the remote log itself (nobody waits for it).
		$result = $this->request_result($orders, 'orders', $offset, null, true);
		$status = Yespo_Send_Queue::classify($result);
		$response = (int) $result['code'];

		if ($status === Yespo_Send_Queue::TEMPORARY) {
			// No response (error 0), 429 or 5xx: the account waits (pause set by the send queue), the batch stays where it is.
			$batch['result'] = self::RESULT_TEMPORARY;
			return $batch;
		}

		if ($status === Yespo_Send_Queue::UNAUTHORIZED) {
			// The site is idle from now on (see Yespo_Send_Queue::after_request()); the run ends with the code 401.
			$batch['result'] = self::RESULT_UNAUTHORIZED;
			return $batch;
		}

		$batch['result'] = self::RESULT_DATA;

		if ($status !== Yespo_Send_Queue::SENT) {
			$this->log_batch('Yespo answered ' . $response . ', the batch is not marked', 'last order ' . intval($offset) . ', ' . count($ids) . ' orders');
			return $batch;
		}

		$failed = array_values(array_unique(array_map('intval', array_column(Yespo_Api_Client::failed_orders($result, $orders), 'externalOrderId'))));
		$done = array_values(array_diff($ids, $failed));

		if (!empty($failed)) {
			$this->log_batch('Yespo did not take ' . count($failed) . ' orders of the batch, they are not marked', 'orders ' . implode(', ', array_slice($failed, 0, 20)) . (count($failed) > 20 ? ', ...' : ''));
		}

		if (!empty($done)) {
			if (!Yespo_Marks::mark_orders($done)) {
				$this->log_batch('the marks of the batch were not written', 'last order ' . intval($offset));
				return $batch;
			}

			Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_ORDER, array_intersect_key($pending_flags, array_flip($done)));
			$this->add_log_order_entry($done, $operation, $response, gmdate('Y-m-d H:i:s', time()));
		}

		$batch['result'] = self::RESULT_SENT;
		$batch['marked'] = count($done);

		return $batch;
	}

	public function add_time_label($order_id){
		$order = wc_get_order($order_id);
		if (!$order instanceof \WC_Order) return;

		$status = $order->get_status();

		if (strpos($status, 'draft') === false) {
			$order_time = $order->get_meta('yespo_order_time');

			if (empty($order_time)) {
				$current_time = gmdate('Y-m-d H:i:s', current_time('timestamp', true));
				$order->update_meta_data('yespo_order_time', $current_time);
				$order->save();
			}
		}
	}

	private function add_log_order_entry($order_logs, $operation, $response, $time){
		global $wpdb;

		$table_name_order = $wpdb->prefix . 'yespo_order_log';
		$placeholders = [];
		$query_values = [$table_name_order];

		foreach ($order_logs as $order_id) {
			$placeholders[] = "(%d, %s, %s, %s)";
			$query_values[] = $order_id;
			$query_values[] = $operation;
			$query_values[] = $response;
			$query_values[] = $time;
		}

		if (!empty($placeholders)) {
			$placeholders_string = implode(", ", $placeholders);

			// The rows are fixed placeholders, the table name is a %i placeholder.
			$sql = 'INSERT INTO %i (order_id, action, status, created_at) VALUES ' . $placeholders_string;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- placeholders and values are built together from fixed pieces
			return $wpdb->query($wpdb->prepare($sql, $query_values));
		}

		return false;
	}

	//add date to order in table posts
	public function update_last_modified_time($order_id){
		global $wpdb;

		$current_gmt_time = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the modified time of an order is written straight to the posts table
		return $wpdb->update(
			$wpdb->posts,
			[ 'post_modified_gmt' => $current_gmt_time ],
			[ 'ID' => $order_id ],
			[ '%s' ],
			[ '%d' ]
		);

	}

	/**
	 * One retry of an order by the send queue, inside the account's site: the payload is built from the order as it is now.
	 *
	 * @param int $order_id Order id.
	 * @return array status (an outcome constant of Yespo_Send_Queue).
	 */
	public function retry_on_yespo($order_id){
		if (!Yespo_Site_State::is_built_on_current_site($this->blog_id, 'order retry') || !Yespo_Site_State::gate('order retry')) {
			return ['status' => Yespo_Send_Queue::REFUSED];
		}

		if (!class_exists('WooCommerce')) {
			Yespo_Site_State::log_not_sent('order retry', 'WooCommerce is not loaded');
			return ['status' => Yespo_Send_Queue::REFUSED];
		}

		if (empty(get_option('yespo_options'))) return ['status' => Yespo_Send_Queue::REFUSED];

		$order = wc_get_order($order_id);
		if (empty($order) || !is_a($order, 'WC_Order')) return ['status' => Yespo_Send_Queue::MISSING];

		if ((new Yespo_Export_Orders())->is_email_in_removed_users($order->get_billing_email())) return ['status' => Yespo_Send_Queue::MISSING];

		$data = Yespo_Order_Mapping::order_woo_to_yes($order);
		if (!$data) {
			// Nothing to attach the order to: it is not marked (the data may be added later) and a flag would only ask again.
			Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_ORDER, Yespo_Change_Flags::read(Yespo_Send_Queue::TYPE_ORDER, [$order->get_id()]));
			return ['status' => Yespo_Send_Queue::DATA];
		}

		$contact = $this->send_first_order_contact($order, true);

		if ($contact === Yespo_Send_Queue::TEMPORARY) return ['status' => $contact];

		// The key is rejected and the site is idle now: nothing ends the job but the flag, which sends the order when a key works.
		if ($contact === Yespo_Send_Queue::UNAUTHORIZED) {
			Yespo_Change_Flags::set(Yespo_Send_Queue::TYPE_ORDER, $order->get_id(), 0, false);
			return ['status' => $contact];
		}

		return $this->send_order($order, $data, 'update', true);
	}

	/**
	 * One send of an order (runtime, or a retry job) and what it leads to: the order is marked after a 2xx or a 400 (as in
	 * 1.2.2), except a 200 that lists the order in failedOrders (a data error: not marked, not retried), a 401 flags the order, a
	 * temporary error is left to the caller.
	 *
	 * @param \WC_Order $order    Order.
	 * @param array     $data     Mapped order.
	 * @param string    $operation Name of the operation for the log.
	 * @param bool      $from_job  Called by a retry job: a temporary error is written to the remote log at once.
	 * @return array status (an outcome constant of Yespo_Send_Queue).
	 */
	private function send_order($order, $data, $operation, $from_job) {
		$pending_flag = $order && is_a($order, 'WC_Order') ? Yespo_Change_Flags::read(Yespo_Send_Queue::TYPE_ORDER, [$order->get_id()]) : [];

		$result = $this->request_result($data, 'orders', 1000000, Yespo_Send_Queue::REQUEST_TIMEOUT, $from_job, !$from_job);
		$status = Yespo_Send_Queue::classify($result);
		$response = (int) $result['code'];

		// Yespo took the request but rejected the order: nothing was accepted, the order is not marked and not retried.
		if ($status === Yespo_Send_Queue::SENT && !empty(Yespo_Api_Client::failed_orders($result, $data))) {
			$status = Yespo_Send_Queue::DATA;
			$this->log_batch('Yespo did not take the order, it is not marked', 'order ' . ($order && is_a($order, 'WC_Order') ? (int) $order->get_id() : 0), 'order send');
		}

		if ($status === Yespo_Send_Queue::SENT || $response == 400) {
			if ($order && is_a($order, 'WC_Order') && $order->get_id()) {
				Yespo_Marks::mark_orders([$order->get_id()]);
				Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_ORDER, $pending_flag);
				(new Yespo_Logging_Data())->create_entry_order($order->get_id(), $operation, $response); //add entry to logfile
			}
		} else if($status === Yespo_Send_Queue::UNAUTHORIZED){
			// The key is rejected and the site is idle now: an order that was sent before waits as a flag until a key works
			// (an unsent one is sent by the export). The export is not paused: it ends with its own 401 and continues later.
			if ($order && is_a($order, 'WC_Order') && $order->get_id() && Yespo_Marks::is_order_marked($order->get_id())) {
				Yespo_Change_Flags::set(Yespo_Send_Queue::TYPE_ORDER, $order->get_id(), 0, false);
			}
		} else if($status === Yespo_Send_Queue::DATA){
			// Yespo rejected the data: it is not retried, so the flag would only make the same request again every hour.
			Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_ORDER, $pending_flag);
		}

		return ['status' => $status];
	}

	/**
	 * Write a line about an export batch to the local log (one line per batch, not throttled).
	 *
	 * @param string $why    What happened.
	 * @param string $detail Detail of the entry.
	 * @param string $where  Short name of the place.
	 * @return void
	 */
	private function log_batch($why, $detail, $where = 'bulk orders') {
		(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file(
			'NOT SENT',
			['where' => $where, 'blog' => (int) $this->blog_id],
			$why . ' (' . $detail . ')'
		);
	}

	/**
	 * Request through the Yespo API client with the bookkeeping of the send queue (pause of the account, remote log).
	 *
	 * @param int|float|null $timeout       Seconds, null for the client's default.
	 * @param bool           $log_temporary Write a temporary error to the remote log now (a job or an export batch).
	 * @param bool           $keep_failure  A job is queued for a temporary error: keep the failure for the job's log.
	 * @return array Result of Yespo_Api_Client::request().
	 */
	private function request_result($data, $type, $offset, $timeout, $log_temporary, $keep_failure = false) {
		$args = [
			'json_log'   => true,
			'remote_log' => false,
			'log_type'   => $type,
			'offset'     => $offset,
		];
		if ($timeout !== null) $args['timeout'] = $timeout;

		$result = (new Yespo_Api_Client())->request(self::CUSTOM_ORDER_REQUEST, self::REMOTE_ORDER_YESPO_URL, $data, $args);

		// A 200 that lists the only order of the request in failedOrders is an error, not a success: the bookkeeping runs without
		// the type (so no success entry is written to the remote log) and the rejected order is written as an error.
		$rejected = Yespo_Send_Queue::classify($result) === Yespo_Send_Queue::SENT && isset($data['orders']) && count($data['orders']) === 1 && !empty(Yespo_Api_Client::failed_orders($result, $data));

		(new Yespo_Send_Queue())->after_request($result, $rejected ? '' : (string) $type, $offset, $log_temporary, $keep_failure);

		if ($rejected) {
			// Logging must not change what the caller does with the answer.
			try {
				\Yespo\Integrations\Webtracking\Yespo_Logging_Remote::add_orders_bulk_error('200, the order is in failedOrders', $result['raw_body'], (int) $result['code'], $offset);
			} catch (\Throwable $e) {
				unset($e);
			}
		}

		return $result;
	}

	/**
	 * The contact of the registered customer of an order that has no valid contact mark on this site is sent before the order
	 * (a customer of the site owned by another account is a new contact of this one). A contact that Yespo rejects (a data
	 * error) is not marked and does not hold the order back: the next activity of the customer sends it again.
	 *
	 * @param \WC_Order $order    Order.
	 * @param bool      $from_job Called by a retry job.
	 * @return string Empty when no contact was needed, otherwise an outcome constant of Yespo_Send_Queue.
	 */
	private function send_first_order_contact($order, $from_job) {
		$customer_id = (int) $order->get_customer_id();

		if ($customer_id <= 0) return '';

		return (new Yespo_Contact())->send_before_order($customer_id, $from_job);
	}
}
