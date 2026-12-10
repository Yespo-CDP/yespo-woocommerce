<?php
/*** class sending and updating data in Esputnik service ***/

namespace Yespo\Integrations\Esputnik;

class Yespo_Contact
{
	private $period_selection_since = 7200;
	private $period_selection_up = 600;
	private $period_selection = 300;
	private $table_log_users;
	private $table_users;
	const REMOTE_CONTACT_ESPUTNIK_URL = "https://yespo.io/api/v1/contact";
	const REMOTE_CONTACTS_ESPUTNIK_URL = "https://yespo.io/api/v1/contacts";
	const GET_EXPORT_BULK_ESPUTNIK_URL = "https://yespo.io/api/v1/importstatus/";
	const CUSTOM_REQUEST = "POST";
	const CUSTOM_REQUEST_DELETE = "DELETE";
	const CUSTOM_REQUEST_GET = "GET";
	const USER_META_KEY = 'yespo_contact_id';
	// Result of export_bulk_users() when Yespo did not take the batch for a temporary reason (the account waits).
	const RESULT_TEMPORARY = 'temporary';
	private $wpdb;
	private $table_yespo_removed;
	private $blog_id;

	public function __construct(){
		global $wpdb;
		$this->wpdb = $wpdb;
		$this->blog_id = get_current_blog_id();
		$this->table_log_users = $this->wpdb->prefix . 'yespo_contact_log';
		$this->table_users = $this->wpdb->prefix . 'users';
		$this->table_yespo_removed = $this->wpdb->prefix . 'yespo_removed_users';
	}

	public function update_on_yespo($user){
		if (!Yespo_Contact_Mapping::is_mappable($user)) {
			Yespo_Site_State::log_not_sent('contact update', 'WooCommerce is not loaded, the contact has a state', 'user ' . $user->ID);
			return esc_html__( 'The contact cannot be mapped without WooCommerce', 'yespo-cdp' );
		}

		return $this->process_on_yespo(Yespo_Contact_Mapping::woo_to_yes($user), 'update', $user->ID);
	}

	public function update_woo_profile_yespo($request, $user){
		return $this->process_on_yespo(Yespo_Contact_Mapping::update_woo_to_yes($request, $user->ID), 'update', $user->ID);
	}

	//method export bulk
	public function export_bulk_users($data, $offset = 1){
		if(!empty($data)){

			$response = $this->process_on_yespo($data, 'bulk', null, null, false, $offset);
			if($response === self::RESULT_TEMPORARY) return $response;
			if($response === 0) {
				(new Yespo_Export_Users())->error_export_users('555');
				return 'blocked';
			}
			else if($response == 400 || $response == 429 || $response == 500) return $response;

			if($response) $response = json_decode($response, true);

			if(isset($response["asyncSessionId"])){
				(new Yespo_Export_Users())->add_entry_yespo_queue($response["asyncSessionId"]);

				return $response["asyncSessionId"];
			} else if(isset($response["status"]) && intval($response["status"]) === 401){
				(new Yespo_Export_Users())->error_export_users($response["status"]);
			}
		}
	}

	public function remove_user_phone_on_yespo($email){
		if (is_email($email)) {
			return $this->process_on_yespo(Yespo_Contact_Mapping::clean_user_phone_data($email), 'clean');
		}
	}

	public function delete_from_yespo($user_id, $relocate = false){
		if (!empty(get_option('yespo_options')) && !empty($user_id)) {
			return $this->process_on_yespo(null, 'delete', null, $user_id, $relocate);
		}
	}

	public function remove_user_after_erase(){
		$users = $this->get_latest_users_activity();
		if(count($users) > 0){
			foreach ($users as $user_id){
				if(get_user_by( 'ID', $user_id )) {
					$this->delete_from_yespo($user_id);
				}
			}
		}
	}

