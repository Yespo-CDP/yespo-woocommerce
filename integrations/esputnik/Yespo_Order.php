<?php

namespace Yespo\Integrations\Esputnik;

use WP_Query;

class Yespo_Order
{
	const REMOTE_ORDER_YESPO_URL = 'https://yespo.io/api/v1/orders';
	const CUSTOM_ORDER_REQUEST = 'POST';
	// Result of create_bulk_orders_on_yespo() when Yespo rejected the key of the site (401).
	const RESULT_UNAUTHORIZED = 'unauthorized';
	private $wpdb;
	private $blog_id;

	public function __construct(){
		global $wpdb;
		$this->wpdb = $wpdb;
		$this->blog_id = get_current_blog_id();
	}
	public function create_order_on_yespo($order, $operation = 'update'){

		// An object built on one site never sends from another one (and so never to the wrong account).
		if (!Yespo_Site_State::is_built_on_current_site($this->blog_id, 'order ' . $operation)) {
			return __( 'The site does not send data to Yespo', 'yespo-cdp' );
		}

		// Backstop: an entry point that did not check the site state sends nothing either. The idle site flags the order.
		if (!Yespo_Site_State::gate('order ' . $operation, ['type' => Yespo_Send_Queue::TYPE_ORDER, 'id' => $order->get_id()])) {
			return __( 'The site does not send data to Yespo', 'yespo-cdp' );
		}

		// Without WooCommerce an order cannot be read or mapped; it stays unmarked.
		if (!class_exists('WooCommerce')) {
			Yespo_Site_State::log_not_sent('order ' . $operation, 'WooCommerce is not loaded');
			return __( 'Orders cannot be sent without WooCommerce', 'yespo-cdp' );
		}

		if (empty(get_option('yespo_options'))) {
			return __( 'Empty user authorization data', 'yespo-cdp' );
		}

		$data = Yespo_Order_Mapping::order_woo_to_yes($order);

		if($data){
			$queue = new Yespo_Send_Queue();

			// During an outage nothing is sent: the order is queued (the cron window never picks it again).
			if ($queue->should_queue_at_once()) {
				$queue->queue_item(Yespo_Send_Queue::TYPE_ORDER, $order->get_id());
				return true;
			}

			$outcome = $this->send_order($order, $data, $operation, false);

			if ($outcome['status'] === Yespo_Send_Queue::TEMPORARY) {
				$queue->queue_item(Yespo_Send_Queue::TYPE_ORDER, $order->get_id());
			}
		} else{
			$pending_flag = Yespo_Change_Flags::read(Yespo_Send_Queue::TYPE_ORDER, [$order->get_id()]);
			Yespo_Marks::mark_orders([$order->get_id()]);
			Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_ORDER, $pending_flag);
		}
		return true;

	}

	public function create_bulk_orders_on_yespo($orders, $operation = 'update', $offset = 1){

		global $wpdb;

		if (!Yespo_Site_State::is_built_on_current_site($this->blog_id, 'bulk orders ' . $operation)) {
			return null;
		}

		// Backstop: an entry point that did not check the site state sends nothing either.
		// null (not false, not a message) tells the callers that nothing was sent and nothing was decided about the orders.
		if (!Yespo_Site_State::gate('bulk orders ' . $operation)) {
			return null;
		}

		if (!class_exists('WooCommerce')) {
			Yespo_Site_State::log_not_sent('bulk orders ' . $operation, 'WooCommerce is not loaded');
			return null;
		}

		// Backstop: a bulk send that did not check the pause sends nothing while the account waits after a temporary error.
		if ((new Yespo_Send_Queue())->is_waiting()) {
			return null;
		}

		if (empty(get_option('yespo_options'))) {
			return __( 'Empty user authorization data', 'yespo-cdp' );
		}

		if (isset($orders['orders']) && $orders['orders'] > 0){
			$pending_flags = Yespo_Change_Flags::read(Yespo_Send_Queue::TYPE_ORDER, array_column($orders['orders'], 'externalOrderId'));

			// An export batch writes a temporary error to the remote log itself (nobody waits for it).
			$result = $this->request_result($orders, 'orders', $offset, null, true);
			$response = (int) $result['code'];

			(new Yespo_Export_Orders())->add_entry_queue_items();

			if (($response > 199 && $response < 300) || $response == 400) {
				$orderCounter = 0;
				$values = [];
				$order_logs = [];

				foreach ($orders['orders'] as $item) {
					$order = wc_get_order($item['externalOrderId']);
					if ($order && is_a($order, 'WC_Order') && $order->get_id()) {
						$order_id = $order->get_id();
						$values[] = $order_id;
						$order_logs[] = $order_id;
						$orderCounter++;
					}
				}

				if (!empty($values)) Yespo_Marks::mark_orders($values);
				if (!empty($values)) Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_ORDER, array_intersect_key($pending_flags, array_flip($values)));

				//add log entries
				if (!empty($order_logs)) {
					$this->add_log_order_entry($order_logs, $operation, $response, gmdate('Y-m-d H:i:s', time()));
				}

				return $orderCounter;

			} else if($response === 401){
				// The site is idle from now on (see Yespo_Send_Queue::after_request()); the run ends with the code 401.
				(new Yespo_Export_Orders())->error_export_orders('401');
				return self::RESULT_UNAUTHORIZED;
			} else if(Yespo_Send_Queue::is_temporary($result)){
				// No response (error 0), 429 or 5xx: the account waits (pause set by the send queue), the batch stays where it is.
				return ['error'=> $response];
			}
		}
		return false;
	}

	public function add_time_label($order_id){
		$order = wc_get_order($order_id);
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

		$table_name_order = esc_sql($wpdb->prefix . 'yespo_order_log');
		$placeholders = [];
		$query_values = [];

		foreach ($order_logs as $order_id) {
			$placeholders[] = "(%d, %s, %s, %s)";
			$query_values[] = $order_id;
			$query_values[] = $operation;
			$query_values[] = $response;
			$query_values[] = $time;
		}

		if (!empty($query_values)) {
			$placeholders_string = implode(", ", $placeholders);

			$sql = "
                    INSERT INTO {$table_name_order} (order_id, action, status, created_at) 
                    VALUES {$placeholders_string}
                    ";

			// phpcs:ignore WordPress.DB
			$prepared_sql = $wpdb->prepare($sql, ...$query_values);

			// phpcs:ignore WordPress.DB
			return $wpdb->query($prepared_sql);
		}

		return false;
	}

	//add date to order in table posts
	public function update_last_modified_time($order_id){
		global $wpdb;

		$current_gmt_time = current_time( 'mysql', true );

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
			$pending_flag = Yespo_Change_Flags::read(Yespo_Send_Queue::TYPE_ORDER, [$order->get_id()]);
			Yespo_Marks::mark_orders([$order->get_id()]);
			Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_ORDER, $pending_flag);
			return ['status' => Yespo_Send_Queue::SENT];
		}

		return $this->send_order($order, $data, 'update', true);
	}

	/**
	 * One send of an order (runtime, or a retry job) and what it leads to: the order is marked after a 2xx or a 400 (as in
	 * 1.2.2), a 401 flags the order, a temporary error is left to the caller.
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

		if ($status === Yespo_Send_Queue::SENT || $response == 400) {
			if ($order && is_a($order, 'WC_Order') && $order->get_id()) {
				Yespo_Marks::mark_orders([$order->get_id()]);
				Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_ORDER, $pending_flag);
				(new Yespo_Logging_Data())->create_entry_order($order->get_id(), $operation, $response); //add entry to logfile
				(new Yespo_Logging_Data())->create_single_contact_log($order->get_billing_email()); //add entry contact log file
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
		(new Yespo_Send_Queue())->after_request($result, (string) $type, $offset, $log_temporary, $keep_failure);

		return $result;
	}
}