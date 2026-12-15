<?php

namespace Yespo\Integrations\Webtracking;

class Yespo_Cart_Event extends Yespo_Web_Tracking_Abstract
{
	// WooCommerce session keys: the visitor's cart GUID and the times of the last cart events (deduplication).
	const SESSION_GUID_KEY = 'yespo_cart_guid';
	const SESSION_EVENTS_KEY = 'yespo_cart_events';
	// Seconds in which a repeated add / update event of one visitor is dropped.
	const EVENT_WINDOW = 3;

	// SEND DATA TO YESPO
	public function add_to_cart_event() {
		if(!(new Yespo_User_Event())->get_webId()) return false;
		if($this->is_repeated_event('add')) return false;
		$json = $this->generate_json();
		$response = json_decode(Yespo_Web_Tracking_Curl_Request::curl_request($json), true);

		(new Yespo_Logger())->write_to_file('StatusCart', $json, $response['response_body']);

		if($response['code'] > 199 && $response['code'] < 300) Yespo_Logging_Remote::send_status_cart_event_success($response['request_data'], $response['response_body'], $response['code']);
		else Yespo_Logging_Remote::send_status_cart_event_error($response['message'], $response['request_data'], $response['response_body'], $response['code']);

		return true;
	}

	public function after_cart_item_quantity_update() {
		if(!(new Yespo_User_Event())->get_webId()) return false;
		if($this->is_repeated_event('update')) return false;
		$json = $this->generate_json();
		$response = json_decode(Yespo_Web_Tracking_Curl_Request::curl_request($json), true);

		(new Yespo_Logger())->write_to_file('StatusCart', $json, $response['response_body']);
		if($response['code'] > 199 && $response['code'] < 300) Yespo_Logging_Remote::send_status_cart_event_success($response['request_data'], $response['response_body'], $response['code']);
		else Yespo_Logging_Remote::send_status_cart_event_error($response['message'], $response['request_data'], $response['response_body'], $response['code']);

		return true;
	}

	public function cart_item_removed() {
		if(!(new Yespo_User_Event())->get_webId()) return false;
		$json = $this->generate_json();
		$response = json_decode(Yespo_Web_Tracking_Curl_Request::curl_request($json), true);

		(new Yespo_Logger())->write_to_file('StatusCart', $json, $response['response_body']);
		if($response['code'] > 199 && $response['code'] < 300) Yespo_Logging_Remote::send_status_cart_event_success($response['request_data'], $response['response_body'], $response['code']);
		else Yespo_Logging_Remote::send_status_cart_event_error($response['message'], $response['request_data'], $response['response_body'], $response['code']);

		return true;
	}


	// GET CART DATA
	public function get_data(){
		// TODO: Implement get_data() method.
		$cart_items = [];
		if ( class_exists( 'WooCommerce' ) && WC()->cart ) {

			foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
				$product = $cart_item['data'];
				$cart_items['products'][] = array(
					'productKey' => strval($product->get_id()),
					'price' => $product->get_price(),
					'quantity' => $cart_item['quantity'],
					'currency' => get_woocommerce_currency()
				);
			}

			$cart_items['GUID'] = WC()->cart->get_cart_hash();

			if(empty($cart_items['GUID'])){
				// An emptied cart is reported with the GUID the visitor's last cart had.
				$cart_items['GUID'] = $this->get_guid();
				$cart_items['empty'] = true;
			} else $this->set_guid($cart_items['GUID']);

			return $cart_items;

		}
		return null;
	}

	// GUID of the cart of the current visitor, false when there is none stored.
	public function get_guid(){
		$session = $this->get_session();
		if (!$session) return false;
		$guid = $session->get(self::SESSION_GUID_KEY);
		return !empty($guid) ? (string) $guid : false;
	}

	// Forget the stored GUID and event times of the current visitor (the cart is over).
	public function clear_session_state(){
		$session = $this->get_session();
		if (!$session) return;
		$session->set(self::SESSION_GUID_KEY, null);
		$session->set(self::SESSION_EVENTS_KEY, null);
	}

	//DETECTING CART PAGE
	public function get_cart_page(){
		if (is_cart()) {
			return [
				'cartPageKey' => 'StatusCartPage'
			];
		}
		return null;
	}


	//GENERATE JSON FOR TRANSFERING
	public function generate_json() {
		$cart_data = $this->get_data();

		$general_info = (new Yespo_User_Event)->generate_user_array("StatusCart", '');
		$status_cart = [
			"GUID" => !empty($cart_data['GUID']) ? $cart_data['GUID'] : uniqid(),
			"Products" => array_map(function ($product) {
				return array_filter([
					"productKey" => $product['productKey'] ?? null,
					"price" => $product['price'] ?? null,
					"discount" => $product['discount'] ?? null,
					"quantity" => $product['quantity'] ?? null,
					"price_currency_code" => $product['currency'] ?? null
				], function ($value) {
					return !is_null($value);
				});
			}, $cart_data['products'] ?? [])
		];

		// The empty cart is sent with its GUID, then the GUID is forgotten.
		if (!empty($cart_data['empty'])) $this->clear_session_state();

		return [
			"GeneralInfo" => $general_info,
			"StatusCart" => $status_cart
		];
	}

	// WooCommerce session of the visitor; null where there is none (admin, cron, REST) or it has not started yet.
	private function get_session(){
		if (!function_exists('WC')) return null;
		$session = WC()->session;
		if (!is_object($session) || !method_exists($session, 'get') || !method_exists($session, 'set')) return null;
		// A guest session starts with the first item in the cart: the cookie is set after this request's hooks ran.
		if (method_exists($session, 'has_session') && !$session->has_session() && !(WC()->cart && !WC()->cart->is_empty())) return null;
		return $session;
	}

	private function set_guid($guid){
		$session = $this->get_session();
		if (!$session) return;
		$session->set(self::SESSION_GUID_KEY, sanitize_text_field($guid));
	}

	// True when the visitor already had the same event within the last seconds; marks the event otherwise.
	private function is_repeated_event($event){
		$session = $this->get_session();
		if (!$session) return false;

		$events = $session->get(self::SESSION_EVENTS_KEY);
		if (!is_array($events)) $events = [];

		$now = time();
		if (isset($events[$event]) && $now - (int) $events[$event] < self::EVENT_WINDOW) return true;

		$events[$event] = $now;
		$session->set(self::SESSION_EVENTS_KEY, $events);
		return false;
	}

}