	private function process_on_yespo($data, $operation, $wc_id = null, $yespo_id = null, $relocate = false, $offset = 0) {
		// An object built on one site never sends from another one (and so never to the wrong account).
		if (!Yespo_Site_State::is_built_on_current_site($this->blog_id, 'contact ' . $operation)) {
			return esc_html__( 'The site does not send data to Yespo', 'yespo-cdp' );
		}

		// Backstop: an entry point that did not check the site state sends nothing either.
		if (!Yespo_Site_State::gate('contact ' . $operation)) {
			return esc_html__( 'The site does not send data to Yespo', 'yespo-cdp' );
		}

		if (empty(get_option('yespo_options'))) {
			return esc_html__( 'Empty user authorization data', 'yespo-cdp' );
		}

		$url = self::REMOTE_CONTACT_ESPUTNIK_URL;
		$request = self::CUSTOM_REQUEST;
		if($operation === 'delete') {
			if ($relocate) $erase = '&erase=false';
			else $erase = '&erase=true';
			$url = self::REMOTE_CONTACT_ESPUTNIK_URL . '?externalCustomerId=' . $yespo_id . $erase;

			$response = $this->send_request($url, self::CUSTOM_REQUEST_DELETE, $data, null, 1000000);
			(new \Yespo\Integrations\Esputnik\Yespo_Logging_Data())->update_contact_log($yespo_id, $operation, $response);
		} else if($operation === 'add_meta_key'){
			return $this->send_request($data, self::CUSTOM_REQUEST_GET);
		} else if($operation === 'bulk'){
			// Backstop: a bulk send that did not check the pause (the activation catch-up) sends nothing while the account waits.
			if ((new Yespo_Send_Queue())->is_waiting()) return self::RESULT_TEMPORARY;

			// An export batch writes a temporary error to the remote log itself (nobody waits for it).
			$result = $this->request_result(self::REMOTE_CONTACTS_ESPUTNIK_URL, $request, $data, 'users', $offset, null, true);
			if (Yespo_Send_Queue::is_temporary($result)) return self::RESULT_TEMPORARY;
			return Yespo_Api_Client::to_legacy_response($result, $request, 'users');
		} else {
			if ($operation === 'update' && $wc_id !== null) return $this->update_on_yespo_runtime($data, $wc_id);
			if ($operation === 'clean') $url = self::REMOTE_CONTACTS_ESPUTNIK_URL;

			$response = $this->send_request($url, $request, $data, null, 1000000);

			$responseArray = json_decode($response, true);

			if (isset($responseArray['id'])) {
				if ($operation !== 'delete') {
					if ($wc_id !== null) {
						$this->add_esputnik_id_to_userprofile($wc_id, $responseArray['id']);
						$log_operation = ($operation === 'create') ? 'create' : (($operation === 'guest') ? 'guest' : (($operation === 'subscription') ? 'subscription' : 'update'));
						(new Yespo_Logging_Data())->create((string)$wc_id, $log_operation); //add entry to logfile
						return true;
					}
				}
				return true;
			} else if ($response == 400){

			}
		}
		return esc_html__( 'Other user authorization operation', 'yespo-cdp' );
	}

	public function get_meta_key(){
		return self::USER_META_KEY;
	}

	public function add_esputnik_id_to_userprofile($user_id, $external_id){
		if (empty(get_user_meta($user_id, self::USER_META_KEY, true))) update_user_meta($user_id, self::USER_META_KEY, $external_id);
		else add_user_meta($user_id, self::USER_META_KEY, $external_id, true);
	}

