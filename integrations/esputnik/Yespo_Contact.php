<?php
/*** class sending and updating data in Esputnik service ***/

namespace Yespo\Integrations\Esputnik;

class Yespo_Contact
{
	private $table_users;
	const REMOTE_CONTACT_ESPUTNIK_URL = "https://yespo.io/api/v1/contact";
	const REMOTE_CONTACTS_ESPUTNIK_URL = "https://yespo.io/api/v1/contacts";
	const GET_EXPORT_BULK_ESPUTNIK_URL = "https://yespo.io/api/v1/importstatus/";
	const CUSTOM_REQUEST = "POST";
	const CUSTOM_REQUEST_DELETE = "DELETE";
	const CUSTOM_REQUEST_GET = "GET";
	// Result of export_bulk_users() when Yespo did not take the batch for a temporary reason (the account waits).
	const RESULT_TEMPORARY = 'temporary';
	// Result of export_bulk_users() when Yespo rejected the key of the site (401).
	const RESULT_UNAUTHORIZED = 'unauthorized';
	// Result of export_bulk_users() when Yespo took the batch (200 with an asyncSessionId); the contacts it accepted are marked.
	const RESULT_SENT = 'sent';
	// Result of export_bulk_users() when the batch was answered but not taken (400, other non-success answers, 200 without an
	// asyncSessionId, marks not written): nothing is marked.
	const RESULT_DATA = 'data';
	// Result of export_bulk_users() when nothing was sent (the site cannot send, no contacts to send).
	const RESULT_REFUSED = 'refused';
	// Actions of the pending deletes in yespo_contact_log: DELETE erase=false (restorable) and DELETE erase=true (GDPR erasure).
	const DELETE_ACTION = 'delete';
	const ERASE_ACTION = 'erase';
	// Pending deletes (yespo = 0) sent by one run of the export cron.
	const PENDING_DELETE_BATCH = 100;
	// Seconds kept free before the time limit of the cron run, besides the timeout of one request.
	const PENDING_DELETE_MARGIN = 5;
	// Days a row with a final answer stays in yespo_contact_log.
	const FINAL_DELETE_DAYS = 30;
	private $wpdb;
	private $table_yespo_removed;
	private $blog_id;

	public function __construct(){
		global $wpdb;
		$this->wpdb = $wpdb;
		$this->blog_id = get_current_blog_id();
		$this->table_users = $this->wpdb->prefix . 'users';
		$this->table_yespo_removed = $this->wpdb->prefix . 'yespo_removed_users';
	}

	/**
	 * One batch of the initial export (POST /v1/contacts). After a 200 with an asyncSessionId the contacts of the batch are
	 * marked as sent, except those that Yespo lists in failedContacts; the "change not sent" flags are cleared only for the
	 * marked ones. The status of the import (importstatus) is not read, the session id is kept in the export queue table.
	 *
	 * @param array $data   Request body.
	 * @param int   $offset Id of the last customer of the batch (for the logs).
	 * @return array result: an outcome constant of this class; session: asyncSessionId of a taken batch; marked: contacts marked.
	 */
	public function export_bulk_users($data, $offset = 1){
		$batch = ['result' => self::RESULT_REFUSED, 'session' => '', 'marked' => 0];

		if(empty($data['contacts'])) return $batch;

		$ids = array_values(array_unique(array_map('intval', array_column($data['contacts'], 'externalCustomerId'))));
		$pending_flags = Yespo_Change_Flags::read(Yespo_Send_Queue::TYPE_CONTACT, $ids);

		$response = $this->process_on_yespo($data, 'bulk', null, null, false, $offset);

		if($response === self::RESULT_TEMPORARY || $response === self::RESULT_UNAUTHORIZED){
			$batch['result'] = $response;
			return $batch;
		}

		// A refusal of the site (it cannot send) comes as a message: nothing was sent.
		if(!is_array($response)) return $batch;

		$taken = Yespo_Send_Queue::classify($response) === Yespo_Send_Queue::SENT;
		$session = ($taken && isset($response['body']) && is_array($response['body']) && !empty($response['body']['asyncSessionId'])) ? sanitize_text_field((string) $response['body']['asyncSessionId']) : '';

		if($session === ''){
			$batch['result'] = self::RESULT_DATA;
			if($taken) Yespo_Site_State::log_not_sent('bulk contacts', 'the answer has no asyncSessionId, the batch is not marked', 'last customer ' . intval($offset));
			return $batch;
		}

		$done = array_values(array_diff($ids, Yespo_Api_Client::failed_contact_ids($response, $data)));

		(new Yespo_Export_Users())->add_entry_yespo_queue($session);

		if(!empty($done)){
			if(!Yespo_Marks::mark_contacts($done)){
				$batch['result'] = self::RESULT_DATA;
				Yespo_Site_State::log_not_sent('bulk contacts', 'the marks of the batch were not written', 'last customer ' . intval($offset));
				return $batch;
			}
			Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_CONTACT, array_intersect_key($pending_flags, array_flip($done)));
		}

