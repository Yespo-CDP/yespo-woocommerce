<?php

namespace Yespo\Integrations\Webtracking;

use Exception;
use Yespo\Integrations\Esputnik\Yespo_Api_Client;
use Yespo\Integrations\Esputnik\Yespo_Site_State;

class Yespo_Web_Tracking_Script
{
	const ADD_DOMAIN_URL = "https://yespo.io/api/v1/site/domains";
	const SCRIPT_URL = "https://yespo.io/api/v1/site/script";
	const METHOD_POST = "POST";
	const METHOD_GET = "GET";
	const WEBTRACKING_LABEL_400 = 'yespo_webtracking_label_400';
	const WEBTRACKING_LABEL_500 = 'yespo_webtracking_label_500';
	const WEBTRACKING_FORM_500 = 'yespo_webtracking_form_500';
	const TRACKING_DOMAIN_STATE = 'yespo_tracking_domain_state';
	const HELD_DOMAIN = 'yespo_held_domain';
	private $options;
	private $cur_time;
	// API key the options were read with: a key saved in the meantime keeps what this object has for the old one out.
	private $started_with_key;

	public function __construct(){
		$this->options = get_option('yespo_options');
		$this->cur_time = current_time('mysql', true);
		$this->started_with_key = (is_array($this->options) && isset($this->options['yespo_api_key'])) ? (string) $this->options['yespo_api_key'] : '';
	}

	public function check_script_code_cron(){
		if(!$this->is_script_in_options()){
			$this->make_tracking_script();
		}
	}
	public function get_script_from_options(){
		if($this->is_script_in_options()) {
			return json_decode( $this->options['yespo_tracking_script'] );
		}

	}

	public function get_tenant_id_from_options(){
		if($this->is_tenant_in_options()) {
			return $this->options['yespo_tenant_id'];
		}

	}

	public function make_tracking_script(){
		if(!$this->is_script_in_options()){
			$response = $this->add_script_to_options();
			$this->add_tenant_id_to_options();

			if($response === 400 || $response === 404 || $response === 500) return $response;
			else {
				$this->remove_form_500();
				$this->remove_label_500();
				return true;
			}
		}
		return false;
	}

	public function add_script_to_options(){
		if(!$this->is_script_in_options()) {
			$script = json_decode($this->get_tracking_script(), true);
			if($script['code'] === 400 || $script['code'] === 404 || $script['code'] === 500) {
				Yespo_Logging_Remote::get_site_script_error($script['message'], $script['response_body'], $script['code']);
				
				return $script['code'];
			}

			if ($script && !empty($script['response_body'])) {
				Yespo_Logging_Remote::get_site_script_success($script['response_body'], $script['code']);
				$this->options['yespo_tracking_script'] = wp_json_encode($script['response_body']);

				// Перевіряємо результат update_option
				if (yespo_update_options_key('yespo_tracking_script', $this->options['yespo_tracking_script'], $this->started_with_key)) {
					Yespo_Logging_Remote::add_site_script_html_success();
					return true;
				} else {
					Yespo_Logging_Remote::add_site_script_html_error($script['message']);
					return false;
				}
			}

		}
		return false;
	}

	public function add_tenant_id_to_options(){
		if (!$this->is_tenant_in_options()) $this->register_domain();
	}

