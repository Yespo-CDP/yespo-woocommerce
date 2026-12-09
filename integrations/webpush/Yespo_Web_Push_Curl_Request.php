<?php

namespace Yespo\Integrations\Webpush;

use Exception;
use Yespo\Integrations\Esputnik\Yespo_Api_Client;

class Yespo_Web_Push_Curl_Request
{
	public static function curl_request($url, $method, $data)
	{
		try {
			if ($method === 'GET') {
				$url = self::prepare_get_url($url, $data);
			}

			// Only a POST with an array is sent with a body (pre-encoded, so an empty array is still sent as "[]").
			$body = ($method === 'POST' && is_array($data)) ? wp_json_encode($data) : null;

			$result = (new Yespo_Api_Client())->request($method, $url, $body, ['timeout' => 60]);

			// Without a response 1.2.2 read an empty code from the WP_Error, so the JSON is returned, not an error string.
			return Yespo_Api_Client::to_legacy_json($result, ['request_data' => $data], false);

			//return self::handle_response($method, $response);
		} catch (Exception $e) {
			return 'Error: ' . $e->getMessage();
		}
	}

	private static function prepare_get_url(string $url, $data): string
	{
		return !empty($data) ? $url . urlencode($data) : $url;
	}

	private static function handle_response(string $method, $response)
	{
		if (is_wp_error($response)) {
			return 'Error: ' . $response->get_error_message();
		}

		return ($method === 'POST')
			? wp_remote_retrieve_response_code($response)
			: wp_remote_retrieve_body($response);
	}
}