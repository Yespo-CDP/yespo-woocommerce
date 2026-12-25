<?php

namespace Yespo\Integrations\Webtracking;

use Exception;
use Yespo\Integrations\Esputnik\Yespo_Send_Queue;
use Yespo\Integrations\Products\Yespo_Products_Result;

class Yespo_Logging_Remote
{
	// Seconds a log call may take: a log must not hold a request or a job for long (the API calls themselves keep their own timeouts).
	const REQUEST_TIMEOUT = 10;

	// Seconds the next log calls may take at most (set by a caller that has little time left), null for no limit.
	private static $time_limit = null;

	//added in functions yespo_save_settings_via_form_function()
	public static function add_api_key_success()
	{
		$message = "ADD_API_KEY_SUCCESS";
		$log_level =  "INFO";
		$data = self::get_data();

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'add_api_key_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	//added in functions yespo_save_settings_via_form_function()
	public static function add_api_key_error($errorMessage)
	{
		$message = "ADD_API_KEY_FAILED";
		$log_level = "ERROR";
		$data = self::get_data();

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'add_api_key_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	//added in add_tenant_id_to_options() of Yespo_Web_Tracking_Script
	public static function add_site_domain_success($requestBody, $responseBody, $statusCode)
	{
		$message = "ADD_DOMAIN_SUCCESS";
		$log_level = "INFO";
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'add_site_domain_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	//added in add_tenant_id_to_options() of Yespo_Web_Tracking_Script
	public static function add_site_domain_error($errorMessage, $requestBody, $responseBody, $statusCode)
	{
		$message = "ADD_DOMAIN_FAILED";
		$log_level = "ERROR";
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'add_site_domain_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	//added in add_script_to_options() of Yespo_Web_Tracking_Script class
	public static function add_site_script_html_success()
	{
		$message = "INSERT_SITE_SCRIPT_SUCCESS";
		$log_level = "INFO";
		$data = self::get_data();

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'add_site_script_html_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	//added in add_script_to_options() of Yespo_Web_Tracking_Script class
	public static function add_site_script_html_error($errorMessage)
	{
		$message = "INSERT_SITE_SCRIPT_FAILED";
		$log_level = "ERROR";
		$data = self::get_data();

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'add_site_script_html_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	//added in add_script_to_options() of Yespo_Web_Tracking_Script class
	public static function get_site_script_success($responseBody, $statusCode)
	{
		$message = "GET_SCRIPT_SUCCESS";
		$log_level = "INFO";
		$requestBody = null;
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'get_site_script_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	//added in add_script_to_options() of Yespo_Web_Tracking_Script class
	public static function get_site_script_error($errorMessage, $responseBody, $statusCode)
	{
		$message = "GET_SCRIPT_FAILED";
		$log_level = "ERROR";
		$requestBody = null;
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data,$errorMessage), 'get_site_script_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data,$errorMessage));
	}

	//added in start() of Yespo_Web_Push class
	public static function add_web_push_domain_success($requestBody, $responseBody, $statusCode)
	{
		$message = "ADD_WEB_PUSH_DOMAIN_SUCCESS";
		$log_level = "INFO";
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'add_web_push_domain_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	//added in start() of Yespo_Web_Push class
	public static function add_web_push_domain_error($errorMessage, $requestBody, $responseBody, $statusCode)
	{
		$message = "ADD_WEB_PUSH_DOMAIN_FAILED";
		$log_level = "ERROR";
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'add_web_push_domain_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	//added in start() of Yespo_Web_Push class
	public static function get_web_push_script_success($responseBody, $statusCode)
	{
		$message = "GET_WEB_PUSH_SCRIPT_SUCCESS";
		$log_level = "INFO";
		$data = self::get_data(null, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'get_web_push_script_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	//added in start() of Yespo_Web_Push class
	public static function get_web_push_script_error($errorMessage, $responseBody, $statusCode)
	{
		$message = "GET_WEB_PUSH_SCRIPT_FAILED";
		$log_level = "ERROR";
		$data = self::get_data(null, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'get_web_push_script_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	//added in add_script_to_options($script) of Yespo_Web_Push class
	public static function add_web_push_script_html_success()
	{
		$message = "INSERT_WEB_PUSH_SCRIPT_SUCCESS";
		$log_level = "INFO";
		$data = self::get_data();

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'add_web_push_script_html_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	//added in add_script_to_options($script) of Yespo_Web_Push class
	public static function add_web_push_script_html_error($errorMessage)
	{
		$message = "INSERT_WEB_PUSH_SCRIPT_FAILED";
		$log_level = "ERROR";
		$data = self::get_data();

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'add_web_push_script_html_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	//added in add_script_to_options($script) of Yespo_Web_Push class
	public static function add_swjs_site_root_success($responseBody, $statusCode)
	{
		$message = "ADD_SERVICE_WORKER_SUCCESS";
		$log_level = "INFO";
		$data = self::get_data(null, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'add_swjs_site_root_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	//added in add_script_to_options($script) of Yespo_Web_Push class
	public static function add_swjs_site_root_error($errorMessage, $responseBody, $statusCode)
	{
		$message = "ADD_SERVICE_WORKER_FAILED";
		$log_level = "ERROR";
		$data = self::get_data(null, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'add_swjs_site_root_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	public static function data_sync_error($errorMessage)
	{
		$message = "DATA_SYNC_FAILED";
		$log_level = "ERROR";
		$data = self::get_data();
		$errorMessage = 'Error ' . $errorMessage;

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'data_sync_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	public static function add_contacts_bulk_success($response_body, $code, $offset)
	{
		$message = "SEND_CONTACTS_BULK_SUCCESS";
		$log_level = "INFO";
		$data = self::get_data(null, $response_body, $code, $offset);

		(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'add_contacts_bulk_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	public static function add_contacts_bulk_error($errorMessage, $response_body, $code, $offset)
	{
		$message = "SEND_CONTACTS_BULK_FAILED";
		$log_level = "ERROR";
		$data = self::get_data(null, $response_body, $code, $offset);
		$errorMessage = 'Error ' . $errorMessage;

		(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'add_contacts_bulk_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	public static function add_orders_bulk_success($response_body, $code, $offset)
	{
		$message = "SEND_ORDERS_BULK_SUCCESS";
		$log_level = "INFO";
		$data = self::get_data(null, $response_body, $code, $offset);

		(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'add_orders_bulk_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	public static function add_orders_bulk_error($errorMessage, $response_body, $code, $offset)
	{
		$message = "SEND_ORDERS_BULK_FAILED";
		$log_level = "ERROR";
		$data = self::get_data(null, $response_body, $code, $offset);
		$errorMessage = 'Error ' . $errorMessage;

		(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'add_orders_bulk_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	/**
	 * A failed delete of an order in Yespo (a temporary error or a final answer), as the Shopify integration reports it.
	 * Added in the sender of the pending deletes.
	 *
	 * @param string $external_id   Order id (externalOrderId).
	 * @param string $response_body Response body, empty without a response.
	 * @param int    $code          HTTP status, 0 without a response.
	 * @param string $error         Error message of a request that got no response.
	 * @return mixed
	 */
	public static function delete_order_error($external_id, $response_body, $code, $error = '')
	{
		$message = "CUSTOM_LOG_DELETE_YESPO_ORDERS_ERROR";
		$log_level = "ERROR";
		$data = self::get_data(['externalOrderId' => (string) $external_id], $response_body, (int) $code);
		$reason = (int) $code > 0 ? (string) (int) $code : 'no response' . ('' !== $error ? ': ' . $error : '');
		$errorMessage = 'Error deleting order ' . $external_id . ': ' . $reason;

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	/**
	 * A failed delete or erasure of a contact in Yespo (a temporary error or a final answer), as the Shopify integration names
	 * it. Added in the sender of the pending deletes.
	 *
	 * @param string $external_id   User id (externalCustomerId).
	 * @param bool   $erase         A GDPR erasure.
	 * @param string $response_body Response body, empty without a response.
	 * @param int    $code          HTTP status, 0 without a response.
	 * @param string $error         Error message of a request that got no response.
	 * @return mixed
	 */
	public static function delete_contact_error($external_id, $erase, $response_body, $code, $error = '')
	{
		$message = "CUSTOM_LOG_DELETE_YESPO_CONTACTS_ERROR";
		$log_level = "ERROR";
		$data = self::get_data(['externalCustomerId' => (string) $external_id, 'erase' => (bool) $erase], $response_body, (int) $code);
		$reason = (int) $code > 0 ? (string) (int) $code : 'no response' . ('' !== $error ? ': ' . $error : '');
		$errorMessage = 'Error deleting contact ' . $external_id . ': ' . $reason;

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	public static function web_tracking_sync_error($errorMessage)
	{
		$message = "WEB_TRACKING_FAILED";
		$log_level = "ERROR";
		$data = self::get_data();

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'web_tracking_sync_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	// add in add_to_cart_event(), after_cart_item_quantity_update(), cart_item_removed() of Yespo_Cart_Event class
	public static function send_status_cart_event_success($requestBody, $responseBody, $statusCode)
	{
		$message = "WEB_TRACKING_STATUSCART_SUCCESS";
		$log_level = "INFO";
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'send_status_cart_event_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	// add in add_to_cart_event(), after_cart_item_quantity_update(), cart_item_removed() of Yespo_Cart_Event class
	public static function send_status_cart_event_error($errorMessage, $requestBody, $responseBody, $statusCode)
	{
		$message = "WEB_TRACKING_STATUSCART_ERROR";
		$log_level = "ERROR";
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'send_status_cart_event_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	//added in send_order_to_yespo() of Yespo_Purchased_Event class
	public static function send_purchased_items_event_success($requestBody, $responseBody, $statusCode)
	{
		$message = "WEB_TRACKING_PURCHASED_ITEMS_SUCCESS";
		$log_level = "INFO";
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'send_purchased_items_event_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	//added in send_order_to_yespo() of Yespo_Purchased_Event class
	public static function send_purchased_items_event_error($errorMessage, $requestBody, $responseBody, $statusCode)
	{
		$message = "WEB_TRACKING_PURCHASED_ITEMS_ERROR";
		$log_level = "ERROR";
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'send_purchased_items_event_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	//added in send_order_to_yespo() of Yespo_Purchased_Event class
	public static function send_customer_data_event_success($requestBody, $responseBody, $statusCode)
	{
		$message = "WEB_TRACKING_CUSTOMER_DATA_SUCCESS";
		$log_level = "INFO";
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'send_customer_data_event_success');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	//added in send_order_to_yespo() of Yespo_Purchased_Event class
	public static function send_customer_data_event_error($errorMessage, $requestBody, $responseBody, $statusCode)
	{
		$message = "WEB_TRACKING_CUSTOMER_DATA_ERROR";
		$log_level = "ERROR";
		$data = self::get_data($requestBody, $responseBody, $statusCode);

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('400', self::generate_json($message, $log_level, $data, $errorMessage), 'send_customer_data_event_error');

		return self::send_curl_request(self::generate_json($message, $log_level, $data, $errorMessage));
	}

	/*
	 * added in request() of Yespo_Api_Client (calls with remote_log) and in after_request() of Yespo_Send_Queue */
	public static function export_data_dealing($response_body, $code, $type_response, $offset){
		if($response_body && $code > 199 && $code < 300 && $type_response === 'users' && $offset > 0) self::add_contacts_bulk_success($response_body, $code, $offset);
		// A code below 199 with a body is reported as a failed contacts batch, whatever the type of the request.
		else if(($response_body && $code < 199) || ($code > 299 && $type_response === 'users' && $offset > 0)) self::add_contacts_bulk_error($code, $response_body, $code, $offset);
		else if($response_body && $code > 199 && $code < 300 && $type_response === 'orders' && $offset > 0) self::add_orders_bulk_success($response_body, $code, $offset);
		else if($code > 299 && $type_response === 'orders' && $offset > 0) self::add_orders_bulk_error($code, $response_body, $code, $offset);
		else if($code > 299) self::data_sync_error($code);
	}

	//added in enable_app_inbox() of Yespo_Web_Tracking_Script_Configuration class
	public static function set_app_inbox_enable()
	{
		$message = "APP_INBOX_ENABLED";
		$log_level = "INFO";
		$data = self::get_data();

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'set app inbox enable');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	//added in disable_app_inbox() of Yespo_Web_Tracking_Script_Configuration class
	public static function set_app_inbox_disable()
	{
		$message = "APP_INBOX_DISABLED";
		$log_level = "INFO";
		$data = self::get_data();

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('200', self::generate_json($message, $log_level, $data), 'set app inbox disable');

		return self::send_curl_request(self::generate_json($message, $log_level, $data));
	}

	/*
	 * Same places as export_data_dealing(), for a request that got no response (network error, timeout): the entry is
	 * written from a retry job or an export batch, never from the request of a customer. */
	public static function export_no_response($error_message, $type_response, $offset){
		$error_message = 'no response: ' . $error_message;
		if($type_response === 'users' && $offset > 0) self::add_contacts_bulk_error($error_message, '', 0, $offset);
		else if($type_response === 'orders' && $offset > 0) self::add_orders_bulk_error($error_message, '', 0, $offset);
		else self::data_sync_error($error_message);
	}

	/**
	 * Shorten the time the next log calls may take (a caller that has only a part of a second or a few seconds left).
	 *
	 * @param float|null $seconds Seconds, null to remove the limit.
	 */
	public static function limit_time($seconds){
		self::$time_limit = null === $seconds ? null : (float) $seconds;
	}

	//added in enable() of Yespo_Products_Pass class
	public static function product_sync_enabled()
	{
		return self::send_curl_request(self::generate_json("PRODUCT_SYNC_ENABLED", "INFO", self::get_data()));
	}

	//added in disable() of Yespo_Products_Pass class
	public static function product_sync_disabled()
	{
		return self::send_curl_request(self::generate_json("PRODUCT_SYNC_DISABLED", "INFO", self::get_data()));
	}

	//added in fail() of Yespo_Products_Pass class
	public static function product_sync_failed($errorMessage)
	{
		return self::send_curl_request(self::generate_json("PRODUCT_SYNC_FAILED", "ERROR", self::get_data(), 'Error ' . $errorMessage));
	}

	/**
	 * The entry of one request of the Products API: SEND_ or DELETE_PRODUCTS_BULK_SUCCESS when Yespo answered about the
	 * products (some of them may be rejected), _FAILED otherwise. Nothing is written without a request (a wait for the limit
	 * of requests per minute, a refusal), for a rejected key (401) and when the run has no time left; the request of the log
	 * gets the time that is left at most. Added in the runner of the product queue and in the sender of the pending deletes.
	 *
	 * @param Yespo_Products_Result $result   Result of the request.
	 * @param array                 $ids      Ids of the sent products.
	 * @param bool                  $deletion The request deletes the products.
	 * @param float                 $deadline Time (microtime) the run has to be over at.
	 * @return void
	 */
	public static function products_bulk(Yespo_Products_Result $result, array $ids, $deletion, $deadline)
	{
		if (in_array($result->status, array(Yespo_Products_Result::WAIT, Yespo_Products_Result::REFUSED, Yespo_Products_Result::UNAUTHORIZED), true) || empty($ids)) return;

		$left = $deadline - microtime(true);

		if ($left <= 0) return;

		// Logging must not change what the caller does with the answer.
		try {
			$success = $result->is_success();

			if ($deletion) $message = $success ? 'DELETE_PRODUCTS_BULK_SUCCESS' : 'DELETE_PRODUCTS_BULK_FAILED';
			else $message = $success ? 'SEND_PRODUCTS_BULK_SUCCESS' : 'SEND_PRODUCTS_BULK_FAILED';

			$errorMessage = '';

			if (!$success) {
				if ($result->code === 0) $errorMessage = 'Error no response: ' . $result->error;
				else if ($result->code >= 200 && $result->code < 300) $errorMessage = 'Error ' . $result->code . ': the answer has no results of the products';
				else $errorMessage = 'Error ' . $result->code;
			}

			// The offset is the id of the last product of the request, as for the batches of contacts and orders.
			$fields = $deletion
				? array('productsCount' => count($ids), 'productIds' => array_map('strval', array_values($ids)))
				: array('offset' => max(array_map('intval', $ids)));

			$fields['responseBody'] = self::get_products_response_body($result->body);
			$fields['statusCode'] = self::get_status_text($result->code);

			self::limit_time($left);
			self::send_curl_request(self::generate_json($message, $success ? 'INFO' : 'ERROR', self::get_products_data($fields), $errorMessage));
		} catch (\Throwable $e) {
			unset($e);
		} finally {
			self::limit_time(null);
		}
	}

	/***
	 * Private methods
	 ***/
	private static function get_orgid() {
		if ( get_option( 'yespo_options' ) !== false ) {
			$options = get_option('yespo_options', array());
			if (isset($options['yespo_orgId'])) return sanitize_text_field($options['yespo_orgId']);
		}
		return null;
	}

	private static function get_data(
		$requestBody = null,
		$responseBody = null,
		$statusCode = null,
		$offset = null
	)
	{
		$data['domain'] = home_url();
		if (!empty($requestBody)) $data['requestBody'] = $requestBody;
		if (!empty($offset)) $data['offset'] = $offset;
		if (!empty($responseBody)) $data['responseBody'] = $responseBody;
		if (!empty($statusCode)) $data['statusCode'] = $statusCode;

		return wp_json_encode($data, JSON_UNESCAPED_SLASHES);
		//return $data;
	}

	private static function generate_json($message, $log_level, $data, $errorMessage = '')
	{
		$orgId = self::get_orgid();
		return [
			'orgId'   => intval($orgId),
			'typeCMS'  => 'Woocommerce',
			'errorMessage' => $errorMessage,
			'data'    => $data,
			'message' => $message,
			'log_level'    => $log_level
		];
	}

	private static function send_curl_request($json)
	{
		$url = "https://events.yespo.io/logs/v1/plugin";
		$auth_data = get_option('yespo_options');
		$code = null;

		try {
			$args = [
				'method'  => "POST",
				'timeout' => null === self::$time_limit ? self::REQUEST_TIMEOUT : min(self::REQUEST_TIMEOUT, self::$time_limit),
				'headers' => [
					'Accept'        => 'application/json; charset=UTF-8',
					'Authorization' => 'Basic ' . base64_encode(':' . $auth_data['yespo_api_key']),
					'Content-Type'  => 'application/json',
				],
				'body'    => !empty($json) ? wp_json_encode($json) : '',
			];

			// On a WP_Error the code and the body below are empty and the result carries an empty code; a log call never throws.
			$response = wp_remote_request($url, $args);

			$code = wp_remote_retrieve_response_code($response);
			$body = wp_remote_retrieve_body($response);

			$decoded_body = json_decode($body, true);

			$result = wp_json_encode([
				'response_body' => $decoded_body ?: $body,
				'code' => $code,
			], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);


			//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file($code, $result, 'sent data to remote logs');

			return $result;

		} catch (Exception $e) {
			(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file($code, wp_json_encode($e), 'sent data to remote logs error');
			return 'Error: ' . $e->getMessage();
		}

	}

	/**
	 * The data of an entry about a request of the Products API. Unlike get_data() it keeps empty values.
	 *
	 * @param array $fields Fields after the domain.
	 * @return string JSON.
	 */
	private static function get_products_data(array $fields)
	{
		return wp_json_encode(array('domain' => home_url()) + $fields, JSON_UNESCAPED_SLASHES);
	}

	/**
	 * The answer of the Products API as it goes to the log: of an answer about the products only the summary and the rejected
	 * ones, and never more than the size of the other logged bodies.
	 *
	 * @param array|string $body Body of the answer, empty without one.
	 * @return array|string|\stdClass An empty object without a body; a cut string when it is too long.
	 */
	private static function get_products_response_body($body)
	{
		if (is_array($body) && isset($body['items']) && is_array($body['items'])) {
			// One product gives an object, several a list.
			$items = isset($body['items']['status']) || isset($body['items']['productId']) ? array($body['items']) : $body['items'];
			$rejected = array();

			foreach ($items as $item) {
				if (!is_array($item) || !isset($item['status']) || $item['status'] !== Yespo_Products_Result::ITEM_ACCEPTED) $rejected[] = $item;
			}

			$body = isset($body['summary']) ? array('summary' => $body['summary']) : array();

			if (!empty($rejected)) $body['items'] = $rejected;
		}

		if (empty($body)) return new \stdClass();

		$text = is_string($body) ? $body : (string) wp_json_encode($body);

		// A decoded answer that fits goes as it is; its text is valid UTF-8.
		if (!is_string($body) && strlen($text) <= Yespo_Send_Queue::MAX_LOGGED_BODY) return $body;

		return self::get_utf8_characters(substr($text, 0, Yespo_Send_Queue::MAX_LOGGED_BODY));
	}

	/**
	 * The whole UTF-8 characters of a text. A character cut in half, or bytes that are not UTF-8 at all, would make the entry
	 * impossible to encode. Matched byte by byte: mbstring and iconv may be missing, and wp_check_invalid_utf8() of older
	 * WordPress raises a notice and returns false for a half character.
	 *
	 * @param string $text Any bytes, not longer than a logged body.
	 * @return string
	 */
	private static function get_utf8_characters($text)
	{
		preg_match_all('/(?:[\x00-\x7F]++|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})++/', $text, $characters);

		return implode('', $characters[0]);
	}

	/**
	 * @param int $code HTTP status, 0 without a response.
	 * @return string The status with its reason, "200 OK".
	 */
	private static function get_status_text($code)
	{
		return $code > 0 ? rtrim($code . ' ' . get_status_header_desc($code), ' ') : '0 No response';
	}

}