	/**
	 * Register the host of the site (the stored home address) as the tracking domain and store what Yespo answers: the siteId (replaced), or
	 * the state "tracking domain not registered" after a definitive failure (400 and other 4xx except 401 and 429, or a 2xx
	 * without siteId). A 401 puts the site idle and changes nothing else; a temporary error (no
	 * response, 429, 5xx) changes nothing but the stored host: it gets "pending" unless the call comes from the hourly
	 * address check (that one keeps the old host, so the next run tries again). After a 2xx the domain Yespo holds is read.
	 *
	 * @param bool $from_url_watch The call comes from the hourly address check.
	 * @return void
	 */
	public function register_domain($from_url_watch = false){
		$host = Yespo_Site_Url::host();
		if ($host === '' || empty($this->options['yespo_api_key'])) return;

		$data = ['domain' => $host];
		$result = $this->domain_request(self::METHOD_POST, $data);

		if (Yespo_Api_Client::is_unauthorized($result)) return;

		$code = (int) $result['code'];
		$body = $result['body'];
		$message = $this->get_error_message($result);

		if (Yespo_Api_Client::is_unavailable($result) || Yespo_Api_Client::is_rate_limited($result)) {
			Yespo_Logging_Remote::add_site_domain_error($message, $data, $body, $code);
			if (!$from_url_watch) yespo_update_options_key(Yespo_Site_Url::TRACKING_HOST, Yespo_Site_Url::PENDING, $this->started_with_key);
			return;
		}

		$set = [Yespo_Site_Url::TRACKING_HOST => $host];
		$remove = [];
		$site_id = (is_array($body) && !empty($body['siteId']) && is_scalar($body['siteId'])) ? sanitize_text_field((string) $body['siteId']) : '';

		if ($code >= 200 && $code < 300 && $site_id !== '') {
			(new Yespo_Logger())->write_to_file('Response post curl', $site_id, 'got tenantId');
			Yespo_Logging_Remote::add_site_domain_success($data, $body, $code);

			$set['yespo_tenant_id'] = $site_id;
			$remove[] = self::TRACKING_DOMAIN_STATE;
		} else {
			// A 2xx without siteId is a failure too; a stored siteId is left as it is.
			$set[self::TRACKING_DOMAIN_STATE] = [
				'code' => $code,
				'message' => ($code >= 200 && $code < 300) ? 'Missing or invalid siteId' : $message,
				'time' => time(),
			];
			(new Yespo_Logger())->write_to_file('Response post curl', 'Missing or invalid siteId', 'error');
			Yespo_Logging_Remote::add_site_domain_error(($code >= 200 && $code < 300) ? 'Missing or invalid siteId' : $message, $data, $body, $code);
		}

		yespo_change_options($set, $remove, $this->started_with_key);
		foreach ($set as $key => $value) $this->options[$key] = $value;
		foreach ($remove as $key) unset($this->options[$key]);

		if ($code >= 200 && $code < 300) $this->refresh_held_domain();
	}

	/**
	 * Read the domain Yespo holds (GET /v1/site/domains: one object {domain, siteId}, an array of such objects is tolerated)
	 * and store it for the status line; a failed or unreadable answer keeps the old value.
	 *
	 * @return void
	 */
	private function refresh_held_domain(){
		$result = $this->domain_request(self::METHOD_GET);
		$code = (int) $result['code'];
		if ($code < 200 || $code >= 300 || !is_array($result['body'])) return;

		$entry = $result['body'];
		if (!isset($entry['domain']) && isset($entry[0]) && is_array($entry[0])) $entry = $entry[0];
		if (!isset($entry['domain']) || !is_string($entry['domain'])) return;

		$domain = sanitize_text_field($entry['domain']);
		if ($domain === '') return;

		$this->options[self::HELD_DOMAIN] = $domain;
		yespo_update_options_key(self::HELD_DOMAIN, $domain, $this->started_with_key);
	}

	/**
	 * Request to /v1/site/domains with the stored key; a 401 puts the site idle.
	 *
	 * @param string     $method GET or POST.
	 * @param array|bool $data   Body of a POST.
	 * @return array Result of Yespo_Api_Client::request().
	 */
	private function domain_request($method, $data = false){
		$headers = [];
		// The domain list is read with Accept */* (the API answers 406 to application/json on the script request).
		if ($method === self::METHOD_GET) $headers = ['Accept' => '*/*', 'Content-Type' => null];

		$result = (new Yespo_Api_Client())->request(
			$method,
			self::ADD_DOMAIN_URL,
			$data,
			[
				'timeout' => 30,
				'headers' => $headers,
			]
		);

		Yespo_Site_State::set_unauthorized_from($result);

		return $result;
	}

	private function get_error_message($result){
		if (is_array($result['body']) && isset($result['body']['errors']['message']) && is_string($result['body']['errors']['message'])) {
			return $result['body']['errors']['message'];
		}
		// A 400 may carry the message at the top level of the body.
		if (is_array($result['body']) && isset($result['body']['message']) && is_string($result['body']['message']) && $result['body']['message'] !== '') {
			return $result['body']['message'];
		}
		return (int) $result['code'] === 0 ? (string) $result['error'] : $result['code'] . ' ERROR';
	}

	public function is_script_in_options(){
		if (isset($this->options['yespo_tracking_script'])) return true;
		return false;
	}

