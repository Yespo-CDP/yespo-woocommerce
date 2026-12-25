<?php

namespace Yespo\Integrations\Esputnik;

use DateTime;
use WC_Order;
use WC_Order_Item_Shipping;

class Yespo_Order_Mapping
{
	const INITIALIZED = 'INITIALIZED';
	const IN_PROGRESS = 'IN_PROGRESS';
	const CANCELLED = 'CANCELLED';
	const DELIVERED = 'DELIVERED';
	const NO_CATEGORY = 'no category';

	/**
	 * One order as the body of a single send ("orders" with one entry).
	 *
	 * @param \WC_Order $order Order.
	 * @return array|false False when the order has nothing to send (see order_bulk_woo_to_yes()).
	 */
	public static function order_woo_to_yes($order){
		$item = self::order_bulk_woo_to_yes($order);

		if($item === false) return false;

		return ['orders' => [$item]];
	}

	/**
	 * One order as an entry of the "orders" list: the only builder of the order payload, used by the single send, the bulk
	 * export and the "change not sent" flags.
	 *
	 * An order is not sent when it has no customer (a guest), no email and no phone: Yespo has nobody to attach it to.
	 * An order of a registered customer is sent even without email and phone.
	 * An order of a customer who was deleted or erased (flagged by Yespo_Order_Guard) and an order WooCommerce anonymized is never
	 * sent: this is the one check of every send path (runtime, export, retry jobs, "change not sent" flags); the callers treat
	 * false as "nothing to send" (nothing is marked, the flag of the order is cleared, no error is logged).
	 *
	 * @param \WC_Order|false|null $order Order.
	 * @return array|false False when the order is missing or has nothing to send.
	 */
	public static function order_bulk_woo_to_yes($order){
		if(!$order instanceof WC_Order) return false;

		if(Yespo_Order_Guard::is_blocked($order)) return false;

		$orderArray = self::order_transformation_to_array($order);
		if (isset($orderArray['phone']) && !empty($orderArray['phone'])) {
			$phoneNumber = $orderArray['phone'];
		} else $phoneNumber = '';

		$data['status'] = $orderArray['status'];
		$data['externalOrderId'] = $orderArray['externalOrderId'];
		if($orderArray['externalCustomerId']) $data['externalCustomerId'] = $orderArray['externalCustomerId'];
		$data['totalCost'] = $orderArray['totalCost'];
		$data['email'] = $orderArray['email'];
		if ($orderArray['date']) $data['date'] = $orderArray['date'];
		$data['currency'] = $orderArray['currency'];
		if(Yespo_Contact_Validation::name_validation($orderArray['firstName'])) $data['firstName'] = $orderArray['firstName'];
		if(Yespo_Contact_Validation::lastname_validation($orderArray['lastName'])) $data['lastName'] = $orderArray['lastName'];
		$data['deliveryAddress'] = $orderArray['deliveryAddress'];
		$data['deliveryMethod'] = $orderArray['deliveryMethod'];
		$data['phone'] = preg_replace("/[^0-9]/", "", $phoneNumber);
		$data['shipping'] = $orderArray['shipping'];
		$data['discount'] = $orderArray['discount'];
		$data['taxes'] = $orderArray['taxes'];
		$data['source'] = $orderArray['source'];
		$data['paymentMethod'] = $orderArray['paymentMethod'];
		$data['items'] = self::get_orders_items($order);
		if($orderArray['additionalInfo']) $data['additionalInfo']['comment'] = $orderArray['additionalInfo'];

		if(empty($data['externalCustomerId']) && empty($data['email']) && empty($data['phone'])){
			return false;
		}

		return $data;
	}

	//array orders for bulk export (orders that cannot be read or have nothing to send are left out)
	public static function create_bulk_order_export_array($orders){
		$data = [];
		if($orders && count($orders) > 0){
			foreach($orders as $order){
				$item = self::order_bulk_woo_to_yes(wc_get_order($order->ID));
				if($item !== false) $data['orders'][] = $item;
			}
		}
		return $data;
	}