	public function add_bulk_esputnik_id_to_userprofile($usersForExport, $meta_value) {
		global $wpdb;

		$usermeta_table = esc_sql($wpdb->usermeta);
		$values = [];
		$placeholders = [];

		foreach ($usersForExport as $user_id) {
			$placeholders[] = "(%d, %s, %s)";
			$values[] = $user_id;
			$values[] = self::USER_META_KEY;
			$values[] = $meta_value;
		}

		if (!empty($values)) {
			$placeholders_string = implode(", ", $placeholders);

			$sql = "
				INSERT INTO {$usermeta_table} (user_id, meta_key, meta_value) 
				VALUES {$placeholders_string}
				ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)
			";

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$prepared_sql = $wpdb->prepare($sql, ...$values);

			// phpcs:ignore WordPress.DB
			return $wpdb->query($prepared_sql);
		}
	}

	private function get_latest_users_activity(){
		$results = $this->get_users_from_log();
		$users = [];
		if(count($results) > 0){
			foreach($results as $item){
				$users[] = $item->user_id;
			}
		}
		return array_unique($users);
	}

	private function get_users_from_log() {
		global $wpdb;
		$table_name = esc_sql($this->table_log_users);
		$log_date_start = gmdate('Y-m-d H:i:s', time() - $this->period_selection_since);
		$log_date_end = gmdate('Y-m-d H:i:s', time() - $this->period_selection_up);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE action = %s AND log_date BETWEEN %s AND %s AND yespo <> %d",
				$table_name,
				'delete',
				$log_date_start,
				$log_date_end,
				200
			)
		);
	}

	public function add_entry_removed_user($email){
		global $wpdb;
		$time = current_time('mysql');
		$table_yespo_removed = esc_sql($this->table_yespo_removed);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (email, time) VALUES (%s, %s)",
				$table_yespo_removed,
				$email,
				$time
			)
		);
	}

	/**
	 * One retry of a contact update by the send queue, inside the account's site: the payload is built from the contact as
	 * it is now.
	 *
	 * @param int $user_id User id.
	 * @return array status (an outcome constant of Yespo_Send_Queue).
	 */
	public function retry_on_yespo($user_id){
		if (!Yespo_Site_State::is_built_on_current_site($this->blog_id, 'contact retry') || !Yespo_Site_State::gate('contact retry')) {
			return ['status' => Yespo_Send_Queue::REFUSED];
		}

		if (empty(get_option('yespo_options'))) return ['status' => Yespo_Send_Queue::REFUSED];

		$user = get_userdata($user_id);
		if (!$user) return ['status' => Yespo_Send_Queue::MISSING];

		if (!Yespo_Contact_Mapping::is_mappable($user)) {
			Yespo_Site_State::log_not_sent('contact retry', 'WooCommerce is not loaded, the contact has a state', 'user ' . $user_id);
			return ['status' => Yespo_Send_Queue::REFUSED];
		}

		return $this->send_update(Yespo_Contact_Mapping::woo_to_yes($user), $user_id, true);
	}

	/**
	 * Request through the Yespo API client; returns what Yespo_Curl_Request::curl_request() returned in 1.2.2.
	 */
	private function send_request($url, $method, $data = '', $type = '', $offset = 0) {
		// A temporary error is remote-logged here only outside the request of a customer (cron, WP-CLI); there is no job to log it.
		return Yespo_Api_Client::to_legacy_response($this->request_result($url, $method, $data, $type, $offset, null, $this->is_background_request()), $method, $type);
	}

	/**
	 * Runtime update of a contact (profile save): the first attempt in the request with a short timeout, a temporary failure
	 * (or an outage that is going on) queues a retry job.
	 */
	private function update_on_yespo_runtime($data, $user_id){
		$queue = new Yespo_Send_Queue();

		// During an outage the customer does not wait for the timeout.
		if ($queue->should_queue_at_once()) {
			return $this->queue_runtime_update($queue, $user_id);
		}

		$outcome = $this->send_update($data, $user_id, false);

		if ($outcome['status'] === Yespo_Send_Queue::SENT) return true;

		if ($outcome['status'] === Yespo_Send_Queue::TEMPORARY) {
			return $this->queue_runtime_update($queue, $user_id);
		}

		return esc_html__( 'Other user authorization operation', 'yespo-cdp' );
	}

	/**
	 * @return string Message: the contact is queued for a retry, or not sent when no retry can be queued.
	 */
	private function queue_runtime_update($queue, $user_id){
		if ($queue->queue_item(Yespo_Send_Queue::TYPE_CONTACT, $user_id)) {
			return esc_html__( 'Yespo is not available, the contact is queued', 'yespo-cdp' );
		}

		return esc_html__( 'Yespo is not available, the contact is not sent', 'yespo-cdp' );
	}

	/**
	 * One send of a contact update (POST /v1/contact).
	 *
	 * @param array $data      Contact.
	 * @param int   $user_id   User id.
	 * @param bool  $from_job  Called by a retry job: a temporary error is written to the remote log at once.
	 * @return array status (an outcome constant of Yespo_Send_Queue).
	 */
	private function send_update($data, $user_id, $from_job){
		$result = $this->request_result(self::REMOTE_CONTACT_ESPUTNIK_URL, self::CUSTOM_REQUEST, $data, '', 1000000, Yespo_Send_Queue::REQUEST_TIMEOUT, $from_job, !$from_job);
		$status = Yespo_Send_Queue::classify($result, true);

		if ($status === Yespo_Send_Queue::SENT && is_array($result['body']) && isset($result['body']['id'])) {
			$this->add_esputnik_id_to_userprofile($user_id, $result['body']['id']);
			(new Yespo_Logging_Data())->create((string)$user_id, 'update'); //add entry to logfile
		}

		return ['status' => $status];
	}

	/**
	 * Request through the Yespo API client with the bookkeeping of the send queue (pause of the account, remote log).
	 *
	 * @param int|float|null $timeout       Seconds, null for the client's default.
	 * @param bool           $log_temporary Write a temporary error to the remote log now (a job or an export batch).
	 * @param bool           $keep_failure  A job is queued for a temporary error: keep the failure for the job's log.
	 * @return array Result of Yespo_Api_Client::request().
	 */
	private function request_result($url, $method, $data, $type, $offset, $timeout, $log_temporary, $keep_failure = false) {
		$args = [
			'json_log'   => true,
			'remote_log' => false,
			'log_type'   => $type,
			'offset'     => $offset,
		];
		if ($timeout !== null) $args['timeout'] = $timeout;

		$result = (new Yespo_Api_Client())->request($method, $url, $data, $args);
		(new Yespo_Send_Queue())->after_request($result, (string) $type, $offset, $log_temporary, $keep_failure);

		return $result;
	}

	/**
	 * @return bool The call is made by cron or WP-CLI, not while a customer waits for the response.
	 */
	private function is_background_request() {
		return wp_doing_cron() || (defined('WP_CLI') && WP_CLI);
	}
}