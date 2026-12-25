<?php

namespace Yespo\Integrations\Esputnik;

use Yespo\Integrations\Products\Yespo_Translations;

class Yespo_Contact_Mapping
{
	public static function woo_to_yes($user_data){
		return self::data_woo_to_yes(self::user_transformation_to_array($user_data));
	}

	public static function clean_user_phone_data($email){
		return self::remove_phone_number_array($email);
	}

	private static function data_woo_to_yes($user)
	{
		$address = !empty($user['address_1']) ? $user['address_1'] : (!empty($user['address_2']) ? $user['address_2'] : ' ');
		$region = ($user['state']) ?? $user['country'] ?? ' ';

		$data['channels'][] = [
			'value' => sanitize_email($user['email']),
			'type' => 'email'
		];
		if (isset($user['phone']) && !empty($user['phone'])) {
			$phoneNumber = preg_replace("/[^0-9]/", "", $user['phone']);
		} else $phoneNumber = ' ';
		$data['channels'][] = [
			'value' => sanitize_text_field($phoneNumber),
			'type' => 'sms'
		];

		if(isset($user['ID'])) $data['externalCustomerId'] = absint($user['ID']);
		if($user['first_name'] !== null && Yespo_Contact_Validation::name_validation($user['first_name'])) $data['firstName'] = sanitize_text_field($user['first_name']);
		else $data['firstName'] = ' ';

		if($user['last_name'] !== null && Yespo_Contact_Validation::lastname_validation($user['last_name'])) $data['lastName'] = sanitize_text_field($user['last_name']);
		else $data['lastName'] = ' ';

		$data['address'] = [
			'region' => sanitize_text_field($region),
			'town' => sanitize_text_field($user['city']) ?? ' ',
			'address' => sanitize_text_field($address),
			'postcode' => sanitize_text_field($user['postcode']) ?? ' '
		];
		if($user['languageCode']) $data['languageCode'] = sanitize_text_field($user['languageCode']);
		if (!empty($meta_data) && is_array($meta_data)){
			$data['fields'] = self::fields_transformation($meta_data);
		}

		return $data;
	}

	//array users for bulk export
	public static function create_bulk_export_array($users){
		$data = [];
		$contact = new Yespo_Export_Users();

		if($users && count($users) > 0){
			$data['dedupeOn'] = 'externalCustomerId';

			$user_objects = get_users(['include' => $users]);
			$skipped = 0;

			foreach($user_objects as $user){
				if(!self::is_mappable($user)){
					$skipped++;
					continue;
				}
				$user_array = self::user_transformation_to_array($user);
				$data['contacts'][] = self::data_woo_to_yes($user_array);
				$contact->add_entry_queue_items($user->user_email);
			}

			if($skipped > 0) Yespo_Site_State::log_not_sent('bulk contacts', 'WooCommerce is not loaded, contacts with a state left out', $skipped . ' contacts');
			if(empty($data['contacts'])) return [];
		}
		return $data;
	}

	/**
	 * A contact with a billing or shipping state needs WooCommerce (the state name comes from its country list);
	 * without WooCommerce such a contact is not sent. A contact without a state is mapped as usual.
	 */
	public static function is_mappable($user){
		return class_exists('WooCommerce') || !self::has_state($user);
	}

	/**
	 * Ids of the users that cannot be mapped now (empty while WooCommerce is loaded).
	 */
	public static function get_unmappable_user_ids($user_ids){
		$unmappable = [];

		if(class_exists('WooCommerce')) return $unmappable;

		foreach($user_ids as $user_id){
			$user = get_userdata($user_id);
			if($user && self::has_state($user)) $unmappable[] = $user_id;
		}

		return $unmappable;
	}

