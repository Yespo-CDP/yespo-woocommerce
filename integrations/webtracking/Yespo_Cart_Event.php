<?php

namespace Yespo\Integrations\Webtracking;

class Yespo_Cart_Event extends Yespo_Web_Tracking_Abstract
{
	const CART_HASH = 'cart_hash';
	const YESPO_OPTIONS = 'yespo_options';
	private $options;
	// API key the options were read with: a key saved in the meantime keeps the cart hash of the old one out.
	private $started_with_key;

	public function __construct(){
		$this->options = get_option(self::YESPO_OPTIONS);
		$this->started_with_key = (is_array($this->options) && isset($this->options['yespo_api_key'])) ? (string) $this->options['yespo_api_key'] : '';
	}

	// SEND DATA TO YESPO
	public function add_to_cart_event() {
		if(!(new Yespo_User_Event())->get_webId()) return false;
		$json = $this->generate_json();
		$response = json_decode(Yespo_Web_Tracking_Curl_Request::curl_request($json), true);

		(new Yespo_Logger())->write_to_file('StatusCart', $json, $response['response_body']);

		if($response['code'] > 199 && $response['code'] < 300) Yespo_Logging_Remote::send_status_cart_event_success($response['request_data'], $response['response_body'], $response['code']);
		else Yespo_Logging_Remote::send_status_cart_event_error($response['message'], $response['request_data'], $response['response_body'], $response['code']);

		return true;
	}

	public function after_cart_item_quantity_update() {
		if(!(new Yespo_User_Event())->get_webId()) return false;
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

			$cart_items['GUID'] =  WC()->cart->get_cart_hash();

			if(empty($cart_items['GUID'])){
				$cart_items['GUID'] = $this->get_option();
				$cart_items['empty'] = true;
				//$this->update_option('');
			} else $this->update_option($cart_items['GUID']);

			return $cart_items;

		}
		return null;
	}

	private function update_option($cart_hash){
		$cart_hash = sanitize_text_field($cart_hash);
		// The same hash is not written again (the cart is read on every cart request).
		if ($this->get_option() === $cart_hash) return;
		$this->options[self::CART_HASH] = $cart_hash;
		yespo_update_options_key(self::CART_HASH, $cart_hash, $this->started_with_key);
	}

	public function get_option(){
		if (isset($this->options[self::CART_HASH])) return $this->options[self::CART_HASH];
		return false;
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
			"GUID" => $cart_data['GUID'] ?? uniqid(),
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

		if (isset($cart_items['empty']) && $cart_items['empty'] === true ) $this->update_option('');

		return [
			"GeneralInfo" => $general_info,
			"StatusCart" => $status_cart
		];
	}

}