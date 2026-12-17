<?php

namespace Yespo\Integrations\Webpush;

use Yespo\Integrations\Webtracking\Yespo_Logger;
use Yespo\Integrations\Esputnik\Yespo_Api_Client;
use Yespo\Integrations\Webtracking\Yespo_Logging_Remote;
use Yespo\Integrations\Webtracking\Yespo_Site_Url;

class Yespo_Web_Push
{
	const SERVICE_WORKER_NAME = 'push-yespo-sw.js';
	const YESPO_UPLOADS_DIRECTORY = '/yespo-cdp/';
	const METHOD_POST = 'POST';
	const METHOD_GET = 'GET';
	const POST_WEBPUSH_YESPO_URL = 'https://yespo.io/api/v1/site/webpush/domains';
	const GET_WEBPUSH_YESPO_URL = 'https://yespo.io/api/v1/site/webpush/script?domain=';
	const WEBPUSH_OPTION_NAME = 'yespo_webpush_script';
	const WEBPUSH_LABEL_400 = 'yespo_webpush_label_400';
	const WEBPUSH_LABEL_500 = 'yespo_webpush_label_500';
	const WEBPUSH_FORM_500 = 'yespo_webpush_form_500';
	const WEBPUSH_MESSAGE = 'yespo_webpush_message';
	private $options;
	private $cur_time;
	// API key the options were read with: a key saved in the meantime keeps what this object has for the old one out.
	private $started_with_key;


	public function __construct(){
		$this->options = get_option('yespo_options');
		$this->cur_time = current_time('mysql', true);
		$this->started_with_key = (is_array($this->options) && isset($this->options['yespo_api_key'])) ? (string) $this->options['yespo_api_key'] : '';
	}

	/**
	 * Register the site for web push and store its script.
	 *
	 * The answer body is read: HTTP 200 with "errors" is a failure, like a 400 ("web push unavailable": Yespo's message is
	 * stored as is, the stored script is removed, no retry until the key or the site address changes). The origin the
	 * registration was made for is stored after a definitive answer; after a temporary one it gets "pending" so that the
	 * hourly address check tries again, unless the call comes from that check (it keeps the old origin).
	 *
	 * @param bool $from_url_watch The call comes from the hourly address check (the stored script is replaced).
	 * @return int|string|false|null Status code of a failed call, null when the registration went through.
	 */
	public function start($from_url_watch = false){
		//post request
		$response_post = json_decode($this->send_post_data(), true);

		//loging debug
		(new Yespo_Logger())->write_to_file('POST', json_encode($this->get_json()), $response_post['code']);

		$post_result = ['code' => (int) $response_post['code']];

		if ($response_post['code'] < 200 || $response_post['code'] >= 300){
			Yespo_Logging_Remote::add_web_push_domain_error($response_post['message'], $response_post['request_data'], $response_post['response_body'], $response_post['code']);

			if ($this->is_undecided($post_result)) {
				if (!$from_url_watch) $this->store_origin(Yespo_Site_Url::PENDING);
			} else {
				$this->store_origin(Yespo_Site_Url::origin());
				if ((int) $response_post['code'] === 400) $this->mark_unavailable($this->get_errors_message($response_post['response_body'], $response_post['message']));
			}
			return $response_post['code'];
		}

		if (is_array($response_post['response_body']) && !empty($response_post['response_body']['errors'])) {
			Yespo_Logging_Remote::add_web_push_domain_error($this->get_errors_message($response_post['response_body'], $response_post['message']), $response_post['request_data'], $response_post['response_body'], $response_post['code']);
			$this->store_origin(Yespo_Site_Url::origin());
			$this->mark_unavailable($this->get_errors_message($response_post['response_body'], $response_post['message']));
			return 400;
		}
		else Yespo_Logging_Remote::add_web_push_domain_success($response_post['request_data'], $response_post['response_body'], $response_post['code']);

		//get request
		$response_get = json_decode($this->send_get_data(), true);

		//loging debug
		(new Yespo_Logger())->write_to_file('GET', json_encode($this->get_full_site_url()), $response_get['response_body']);

		if (
			!isset($response_get['response_body'])
			|| !is_array($response_get['response_body'])
			|| !isset($response_get['response_body']['script'])
			|| !is_string($response_get['response_body']['script'])
			|| $response_get['response_body']['script'] === ''
		) {
			Yespo_Logging_Remote::get_web_push_script_error($response_get['message'], $response_get['response_body'], $response_get['code']);

			if ($this->is_undecided(['code' => (int) $response_get['code']])) {
				if (!$from_url_watch) $this->store_origin(Yespo_Site_Url::PENDING);
			} else {
				$this->store_origin(Yespo_Site_Url::origin());
			}
			return $response_get['code'];
		}

		$data = $response_get['response_body'];

		if (json_last_error() !== JSON_ERROR_NONE) {
			Yespo_Logging_Remote::get_web_push_script_error($response_get['message'], $response_get['response_body'], $response_get['code']);
			return false;
		}
		if (!is_array($data) || !isset($data['script']) || !isset($data['serviceWorker'])){
			Yespo_Logging_Remote::get_web_push_script_error($response_get['message'], $response_get['response_body'], $response_get['code']);
			Yespo_Logging_Remote::add_web_push_script_html_error($response_get['message']);
			return false;
		}

		Yespo_Logging_Remote::get_web_push_script_success($response_get['response_body'], $response_get['code']);

		$this->add_script_to_options(json_encode($data['script']), $from_url_watch);
		if($this->write_script_to_file($data['serviceWorker'])) Yespo_Logging_Remote::add_swjs_site_root_success($data, $response_get['code']);
		else Yespo_Logging_Remote::add_swjs_site_root_error($response_get['message'], $data, $response_get['code']);

		$this->remove_form_500();
		$this->remove_label_500();

		// A successful registration clears "web push unavailable".
		$this->remove_label_400();
		$this->remove_message();
		$this->store_origin(Yespo_Site_Url::origin());
	}