	private static function order_transformation_to_array($order){
		return [
			'externalOrderId' => sanitize_text_field($order->get_id()),
			'externalCustomerId' => !empty($order) && !is_bool($order)? $order->get_user_id() : '',
			'totalCost' => sanitize_text_field($order->get_total()),
			'status' => self::get_order_status($order->get_status()) ? self::get_order_status($order->get_status()) : self::INITIALIZED,
			'email' => (!empty($order) && !is_bool($order) && method_exists($order, 'get_billing_email') && !empty($order->get_billing_email())) ? $order->get_billing_email() : '',
			'date' => self::get_order_date($order),
			'currency' => sanitize_text_field($order->get_currency()),
			'firstName' => (!empty($order) && !is_bool($order) && method_exists($order, 'get_billing_first_name') && !empty($order->get_billing_first_name())) ? sanitize_text_field($order->get_billing_first_name()) : (!empty($order) && !is_bool($order) && method_exists($order, 'get_shipping_first_name') && !empty($order->get_shipping_first_name()) ? sanitize_text_field($order->get_shipping_first_name()) : ''),
			'lastName' => (!empty($order) && !is_bool($order) && method_exists($order, 'get_billing_last_name') && !empty($order->get_billing_last_name())) ? sanitize_text_field($order->get_billing_last_name()) : (!empty($order) && !is_bool($order) && method_exists($order, 'get_shipping_last_name') && !empty($order->get_shipping_last_name()) ? sanitize_text_field($order->get_shipping_last_name()) : ''),
			'deliveryAddress' => self::get_delivery_address($order, 'shipping') ? sanitize_text_field(self::get_delivery_address($order, 'shipping')) : ( self::get_delivery_address($order, 'billing') ? sanitize_text_field(self::get_delivery_address($order, 'billing')) : ''),
			'deliveryMethod' => self::get_delivery_method($order),
			'phone' => self::get_phone_number($order),
			'shipping' => ($order->get_shipping_total()) ? $order->get_shipping_total() : '',
			'discount' => ($order->get_discount_total()) ? $order->get_discount_total() : '',
			'taxes' => ($order->get_total_tax()) ? $order->get_total_tax() : '',
			'source' => ($order->get_created_via()) ? $order->get_created_via() : '',
			'paymentMethod' => ($order->get_payment_method()) ? $order->get_payment_method() : '',
			'country_id' => (!empty($order) && !is_bool($order) && method_exists($order, 'get_billing_country') && !empty($order->get_billing_country())) ? $order->get_billing_country() : (!empty($order) && !is_bool($order) && method_exists($order, 'get_shipping_country') && !empty($order->get_shipping_country()) ? $order->get_shipping_country() : ''),
			'additionalInfo' => (!empty($order) && !is_bool($order) && method_exists($order, 'get_customer_note') && !empty($order->get_customer_note()))? $order->get_customer_note():''
		];
	}

	private static function get_delivery_address($order, $way){
		$deliveryAddress = '';
		$fields = array('address_2', 'address_1', 'city', 'state', 'postcode', 'country');

		foreach ($fields as $field) {
			$method = 'get_' . $way . '_' . $field;
			$value = (!empty($order) && !is_bool($order) && method_exists($order, $method)) ? $order->$method() : '';
			if($field === 'country') $value = self::get_country_name($value);
			if($field === 'state'){
				$method = 'get_' . $way . '_country';
				$country = (!empty($order) && !is_bool($order) && method_exists($order, $method)) ? $order->$method() : '';
				$value = self::get_state_name($country, $value);
			}

			if (!empty($value)) {
				$deliveryAddress .= $value . ' ';
			}
		}
		return $deliveryAddress;
	}

	private static function get_order_status($order_status){
		switch ($order_status){
			case 'processing':
			case 'on-hold':
				$result = self::IN_PROGRESS;
				break;
			case 'failed':
			case 'cancelled':
			case 'trash':
			case 'refunded':
				$result = self::CANCELLED;
				break;
			case 'completed':
				$result = self::DELIVERED;
				break;
			default:
				$result = self::INITIALIZED;
		}
		return $result;
	}

