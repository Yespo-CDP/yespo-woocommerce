<?php

namespace Yespo\Integrations\Webtracking;

class Yespo_Web_Tracking_Aggregator
{
	private $category;
	private $product;
	private $cart;
	private $front;
	private $notFound;
	private $userData;
	public function __construct(){
		$this->category = new Yespo_Category_Event();
		$this->product = new Yespo_Product_Event();
		$this->cart = new Yespo_Cart_Event();
		$this->front = new Yespo_Front_Event();
		$this->notFound = new Yespo_NotFound_Event();
		$this->userData = new Yespo_User_Event();
	}

	public function localize_scripts(){

		// Category, product and cart page events need WooCommerce; without it they are skipped, the other events stay.
		$woocommerce_loaded = class_exists('WooCommerce');
		$category = $woocommerce_loaded ? $this->category->get_data() : null;
		$product = $woocommerce_loaded ? $this->product->get_data() : null;
		$front = $this->front->get_data();
		$notFound = $this->notFound->get_data();
		$cart = $woocommerce_loaded ? $this->cart->get_cart_page() : null;
		$userData = $this->userData->get_data();

		$tracking_data = $this->get_localization_map(
			$category,
			$product,
			$front,
			$notFound,
			$cart,
			$userData
		);

		if (!empty($tracking_data)) {
			wp_localize_script(YESPO_TEXTDOMAIN . '-plugin-script', 'trackingData', $tracking_data);
		}

	}

	private function get_localization_map(
		$category,
		$product,
		$front,
		$notFound,
		$cart,
		$userData
	){

		$tracking_data = [];

		$tracking_data['ajaxUrl'] = esc_url( admin_url( 'admin-ajax.php' ) );
		// The browser keeps its "CustomerData sent" mark per site of the network.
		$tracking_data['blogId'] = get_current_blog_id();
		$tracking_data['getCartContentNonce'] = wp_create_nonce('yespo_get_cart_content_nonce');
		$tracking_data['getAppInboxAuthToken'] = ''; //(new Yespo_Web_Tracking_Script_Configuration())->get_auth_token();
		$tracking_data['getAuthCallbackNonce'] = wp_create_nonce('yespo_get_app_inbox_auth_token_action');


		if (!is_null($category)) {
			$tracking_data['category'] = array(
				'categoryKey' => isset($category['categoryKey']) ? esc_js($category['categoryKey']) : '',
			);
		}

		if (!is_null($product)) {
			$tracking_data['product'] = array(
				'id' => isset($product['id']) ? esc_js($product['id']) : '',
				'price' => isset($product['price']) ? esc_js($product['price']) : '',
				'stock' => isset($product['stock']) ? esc_js($product['stock']) : '',
			);
		}

		if (!is_null($front)) {
			$tracking_data['front'] = array(
				'frontKey' => isset($front['frontKey']) ? esc_js($front['frontKey']) : '',
			);
		}

		if (!is_null($notFound)) {
			$tracking_data['notFound'] = array(
				'notFoundKey' => isset($notFound['notFoundKey']) ? esc_js($notFound['notFoundKey']) : '',
			);
		}

		if (!is_null($cart)) {
			$tracking_data['cart'] = array(
				'cartPageKey' => isset($cart['cartPageKey']) ? esc_js($cart['cartPageKey']) : '',
			);
		}
		// CustomerData is sent by the browser, for a logged-in customer marked on this site (null otherwise).
		if (!is_null($userData) && !empty($userData['externalCustomerId'])) {
			$tracking_data['customerData'] = $userData;
		}

		return $tracking_data;
	}

}