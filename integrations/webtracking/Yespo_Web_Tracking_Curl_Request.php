<?php

namespace Yespo\Integrations\Webtracking;

use Exception;
use Yespo\Integrations\Esputnik\Yespo_Site_State;

class Yespo_Web_Tracking_Curl_Request
{
	private static string $url;
	private static string $custom_request;

	private static function init()
	{
		if (!isset(self::$url)) {
			self::$url = 'https://tracker.yespo.io/api/v2';
			self::$custom_request = "POST";
		}
	}

	public static function curl_request($tracking_data = '')
	{
		self::init();

		// The key belongs to the current site: it is read at every call, never kept between calls.
		$options = get_option('yespo_options');
		$api_key = (is_array($options) && isset($options['yespo_api_key'])) ? $options['yespo_api_key'] : '';

		try {
			$args = [
				'method'  => self::$custom_request,
				'timeout' => 60,
				'headers' => [
					'Accept'        => 'application/json; charset=UTF-8',
					'Authorization' => 'Basic ' . base64_encode(':' . $api_key),
					'Content-Type'  => 'application/json',
				],
				'body'    => !empty($tracking_data) ? wp_json_encode($tracking_data) : '',
			];

			$response = wp_remote_request(self::$url, $args);

			if (is_wp_error($response)) {
				return 'Error: ' . $response->get_error_message();
			}

			$code = wp_remote_retrieve_response_code($response);
			$body = wp_remote_retrieve_body($response);

			// The request is made with the key of the site: a rejected key puts the site idle.
			Yespo_Site_State::set_unauthorized_from(['code' => (int) $code]);

			$decoded_body = json_decode($body, true);

			$message = '';
			if (isset($decoded_body['errors']['message'])) {
				$message = $decoded_body['errors']['message'];
			} else if ($code < 200 || $code >= 300){
				$message = $code . ' ERROR';
			}

			if ($code < 200 || $code > 299) Yespo_Logging_Remote::web_tracking_sync_error($message);

			return wp_json_encode([
				'request_data' => $tracking_data,
				'message' => $message,
				'response_body' => $decoded_body ?: $body,
				'code' => $code,
			], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

		} catch (Exception $e) {
			return 'Error: ' . $e->getMessage();
		}
	}
}