	private static function get_orders_items($order){
		$data = [];
		$i = 0;
		if (!empty($order) && !is_bool($order) && method_exists($order, 'get_items')) {
			foreach ($order->get_items() as $item_id => $item) {
				$variation_id = method_exists($item, 'get_variation_id') ? $item->get_variation_id() : 0;
				$final_product_id = $variation_id ? $variation_id : $item->get_product_id();

				$data[$i]['externalItemId'] = $final_product_id;
				$data[$i]['name'] = $item->get_name();
				$data[$i]['category'] = self::get_product_category($data[$i]['externalItemId']);
				$data[$i]['quantity'] = $item->get_quantity();
				$data[$i]['cost'] = $item->get_subtotal();
				$data[$i]['url'] = get_permalink( $data[$i]['externalItemId'] );
				$data[$i]['imageUrl'] = self::get_product_thumbnail_url($data[$i]['externalItemId']);
				$data[$i]['description'] = ($productUnit = wc_get_product($data[$i]['externalItemId'])) ? $productUnit ->get_short_description() : '';
				$i++;
			}
		}
		return $data;
	}

	private static function get_product_category($product_id){
		$terms = wp_get_post_terms( $product_id, 'product_cat' );
		$categories = [];
		if ( !empty( $terms ) && !is_wp_error( $terms ) ) {
			$categories = array_map(function($term) {
				return $term->name;
			}, $terms);
		}
		return !empty($categories) ? implode(", ", $categories) : self::NO_CATEGORY;
	}
	private static function get_product_thumbnail_url($product_id){
		$image_id = get_post_thumbnail_id( $product_id );
		if ( $image_id ) $image_src = wp_get_attachment_image_src( $image_id, 'full' );
		return !empty($image_src) && is_array($image_src) ? $image_src[0] : '';
	}

	private static function get_country_name($country_id){
		if(!empty($country_id)) {
			$country_list = WC()->countries->get_countries();
			if (isset($country_list[$country_id])) {
				return $country_list[$country_id];
			}
		}
	}
	/** get state name by ID **/
	private static function get_state_name($country_id, $state_id){
		if(!empty($country_id) && !empty($state_id)) {
			$states = WC()->countries->get_states($country_id);
			if (isset($states[$state_id])) {
				return $states[$state_id];
			}
		}
	}

	/* phone */
	private static function get_phone_number($order){
		$phone = (!empty($order) && !is_bool($order) && method_exists($order, 'get_billing_phone') && !empty($order->get_billing_phone())) ? $order->get_billing_phone() : (!empty($order) && !is_bool($order) && method_exists($order, 'get_shipping_phone') && !empty($order->get_shipping_phone()) ? $order->get_shipping_phone() : '');
		if(!empty($phone)){
			$validated_phone = self::phone_validation(trim(sanitize_text_field($phone), " \n\r\t\v\x00"));
			if($validated_phone) return $validated_phone;
		}
		return '';
	}

	private static function phone_validation($phone){
		$digits = preg_replace('/\D/', '', $phone);

		$phone_length = strlen($digits);
		if ($phone_length > 4 && $phone_length < 16) {
			return $digits;
		}

		return false;
	}

	private static function get_time_order_created($order_time_created){
		if ($order_time_created) {
			$order_time = new DateTime($order_time_created);
			$formatted_order_time = $order_time->format('Y-m-d\TH:i:s.uP');

			return $formatted_order_time;
		}
	}

	private static function get_delivery_method( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return '';
		}

		$shipping_items = $order->get_items( 'shipping' );

		if ( empty( $shipping_items ) ) {
			return '';
		}

		$first_shipping = reset( $shipping_items );

		return ( $first_shipping instanceof WC_Order_Item_Shipping )
			? $first_shipping->get_name()
			: '';
	}

	/**
	 * Date of the order: the time the plugin stored when the order was placed, otherwise the creation date, otherwise the
	 * modification date of the order (read through the WooCommerce API, so it works in both order storages).
	 *
	 * @param WC_Order $order Order.
	 * @return string|null
	 */
	private static function get_order_date($order){
		$order_time = $order->get_meta('yespo_order_time');
		if($order_time) return self::get_time_order_created($order_time);

		$date = $order->get_date_created();
		if(!$date) $date = $order->get_date_modified();

		return $date ? $date->format('Y-m-d\TH:i:s.uP') : null;
	}

}