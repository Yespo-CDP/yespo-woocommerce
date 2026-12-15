<?php

namespace Yespo\Integrations\Webtracking;

use Yespo\Integrations\Esputnik\Yespo_Marks;

class Yespo_User_Event extends Yespo_Web_Tracking_Abstract
{
	public function __construct() {}

	// CustomerData for the browser: a logged-in customer with a valid contact mark of this site, null otherwise.
	public function get_data() {
		$user_id = get_current_user_id();

		if (!$user_id || !Yespo_Marks::is_contact_marked($user_id)) return null;

		$user_info = get_userdata($user_id);
		if (!$user_info) return null;

		return [
			'externalCustomerId' => $user_id,
			'user_email' => (string) $user_info->user_email,
			'user_name' => (string) $user_info->display_name,
			'user_phone' => (string) get_user_meta($user_id, 'billing_phone', true),
		];
	}

	public function generate_user_array($eventName, $user_data){
		return $this->generate_user_info(
			$eventName,
			$user_data,
			$this->get_webId(),
			$this->get_tenantId()
		);
	}

	public function get_tenantId(){
		return (new Yespo_Web_Tracking_Script())->get_tenant_id_from_options();
	}

	// Visitor id: the "sc" cookie the tracker sets in the browser; empty when the visitor has none.
	public function get_webId(){
		if (!isset($_COOKIE['sc']) || !is_string($_COOKIE['sc'])) return null;

		$webId = sanitize_text_field(wp_unslash($_COOKIE['sc']));
		if ($webId === '' || $webId === 'null' || $webId === 'undefined' || strlen($webId) > 128) return null;

		return $webId;
	}

	// json generation
	public function generate_user_info($eventName, $user_data, $webId, $tenantId){
		return array_filter([
			"eventName" => $eventName,
			"siteId" => $tenantId,
			"datetime" => time() * 1000,
			"externalCustomerId" => !empty($user_data['externalCustomerId']) ? $user_data['externalCustomerId'] : null,
			"user_phone" => !empty($user_data['user_phone']) ? $user_data['user_phone'] : null,
			"user_email" => !empty($user_data['user_email']) ? $user_data['user_email'] : null,
			"user_name" => !empty($user_data['user_name']) ? $user_data['user_name'] : null,
			"cookies" => [
				"sc" => $webId
			]
		], function ($value) {
			return !is_null($value) && $value !== '';
		});

	}

}