		$batch['result'] = self::RESULT_SENT;
		$batch['session'] = $session;
		$batch['marked'] = count($done);

		return $batch;
	}

	public function delete_from_yespo($user_id, $relocate = false){
		if (!empty(get_option('yespo_options')) && !empty($user_id)) {
			return $this->process_on_yespo(null, 'delete', null, $user_id, $relocate);
		}
	}

	private function process_on_yespo($data, $operation, $wc_id = null, $yespo_id = null, $relocate = false, $offset = 0) {
		// An object built on one site never sends from another one (and so never to the wrong account).
		if (!Yespo_Site_State::is_built_on_current_site($this->blog_id, 'contact ' . $operation)) {
			return esc_html__( 'The site does not send data to Yespo', 'yespo-cdp' );
		}

		// Backstop: an entry point that did not check the site state sends nothing either. A change of one customer that
		// the idle site could not send is flagged.
		$flag = array();
		if ($wc_id !== null && in_array($operation, ['create', 'update', 'guest', 'subscription'], true)) {
			$flag = ['type' => Yespo_Send_Queue::TYPE_CONTACT, 'id' => $wc_id];
		}
		if (!Yespo_Site_State::gate('contact ' . $operation, $flag)) {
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
			// The site is idle from now on (see Yespo_Send_Queue::after_request()); the export ends its run with the code 401.
			if (Yespo_Api_Client::is_unauthorized($result)) return self::RESULT_UNAUTHORIZED;
			// The caller (export_bulk_users()) reads the whole answer.
			return $result;
		} else {
			$pending_flag = $wc_id !== null ? Yespo_Change_Flags::read(Yespo_Send_Queue::TYPE_CONTACT, [$wc_id]) : [];

			$response = $this->send_request($url, $request, $data, null, 1000000);

			$responseArray = json_decode($response, true);

			if (isset($responseArray['id'])) {
				if ($operation !== 'delete') {
					if ($wc_id !== null) {
						Yespo_Marks::mark_contacts([$wc_id]);
						Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_CONTACT, $pending_flag);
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

		// Decided before the update: a successful update marks the contact, and a contact sent for the first time has no phone to clear.
		$clean = $this->needs_phone_clean($user);

		$outcome = $this->send_update(Yespo_Contact_Mapping::woo_to_yes($user), $user_id, true);

		// The phone of a contact that has none any more is cleared after its update (see send_at_request_end()); a failure of the
		// clearing repeats the job, both requests are repeatable.
		if ($clean && $outcome['status'] === Yespo_Send_Queue::SENT) {
			$cleaned = $this->clean_phone($user, Yespo_Send_Queue::REQUEST_TIMEOUT, true);
			if ($cleaned !== '') return ['status' => $cleaned];
		}

		return $outcome;
	}

	/**
	 * Runtime send of one contact to the account of the current site, made by the end-of-request sender: the contact is built
	 * from the customer as it is saved now. A temporary failure (or an outage that is going on) queues a retry job. A contact
	 * that was sent before and has no phone any more gets its phone cleared in Yespo after its update (the clearing is a bulk
	 * request by e-mail: sent before the update it could create an empty contact with a new e-mail).
	 *
	 * @param int       $user_id User id.
	 * @param int|float $timeout  Seconds a request may take.
	 * @param float     $deadline Time (microtime) after which no new request starts because a visitor waits; 0 for no limit. A contact
	 *                            whose update was sent but whose phone clearing does not fit before the deadline is left to a retry job.
	 * @return array status (an outcome constant of Yespo_Send_Queue; temporary when a retry job was queued or none could be).
	 */
	public function send_at_request_end($user_id, $timeout, $deadline = 0){
		if (!Yespo_Site_State::is_built_on_current_site($this->blog_id, 'contact send') || !Yespo_Site_State::gate('contact send')) {
			return ['status' => Yespo_Send_Queue::REFUSED];
		}

		if (empty(get_option('yespo_options'))) return ['status' => Yespo_Send_Queue::REFUSED];

		$user = get_userdata($user_id);
		if (!$user) return ['status' => Yespo_Send_Queue::MISSING];

		if (!Yespo_Contact_Mapping::is_mappable($user)) {
			Yespo_Site_State::log_not_sent('contact send', 'WooCommerce is not loaded, the contact has a state', 'user ' . $user_id);
			return ['status' => Yespo_Send_Queue::REFUSED];
		}

		$queue = new Yespo_Send_Queue();

		// During an outage nobody waits for the timeout.
		if ($queue->should_queue_at_once()) {
			$this->queue_runtime_update($queue, $user_id);
			return ['status' => Yespo_Send_Queue::TEMPORARY];
		}

		// Decided before the update: a successful update marks the contact, and a contact sent for the first time has no phone to clear.
		$clean = $this->needs_phone_clean($user);

		$outcome = $this->send_update(Yespo_Contact_Mapping::woo_to_yes($user), $user_id, false, $timeout);

		if ($outcome['status'] === Yespo_Send_Queue::TEMPORARY) {
			$this->queue_runtime_update($queue, $user_id);
			return $outcome;
		}

		if (!$clean || $outcome['status'] !== Yespo_Send_Queue::SENT) return $outcome;

		// The time of the visitor is used up by the update: the retry job does both requests again (a flag is not enough, the
		// bulk request of a flag does not clear a phone).
		if ($deadline > 0 && microtime(true) >= $deadline) {
			$this->queue_runtime_update($queue, $user_id);
			return ['status' => Yespo_Send_Queue::TEMPORARY];
		}

		$cleaned = $this->clean_phone($user, $timeout, false);

		if ($cleaned === Yespo_Send_Queue::TEMPORARY) {
			$this->queue_runtime_update($queue, $user_id);
			return ['status' => $cleaned];
		}

		return ($cleaned === Yespo_Send_Queue::UNAUTHORIZED) ? ['status' => $cleaned] : $outcome;
	}

	/**
	 * Request through the Yespo API client; returns what Yespo_Curl_Request::curl_request() returned in 1.2.2.
	 */
	private function send_request($url, $method, $data = '', $type = '', $offset = 0) {
		// A temporary error is remote-logged here only outside the request of a customer (cron, WP-CLI); there is no job to log it.
		return Yespo_Api_Client::to_legacy_response($this->request_result($url, $method, $data, $type, $offset, null, $this->is_background_request()), $method, $type);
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
	 * @param int|float $timeout Seconds the request may take.
	 * @return array status (an outcome constant of Yespo_Send_Queue).
	 */
	private function send_update($data, $user_id, $from_job, $timeout = Yespo_Send_Queue::REQUEST_TIMEOUT){
		$pending_flag = Yespo_Change_Flags::read(Yespo_Send_Queue::TYPE_CONTACT, [$user_id]);

		$result = $this->request_result(self::REMOTE_CONTACT_ESPUTNIK_URL, self::CUSTOM_REQUEST, $data, '', 1000000, $timeout, $from_job, !$from_job);
		$status = Yespo_Send_Queue::classify($result, true);

		if ($status === Yespo_Send_Queue::SENT) {
			Yespo_Marks::mark_contacts([$user_id]);
			Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_CONTACT, $pending_flag);
			if (is_array($result['body']) && isset($result['body']['id'])) (new Yespo_Logging_Data())->create((string)$user_id, 'update'); //add entry to logfile
		} else if ($status === Yespo_Send_Queue::DATA) {
			// Yespo rejected the data: it is not retried, so the flag would only make the same request again every hour.
			Yespo_Change_Flags::clear(Yespo_Send_Queue::TYPE_CONTACT, $pending_flag);
		} else if ($status === Yespo_Send_Queue::UNAUTHORIZED) {
			// The key is rejected and the site is idle now: a contact that was sent before waits as a flag until a key works
			// (an unsent one is sent by the export).
			if (Yespo_Marks::is_contact_marked($user_id)) Yespo_Change_Flags::set(Yespo_Send_Queue::TYPE_CONTACT, $user_id, 0, false);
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

	/**
	 * Does the phone of the contact have to be cleared in Yespo: the customer has none now and the contact was sent before (only
	 * a sent contact has a phone there). To be asked before the contact is sent: the send marks it.
	 *
	 * @param \WP_User $user Customer as saved now.
	 * @return bool
	 */
	private function needs_phone_clean($user) {
		if (!empty($user->billing_phone) || !empty($user->shipping_phone)) return false;

		return is_email($user->user_email) && Yespo_Marks::is_contact_marked($user->ID);
	}

	/**
	 * Clear the phone of a contact in Yespo (the contact update does not clear a phone), by e-mail. Only after the update of the
	 * contact was sent: a bulk request for an e-mail that Yespo does not know yet creates an empty contact.
	 *
	 * @param \WP_User  $user     Customer as saved now.
	 * @param int|float $timeout  Seconds the request may take.
	 * @param bool      $from_job Called by a retry job: a temporary error is written to the remote log at once.
	 * @return string Outcome constant of Yespo_Send_Queue when the temporary error or the 401 stops the send, otherwise empty.
	 */
	private function clean_phone($user, $timeout, $from_job) {
		$result = $this->request_result(self::REMOTE_CONTACTS_ESPUTNIK_URL, self::CUSTOM_REQUEST, Yespo_Contact_Mapping::clean_user_phone_data($user->user_email), '', 1000000, $timeout, $from_job, !$from_job);
		$status = Yespo_Send_Queue::classify($result);

		// The key is rejected and the site is idle now: the change waits as a flag until a key works.
		if ($status === Yespo_Send_Queue::UNAUTHORIZED) Yespo_Change_Flags::set(Yespo_Send_Queue::TYPE_CONTACT, $user->ID, 0, false);

		return ($status === Yespo_Send_Queue::TEMPORARY || $status === Yespo_Send_Queue::UNAUTHORIZED) ? $status : '';
	}

	/**
	 * Record a delete that is sent later by the export cron of the target site: a row of the target's yespo_contact_log with
	 * the status 0 (pending). Written by SQL with the target's table prefix, so the target site is not switched, and also when
	 * the target cannot send now (it is idle, deactivated or archived): the row waits for the site. A target without an API
	 * key gets nothing (it has no contact to delete).
	 *
	 * @param int    $user_id User id (the externalCustomerId of the contact).
	 * @param int    $blog_id Target blog id, the site of the account the contact is deleted from.
	 * @param string $action  DELETE_ACTION (erase=false) or ERASE_ACTION (erase=true).
	 * @param string $email   E-mail of a user that is removed: the 6-minute guard of the order window is written for it on the
	 *                        target site too. Empty for none.
	 * @return bool The row was written.
	 */
	public static function add_pending_delete($user_id, $blog_id, $action, $email = ''){
		global $wpdb;

		$user_id = absint($user_id);
		$blog_id = absint($blog_id);

		if (!$user_id || !$blog_id || !in_array($action, [self::DELETE_ACTION, self::ERASE_ACTION], true)) return false;

		if (!Yespo_Site_State::has_key($blog_id)) return false;

		$prefix = $wpdb->get_blog_prefix($blog_id);
		$log_table = $prefix . 'yespo_contact_log';

		if (!self::table_exists($log_table)) {
			Yespo_Site_State::log_not_sent('pending delete', 'the log table of the site does not exist', 'site ' . $blog_id);
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (user_id, action, yespo, log_date) VALUES (%s, %s, %d, %s)",
				$log_table,
				(string) $user_id,
				$action,
				0,
				gmdate('Y-m-d H:i:s')
			)
		);

		if (!$written) return false;

		$removed_table = $prefix . 'yespo_removed_users';

		if ($email !== '' && self::table_exists($removed_table)) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i (email, time) VALUES (%s, %s)",
					$removed_table,
					$email,
					self::get_site_time($blog_id)
				)
			);
		}

		return true;
	}

	/**
	 * Send the pending deletes of the current site (called by its export cron, when the site can send): the oldest first, at
	 * most PENDING_DELETE_BATCH rows a run, and no request starts when less than the request timeout plus
	 * PENDING_DELETE_MARGIN seconds are left before the time limit of the cron run. The user does not have to exist. Temporary
	 * errors follow the rules of the retry jobs: while the account waits nothing is sent, and a failure of the request (no
	 * response, 429, 5xx) sets or lengthens the pause, stops the run and leaves the row pending. A 401 makes the site idle:
	 * the run stops and the row stays pending until a key works. Any other answer (400 for an unknown id, 404...) is final:
	 * its code is the new status of the row. A pending row has no attempt limit and no expiry.
	 *
	 * @param float $limit_ends Time (microtime) the time limit of the cron run ends at: the moment of its set_time_limit() plus
	 *                          the limit.
	 * @return void
	 */
	public function send_pending_deletes($limit_ends){
		if (!Yespo_Site_State::is_built_on_current_site($this->blog_id, 'pending deletes')) return;

		$this->remove_old_final_deletes();

		$queue = new Yespo_Send_Queue();

		foreach ($this->get_pending_deletes() as $row) {
			if ($queue->is_waiting() || microtime(true) + Yespo_Send_Queue::REQUEST_TIMEOUT + self::PENDING_DELETE_MARGIN >= $limit_ends) return;

			$erase = (self::ERASE_ACTION === $row->action) ? 'true' : 'false';
			$url = self::REMOTE_CONTACT_ESPUTNIK_URL . '?externalCustomerId=' . rawurlencode($row->user_id) . '&erase=' . $erase;

			$result = $this->request_result($url, self::CUSTOM_REQUEST_DELETE, '', '', 1000000, Yespo_Send_Queue::REQUEST_TIMEOUT, true);
			$status = Yespo_Send_Queue::classify($result);

			if ($status === Yespo_Send_Queue::TEMPORARY || $status === Yespo_Send_Queue::UNAUTHORIZED) return;

			$this->finish_pending_delete((int) $row->id, (int) $result['code']);
		}
	}

	/**
	 * The site starts again with a new account: the deletes that waited for the old one are dropped.
	 *
	 * @return void
	 */
	public static function drop_pending_deletes(){
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE action IN (%s, %s) AND yespo = %d",
				$wpdb->prefix . 'yespo_contact_log',
				self::DELETE_ACTION,
				self::ERASE_ACTION,
				0
			)
		);
	}

	/**
	 * Send the contact of a registered customer before the first order of the customer on this site (POST /v1/contact). A
	 * success marks the contact. Nothing is sent for a customer that is already marked, that no longer exists or that has no
	 * valid e-mail: the order does not wait for such a contact.
	 *
	 * @param int  $user_id  Customer id (the customer of the order).
	 * @param bool $from_job Called by a retry job: a temporary error is written to the remote log at once.
	 * @return string Empty when no contact was needed (or none can be sent); otherwise an outcome constant of Yespo_Send_Queue:
	 *                sent, temporary (the order waits for a retry job), unauthorized (the site is idle now) or data (Yespo
	 *                rejected the contact: not marked, the order goes on).
	 */
	public function send_before_order($user_id, $from_job){
		$user_id = absint($user_id);

		if (!$user_id || Yespo_Marks::is_contact_marked($user_id)) return '';

		$user = get_userdata($user_id);
		if (!$user || !is_email($user->user_email) || !Yespo_Contact_Mapping::is_mappable($user)) return '';

		$outcome = $this->send_update(Yespo_Contact_Mapping::woo_to_yes($user), $user_id, $from_job);

		return $outcome['status'];
	}

	/**
	 * @return array Rows (id, user_id, action) of the pending deletes of the current site, the oldest first.
	 */
	private function get_pending_deletes(){
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT id, user_id, action FROM %i WHERE action IN (%s, %s) AND yespo = %d ORDER BY id ASC LIMIT %d",
				$this->wpdb->prefix . 'yespo_contact_log',
				self::DELETE_ACTION,
				self::ERASE_ACTION,
				0,
				self::PENDING_DELETE_BATCH
			)
		);

		return is_array($rows) ? $rows : [];
	}

	/**
	 * A final answer: the code becomes the status of the row and the answer time its date (the row stays FINAL_DELETE_DAYS days).
	 *
	 * @param int $id   Row id.
	 * @param int $code HTTP status of the answer.
	 * @return void
	 */
	private function finish_pending_delete($id, $code){
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE %i SET yespo = %d, log_date = %s WHERE id = %d AND yespo = %d",
				$this->wpdb->prefix . 'yespo_contact_log',
				$code,
				gmdate('Y-m-d H:i:s'),
				$id,
				0
			)
		);
	}

	/**
	 * @return void
	 */
	private function remove_old_final_deletes(){
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->wpdb->query(
			$this->wpdb->prepare(
				"DELETE FROM %i WHERE action IN (%s, %s) AND yespo <> %d AND log_date < %s",
				$this->wpdb->prefix . 'yespo_contact_log',
				self::DELETE_ACTION,
				self::ERASE_ACTION,
				0,
				gmdate('Y-m-d H:i:s', time() - self::FINAL_DELETE_DAYS * DAY_IN_SECONDS)
			)
		);
	}

	/**
	 * @param string $table Table name with the prefix.
	 * @return bool
	 */
	private static function table_exists($table){
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
	}

	/**
	 * Local time of a site as current_time('mysql') gives it there (the guard table of the order window keeps site time). Read
	 * from the options of the site without switching to it.
	 *
	 * @param int $blog_id Blog id.
	 * @return string
	 */
	private static function get_site_time($blog_id){
		if (!is_multisite() || (int) $blog_id === (int) get_current_blog_id()) return current_time('mysql');

		$zone = (string) get_blog_option($blog_id, 'timezone_string', '');
		$offset = 0;

		if ($zone !== '') {
			try {
				$offset = (new \DateTimeZone($zone))->getOffset(new \DateTime('now', new \DateTimeZone('UTC')));
			} catch (\Exception $e) {
				$offset = 0;
			}
		} else {
			$offset = (int) round((float) get_blog_option($blog_id, 'gmt_offset', 0) * HOUR_IN_SECONDS);
		}

		return gmdate('Y-m-d H:i:s', time() + $offset);
	}
}