	public function is_tenant_in_options(){
		if (isset($this->options['yespo_tenant_id'])) return true;
		return false;
	}

	private function get_tracking_script(){
		return $this->make_curl_request(
			self::SCRIPT_URL,
			self::METHOD_GET,
			$this->options
		);
	}

	private function make_curl_request(
		$url,
		$custom_request,
		$auth_data,
		$data = false
	){
		try {
			if (!empty($auth_data['yespo_api_key'])) {

				$headers = [];

				if ($custom_request === 'GET') {
					$headers = [
						'Accept' => 'text/plain',
						'Content-Type' => null,
					];
				}

				$result = (new Yespo_Api_Client())->request(
					$custom_request,
					$url,
					$data,
					[
						'timeout' => 30,
						'headers' => $headers,
					]
				);

				// A rejected key puts the site idle.
				Yespo_Site_State::set_unauthorized_from($result);

				return Yespo_Api_Client::to_legacy_json($result, ['request_data' => $data]);
			}

		} catch (Exception $e) {
			return 'Error: ' . $e->getMessage();
		}
	}


	/*** 500 error dealing ***/
	public function check_exist_label_500() {
		if(!$this->is_script_in_options()) {

			$label_time = $this->get_label_500();
			$current_timestamp = current_time('timestamp', true);

			if (is_string($label_time) && !$this->get_form_500()) {
				$label_timestamp = strtotime($label_time);

				if ($label_timestamp !== false && $current_timestamp < ($label_timestamp + 300) && !$this->get_form_500()) {

					$response = $this->make_tracking_script();
					(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('web tracking script', 'inside check_exist_label_500', json_encode($response));

					if ($response > 199 && $response < 300){
						$this->remove_label_400();
						$this->remove_form_500();
						$this->remove_label_500();

						return 200;
					}

				} else if ($label_timestamp !== false && $current_timestamp > ($label_timestamp + 300) && !$this->get_form_500()) {
					(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('web tracking script', 'inside check_exist_label_500', 'other response than 200');

					$this->remove_label_500();
					$this->add_form_500();

					return false;
				}

				return 500;
			}
			return false;
		}
	}

	public function add_label_400() {
		if(!$this->get_label_400()) {
			$this->options[self::WEBTRACKING_LABEL_400] = true;
			yespo_update_options_key(self::WEBTRACKING_LABEL_400, true, $this->started_with_key);
		}
	}
	public function add_label_500() {
		if(!$this->get_label_500()) {
			$this->options[self::WEBTRACKING_LABEL_500] = $this->cur_time;
			yespo_update_options_key(self::WEBTRACKING_LABEL_500, $this->cur_time, $this->started_with_key);
		}
	}

	public function add_form_500() {
		if(!$this->get_form_500()) {
			$this->options[self::WEBTRACKING_FORM_500] = 1;
			yespo_update_options_key(self::WEBTRACKING_FORM_500, 1, $this->started_with_key);
		}
	}

	public function get_label_400(){
		if (isset($this->options[self::WEBTRACKING_LABEL_400])) return $this->options[self::WEBTRACKING_LABEL_400];
		return false;
	}
	public function get_label_500(){
		if (isset($this->options[self::WEBTRACKING_LABEL_500])) return $this->options[self::WEBTRACKING_LABEL_500];
		return false;
	}

	public function get_form_500(){
		if (isset($this->options[self::WEBTRACKING_FORM_500])) return true;
		return false;
	}

	public function remove_label_400(){
		if (isset($this->options[self::WEBTRACKING_LABEL_400])) {
			unset($this->options[self::WEBTRACKING_LABEL_400]);
			yespo_remove_options_keys(self::WEBTRACKING_LABEL_400, $this->started_with_key);
		}
	}

	public function remove_label_500(){
		if (isset($this->options[self::WEBTRACKING_LABEL_500])) {
			unset($this->options[self::WEBTRACKING_LABEL_500]);
			yespo_remove_options_keys(self::WEBTRACKING_LABEL_500, $this->started_with_key);
		}
	}

	public function remove_form_500(){
		if (isset($this->options[self::WEBTRACKING_FORM_500])) {
			unset($this->options[self::WEBTRACKING_FORM_500]);
			yespo_remove_options_keys(self::WEBTRACKING_FORM_500, $this->started_with_key);
		}
	}


}