	/**
	 * Main language of the current site, for contacts and for the product catalog: the one of the translation provider
	 * (Yespo_Translations), otherwise the locale of the site. The locale of the user of the request does not count.
	 *
	 * @return string Language tag: language and, when the locale has one, region ("en-US", "uk").
	 */
	public static function get_site_language(){
		$language = Yespo_Translations::get_provider()->get_default_language();
		$parts = preg_split('/[_-]/', '' === $language ? self::get_site_locale() : $language);
		$tag = strtolower($parts[0]);

		// The rest of a locale may be a variant, which is no region ("de_DE_formal").
		if (isset($parts[1]) && preg_match('/^([A-Za-z]{2}|[0-9]{3})$/', $parts[1])) {
			$tag .= '-' . strtoupper($parts[1]);
		}

		return $tag;
	}

	/**
	 * Locale of the current site. get_locale() keeps the one of the site the request started on, so after a switch of the
	 * site the option of the current one is read.
	 */
	private static function get_site_locale(){
		if (!is_multisite() || !ms_is_switched()) return get_locale();

		$locale = get_option('WPLANG');

		if (false === $locale) $locale = get_site_option('WPLANG');

		return empty($locale) ? 'en_US' : (string) $locale;
	}

	//remove user phone
	private static function remove_phone_number_array($email){
		return [
			'dedupeOn' => 'email',
			'contactFields' => ['sms'],
			'contacts' => [
				[
					'channels' => [
						[
							'type' => 'email',
							'value' => sanitize_email($email)
						]
					]
				]
			]
		];
	}

	//necessary to improve code after getting incoming data
	private static function fields_transformation($fields) {
		return array_map(function($field) {
			return [
				'id' => sanitize_text_field($field['id']),
				'value' => sanitize_text_field($field['value'])
			];
		}, $fields);
	}

	private static function user_transformation_to_array($user){
		return [
			'email' => sanitize_email($user->data->user_email),
			'ID' => absint($user->ID),
			'first_name' => !empty($user->first_name) ? sanitize_text_field($user->first_name) : (!empty($user->billing_first_name) ? sanitize_text_field($user->billing_first_name) : (!empty($user->shipping_first_name) ? sanitize_text_field($user->shipping_first_name) : '')),
			'last_name' => !empty($user->last_name) ? sanitize_text_field($user->last_name) : (!empty($user->billing_last_name) ? sanitize_text_field($user->billing_last_name) : (!empty($user->shipping_last_name) ? sanitize_text_field($user->shipping_last_name) : '')),
			'state' => !empty(self::get_state_name($user->billing_country, $user->billing_state)) ? self::get_state_name($user->billing_country, $user->billing_state) : (!empty(self::get_state_name($user->shipping_country, $user->shipping_state)) ? self::get_state_name($user->shipping_country, $user->shipping_state) : ''),
			'country_id' => !empty($user->billing_country) ? sanitize_text_field($user->billing_country) : (!empty($user->shipping_country) ? sanitize_text_field($user->shipping_country) : ''),
			'city' => !empty($user->billing_city) ? sanitize_text_field($user->billing_city) : (!empty($user->shipping_city) ? sanitize_text_field($user->shipping_city) : ''),
			'address_1' => !empty($user->billing_address_1) ? sanitize_text_field($user->billing_address_1) : (!empty($user->shipping_address_1) ? sanitize_text_field($user->shipping_address_1) : ''),
			'address_2' => !empty($user->billing_address_2) ? sanitize_text_field($user->billing_address_2) : (!empty($user->shipping_address_2) ? sanitize_text_field($user->shipping_address_2) : ''),
			'phone' => !empty($user->billing_phone) ? sanitize_text_field($user->billing_phone) : (!empty($user->shipping_phone) ? sanitize_text_field($user->shipping_phone) : ''),
			'postcode' => !empty($user->billing_postcode) ? sanitize_text_field($user->billing_postcode) : (!empty($user->shipping_postcode) ? sanitize_text_field($user->shipping_postcode) : ''),
			'languageCode' => !empty(substr(get_user_meta($user->ID, 'locale', true), 0, 2)) ? substr(get_user_meta($user->ID, 'locale', true), 0, 2) : self::get_site_language()
		];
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

	private static function has_state($user){
		return (!empty($user->billing_country) && !empty($user->billing_state)) || (!empty($user->shipping_country) && !empty($user->shipping_state));
	}
}