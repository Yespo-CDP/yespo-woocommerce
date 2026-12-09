<?php

namespace Yespo\Integrations\Esputnik;

class Yespo_Account
{
	const YESPO_REMOTE_ESPUTNIK_URL = "https://yespo.io/api/v1/account/info";

	public function send_keys($api_key) {
		// Adapter: the AJAX callers keep the 1.2.2 JSON string shape (removed when the key form is rewritten).
		$result = (new Yespo_Api_Client())->request(
			'GET',
			self::YESPO_REMOTE_ESPUTNIK_URL,
			null,
			[
				'options' => ['yespo_api_key' => $api_key],
				'timeout' => 30,
				'headers' => ['Content-Type' => null],
			]
		);

		return Yespo_Api_Client::to_legacy_json($result);
	}

	public function get_profile_name(){
		$result = (new Yespo_Api_Client())->request(
			'GET',
			self::YESPO_REMOTE_ESPUTNIK_URL,
			null,
			[
				'json_log'   => true,
				'remote_log' => true,
			]
		);

		return Yespo_Api_Client::to_legacy_response($result, 'GET');
	}

	public function add_entry_auth_log($api_key, $response){
		global $wpdb;

		$table_yespo_auth = esc_sql($wpdb->prefix . 'yespo_auth_log');
		$raw_key = sanitize_text_field($api_key);
		$api_key = str_repeat( '*', max( 0, strlen( $raw_key ) - 4 ) ) . substr( $raw_key, -4 );
		$response = sanitize_text_field($response);
		$time = gmdate('Y-m-d H:i:s');

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query(
			$wpdb->prepare(
			"INSERT INTO %i (api_key, response, time) 
                VALUES (%s, %s, %s)",
				$table_yespo_auth,
				$api_key,
				$response,
				$time
			)
		);

	}

	/*** set orgId value ***/
	public function set_orgId() {

		$options = get_option('yespo_options', array());

		if (!isset($options['yespo_orgId']) && isset($options['yespo_api_key'])) {
			$response = $this->get_profile_name();

			if (!empty($response)) {
				$objResponse = json_decode($response);

				if (json_last_error() === JSON_ERROR_NONE && is_object($objResponse)) {

					if (isset($objResponse->orgId)) {
						$orgId = sanitize_text_field($objResponse->orgId);

						if (!empty($orgId)) {
							$options['yespo_orgId'] = $orgId;

							if (update_option('yespo_options', $options)) {
								return true;
							}
						}
					}

				}
			}
		}
		return false;
	}



}