	public function check_webpush_installation(){
		if($this->check_script_file() && $this->is_script_in_options()) return true;
		return false;
	}

	public function check_script_file()
	{
		$wp_upload_dir = wp_upload_dir();
		if (empty($wp_upload_dir['basedir'])) return false;

		$file_path = $wp_upload_dir['basedir'] . self::YESPO_UPLOADS_DIRECTORY . self::SERVICE_WORKER_NAME;

		if (!file_exists($file_path)) {
			return false;
		}

		$file_content = file_get_contents($file_path);
		if (empty($file_content)) {
			return false;
		}

		return true;
	}

	private function send_post_data(){
		$data = $this->get_json();
		return Yespo_Web_Push_Curl_Request::curl_request(self::POST_WEBPUSH_YESPO_URL, self::METHOD_POST, $data);
	}

	private function send_get_data(){
		$domain = $this->get_full_site_url();
		return Yespo_Web_Push_Curl_Request::curl_request(self::GET_WEBPUSH_YESPO_URL, self::METHOD_GET, $domain);
	}

	private function write_script_to_file($script) {
		$wp_upload_dir = wp_upload_dir();
		if (empty($wp_upload_dir['basedir'])) return false;

		$dir_path = $wp_upload_dir['basedir'] . '/' . self::YESPO_UPLOADS_DIRECTORY;
		$file_path = $dir_path . '/' . self::SERVICE_WORKER_NAME;

		if (!is_dir($dir_path)) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- keeps the folder mode 0755, wp_mkdir_p() would copy the parent's mode
			if (!mkdir($dir_path, 0755, true)) {
				return false;
			}
		}

		if (!wp_is_writable($dir_path)) {
			return false;
		}

		if (file_put_contents($file_path, $script) !== false) {
			return true;
		} else {
			return false;
		}
	}

	public function get_relative_upload_path($subdir = '') {
		$upload_dir = wp_upload_dir();
		$baseurl_path = wp_parse_url($upload_dir['baseurl'], PHP_URL_PATH); // /wp-content/uploads

		if (!empty($subdir)) {
			$baseurl_path = trailingslashit($baseurl_path) . trim($subdir, '/') . '/';
		} else {
			$baseurl_path = trailingslashit($baseurl_path);
		}

		return $baseurl_path;
	}

	public function get_json(){
		$path = $this->get_relative_upload_path(self::YESPO_UPLOADS_DIRECTORY);
		return [
			"domains" => [
				[
					"domain" => $this->get_full_site_url(),
					"serviceWorkerName" => self::SERVICE_WORKER_NAME,
					"serviceWorkerPath" => $path,
					"serviceWorkerScope" => $path
				]
			]
		];

	}

	private function get_full_site_url() {
		// The stored home address, as the stored origin is taken (not home_url(): it follows the scheme of the request).
		return Yespo_Site_Url::address();
	}

	public function get_script_from_options(){
		if($this->is_script_in_options()) {
			return json_decode( $this->options[self::WEBPUSH_OPTION_NAME] );
		}
		return  false;
	}

	public function add_script_to_options($script, $replace = false){
		if($replace || !$this->is_script_in_options()) {
			if (!empty($script)) {
				// The script that is stored already (registered again for the same answer) counts as stored.
				$stored = get_option('yespo_options');
				$unchanged = is_array($stored) && isset($stored[self::WEBPUSH_OPTION_NAME]) && $stored[self::WEBPUSH_OPTION_NAME] === $script;

				$this->options[self::WEBPUSH_OPTION_NAME] = $script;
				$updated = yespo_update_options_key(self::WEBPUSH_OPTION_NAME, $script, $this->started_with_key) || $unchanged;

				if ($updated) {
					Yespo_Logging_Remote::add_web_push_script_html_success();
					return true;
				} else {
					Yespo_Logging_Remote::add_web_push_script_html_error('Update failed');
					return false;
				}
			} else {
				Yespo_Logging_Remote::add_web_push_script_html_error('Empty script');
				return false;
			}
		}
	}

	public function is_script_in_options(){
		if (isset($this->options[self::WEBPUSH_OPTION_NAME])) return true;
		return false;
	}

	/*** 500 error dealing ***/
	public function check_exist_label_500() {
		if(!$this->is_script_in_options()) {

			$label_time = $this->get_label_500();
			$current_timestamp = current_time('timestamp', true);

			if (is_string($label_time) && !$this->get_form_500()) {
				$label_timestamp = strtotime($label_time);

				if ($label_timestamp !== false && $current_timestamp < ($label_timestamp + 300) && !$this->get_form_500()) {

					$response = $this->start();
					(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('web push script', 'inside check_exist_label_500', json_encode($response));

					if ($response > 199 && $response < 300){
						$this->remove_label_400();
						$this->remove_form_500();
						$this->remove_label_500();

						return 200;
					}

				} else if ($label_timestamp !== false && $current_timestamp > ($label_timestamp + 300) && !$this->get_form_500()) {
					(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('web push script', 'inside check_exist_label_500', 'other response than 200');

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
			$this->options[self::WEBPUSH_LABEL_400] = true;
			yespo_update_options_key(self::WEBPUSH_LABEL_400, true, $this->started_with_key);
		}
	}
	public function add_label_500() {
		if(!$this->get_label_500()) {
			$this->options[self::WEBPUSH_LABEL_500] = $this->cur_time;
			yespo_update_options_key(self::WEBPUSH_LABEL_500, $this->cur_time, $this->started_with_key);
		}
	}

	public function add_form_500() {
		if(!$this->get_form_500()) {
			$this->options[self::WEBPUSH_FORM_500] = 1;
			yespo_update_options_key(self::WEBPUSH_FORM_500, 1, $this->started_with_key);
		}
	}

	public function get_label_400(){
		if (isset($this->options[self::WEBPUSH_LABEL_400])) return $this->options[self::WEBPUSH_LABEL_400];
		return false;
	}
	public function get_label_500(){
		if (isset($this->options[self::WEBPUSH_LABEL_500])) return $this->options[self::WEBPUSH_LABEL_500];
		return false;
	}

	public function get_form_500(){
		if (isset($this->options[self::WEBPUSH_FORM_500])) return true;
		return false;
	}

	public function remove_label_400(){
		if (isset($this->options[self::WEBPUSH_LABEL_400])) {
			unset($this->options[self::WEBPUSH_LABEL_400]);
			yespo_remove_options_keys(self::WEBPUSH_LABEL_400, $this->started_with_key);
		}
	}

	public function remove_label_500(){
		if (isset($this->options[self::WEBPUSH_LABEL_500])) {
			unset($this->options[self::WEBPUSH_LABEL_500]);
			yespo_remove_options_keys(self::WEBPUSH_LABEL_500, $this->started_with_key);
		}
	}

	public function remove_form_500(){
		if (isset($this->options[self::WEBPUSH_FORM_500])) {
			unset($this->options[self::WEBPUSH_FORM_500]);
			yespo_remove_options_keys(self::WEBPUSH_FORM_500, $this->started_with_key);
		}
	}

	/**
	 * Web push is "unavailable" for this site: Yespo's message is kept as is, the stored script is removed (it belongs to an
	 * address that is not registered), and no 500-style retry is left.
	 *
	 * @param string $message Message of Yespo.
	 * @return void
	 */
	private function mark_unavailable($message){
		$this->add_label_400();
		$this->options[self::WEBPUSH_MESSAGE] = $message;
		unset($this->options[self::WEBPUSH_OPTION_NAME]);
		yespo_change_options([self::WEBPUSH_MESSAGE => $message], [self::WEBPUSH_OPTION_NAME], $this->started_with_key);
		$this->remove_form_500();
		$this->remove_label_500();
	}

	public function get_message(){
		if (isset($this->options[self::WEBPUSH_MESSAGE])) return $this->options[self::WEBPUSH_MESSAGE];
		return '';
	}

	public function remove_message(){
		if (isset($this->options[self::WEBPUSH_MESSAGE])) {
			unset($this->options[self::WEBPUSH_MESSAGE]);
			yespo_remove_options_keys(self::WEBPUSH_MESSAGE, $this->started_with_key);
		}
	}

	/**
	 * Store the origin (or "pending") the registration was made for; the hourly address check compares it with the site's.
	 *
	 * @param string $value Origin or Yespo_Site_Url::PENDING.
	 * @return void
	 */
	private function store_origin($value){
		if ($value === '') return;
		$this->options[Yespo_Site_Url::WEBPUSH_ORIGIN] = $value;
		yespo_update_options_key(Yespo_Site_Url::WEBPUSH_ORIGIN, $value, $this->started_with_key);
	}

	/**
	 * The answer decides nothing about the registration: no response, 429, 5xx or a rejected key.
	 *
	 * @param array $result Array with "code".
	 * @return bool
	 */
	private function is_undecided($result){
		return Yespo_Api_Client::is_unavailable($result) || Yespo_Api_Client::is_rate_limited($result) || Yespo_Api_Client::is_unauthorized($result);
	}

	/**
	 * Message of the "errors" of an answer as is: errors may be one object or a list of them.
	 *
	 * @param mixed  $body     Decoded body.
	 * @param string $fallback Message when the body has none.
	 * @return string
	 */
	private function get_errors_message($body, $fallback){
		$errors = (is_array($body) && isset($body['errors'])) ? $body['errors'] : [];
		$messages = [];

		if (isset($errors['message']) && is_string($errors['message'])) {
			$messages[] = $errors['message'];
		} elseif (is_array($errors)) {
			foreach ($errors as $error) {
				if (is_array($error) && isset($error['message']) && is_string($error['message'])) $messages[] = $error['message'];
			}
		}

		// A 400 may carry the message at the top level of the body.
		if (empty($messages) && is_array($body) && isset($body['message']) && is_string($body['message'])) $messages[] = $body['message'];

		$message = implode(' ', $messages);
		return $message !== '' ? $message : (string) $fallback;
	}

}
