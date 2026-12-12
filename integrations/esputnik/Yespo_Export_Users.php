<?php

namespace Yespo\Integrations\Esputnik;

class Yespo_Export_Users
{
	const SUBSCRIBER = 'subscriber';
	private $number_for_export = 2000;
	private $export_time = 7.5;
	private $table_name;
	private $table_yespo_queue;
	private $table_yespo_queue_items;
	private $wpdb;
	private $esputnikContact;
	private $id_more_then;
	// API key the cursor was read with: a key saved in the meantime keeps the cursor of the old account out.
	private $started_with_key;

	public function __construct(){
		global $wpdb;
		$this->esputnikContact = new Yespo_Contact();
		$this->wpdb = $wpdb;
		$this->table_name = $this->wpdb->prefix . 'yespo_export_status_log';
		$this->table_yespo_queue = $this->wpdb->prefix . 'yespo_queue';
		$this->table_yespo_queue_items = $this->wpdb->prefix . 'yespo_queue_items';
		$this->id_more_then = $this->get_exported_user_id();
		$options = get_option('yespo_options', array());
		$this->started_with_key = (is_array($options) && isset($options['yespo_api_key'])) ? (string) $options['yespo_api_key'] : '';
	}

	public function add_users_export_task(){
		$status = $this->get_user_export_status_processed('active');
		if(empty($status)){
			$data = [
				'export_type' => 'users',
				'total' => intval( $this->get_users_export_count() ),
				'exported' => 0,
				'status' => 'active'
			];
			if($data['total'] > 0) {
				$uncompleted_orders = $this->get_last_order_entry_not_completed();
				if(!$uncompleted_orders) {
					$result = $this->insert_export_users_data($data);

					if ($result !== false) return true;
					else return false;
				}
			}
		}
		else return false;
	}

	//after getting result bulk users export
	public function start_active_bulk_export_users() {
		// Without the orgId of the account nothing can be marked as sent: the export waits for it.
		if (Yespo_Marks::get_org_id() === '') {
			Yespo_Site_State::log_not_sent('bulk contacts export', 'the site has no orgId yet');
			return;
		}

		$status = $this->get_user_export_status_processed('active');
		$queue = new Yespo_Send_Queue();

		// The account waits after a temporary error (see Yespo_Send_Queue): the export goes on when the pause ends.
		if (
			!empty($status) &&
			$status->status == 'active' &&
			!$queue->is_waiting() &&
			$this->check_sessios_importing() !== true
		){
			$startTime = microtime(true);
			$total = intval($status->total);
			$exported = intval($status->exported);
			$current_status = $status->status;
			$live_exported = 0;
			$export_quantity = 0;
			$http_code = null;

			do {
				$export_quantity++;
				$endTime = microtime(true);

				$usersForExport = $this->get_bulk_users_object();
				$last_element = end($usersForExport);

				// Without WooCommerce a contact with a state is left out: not sent, not marked, the cursor moves on.
				$skipped_users = [];
				if($usersForExport && count($usersForExport) > 0) {
					$skipped_users = Yespo_Contact_Mapping::get_unmappable_user_ids($usersForExport);
					if(!empty($skipped_users)) {
						Yespo_Site_State::log_not_sent('bulk contacts', 'WooCommerce is not loaded, contacts with a state left out', count($skipped_users) . ' contacts');
						$usersForExport = array_values(array_diff($usersForExport, $skipped_users));
						$live_exported += count($skipped_users);
					}
				}

				if($usersForExport && count($usersForExport) > 0) {
					$response = $this->esputnikContact->export_bulk_users(Yespo_Contact_Mapping::create_bulk_export_array($usersForExport), $last_element);
					$endTime = microtime(true);

					if ($response === Yespo_Contact::RESULT_TEMPORARY) {
						// No response, 429 or 5xx: the pause of the account is set, the cursor and the counters stay.
						$live_exported -= count($skipped_users);
					} else if ($response === Yespo_Contact::RESULT_UNAUTHORIZED) {
						// The key is rejected: the run ends with the code 401 (a working key continues it), the cursor stays.
						$live_exported -= count($skipped_users);
						$current_status = 'error';
						$http_code = '401';
						break;
					} else if($response == 'blocked' || strpos($response, 'Connection refused') !== false){
						$this->update_entry_yespo_queue($response, "FINISHED", "FINISHED");
						$http_code = '0';
					} else if($response){
						//$last_element = end($usersForExport);
						Yespo_Marks::mark_contacts($usersForExport);
						if(isset($response) && $this->check_queue_items_for_session($response)) $this->update_entry_yespo_queue($response, "FINISHED", "FINISHED");
						$live_exported += count($usersForExport);
						if(count($usersForExport) > 0 ) $this->set_exported_user_id($last_element);
						if(!empty($skipped_users)) $this->id_more_then = $last_element;
						$http_code = 200;
					}
				} else if(!empty($skipped_users)){
					$this->set_exported_user_id($last_element);
					// The skipped contacts stay unmarked: the next iteration of this run must start after them.
					$this->id_more_then = $last_element;
					$http_code = 200;
				} else if(count($usersForExport) === 0){
					$current_status = 'completed';
					$exported = $total;
					$this->set_exported_user_id(0);
				}

			} while ( !$queue->is_waiting() && ($endTime - $startTime) <= $this->export_time && $export_quantity < 3);

			if($current_status !== 'error' && (($total <= $exported + $live_exported) || $this->get_users_export_count() < 1)){
				$current_status = 'completed';
				$exported = $total;
				$this->set_exported_user_id(0);
			} else $exported += $live_exported;

			$this->update_table_data($status->id, $exported, $current_status, $http_code);

		} else {
			$status = $this->get_user_export_status();
			if(!empty($status) && $status->status === 'completed' && $status->code === null){
				$this->update_table_data($status->id, intval($status->total), $status->status);
				$this->set_exported_user_id(0);
			}
		}
	}

	public function get_process_users_exported(){
		return $this->get_user_export_status();
	}

	public function stop_export_users(){
		$status = $this->get_user_export_status_processed('active');
		if(!empty($status) && $status->status == 'active'){
			$this->update_table_data($status->id, intval($status->exported), 'stopped', '200');
			return $status;
		}
	}
	public function check_user_for_stopped(){
		$status = $this->get_user_export_status_processed('stopped');
		if($status) return true;
		return false;
	}
	public function resume_export_users(){
		$status = $this->get_user_export_status_processed('stopped');
		if(!empty($status) && $status->status == 'stopped'){
			$this->update_table_data($status->id, intval($status->exported), 'active', '200');
			return $status;
		}
	}

	public function error_export_users($code){
		$status = $this->get_user_export_status_processed('active');
		if(!empty($status) && $status->status == 'active'){
			$this->update_table_data($status->id, intval($status->exported), 'error', $code);
			return $status;
		}
	}

	public function update_after_activation(){
		$user = $this->get_user_export_status_processed('active');
		if(empty($user)) $user = $this->get_user_export_status_processed('stopped');
		if(!empty($user) && ($user->status == 'stopped' || $user->status == 'active') ){
			$exportEntry = intval($user->total) - intval($user->exported);
			$export = $this->get_users_export_count();
			if($exportEntry != $export){
				$newTotal = intval($user->total) + ($export - $exportEntry);
				$this->update_table_total($user->id, $newTotal);
			}
		}
	}

	private function get_user_export_status(){
		global $wpdb;
		$table_name = esc_sql($this->table_name);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE export_type = %s ORDER BY id DESC LIMIT 1",
				$table_name,
				'users'
			)
		);
	}
	private function get_user_export_status_processed($action){
		global $wpdb;
		$table_name = esc_sql($this->table_name);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE export_type = %s AND status = %s ORDER BY id DESC LIMIT 1",
				$table_name,
				'users',
				$action
			)
		);
	}

	public function get_users_total_count(){
		global $wpdb;
		$capabilities_meta_key = esc_sql($wpdb->prefix . 'capabilities');

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE meta_key = %s",
				$wpdb->usermeta,
				$capabilities_meta_key
			)
		);
	}
	public function get_users_export_count(){
		global $wpdb;
		$capabilities_meta_key = esc_sql($wpdb->prefix . 'capabilities');
		$user_meta = esc_sql($wpdb->usermeta);

		// phpcs:ignore WordPress.DB
		return $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$user_meta} um WHERE um.meta_key = %s AND " . $this->get_unmarked_condition('um.user_id'),
				$capabilities_meta_key
			)
		);
	}

	/**
	 * Condition on a user id column: the contact has no valid mark of this site (no mark of the site's key that equals the
	 * orgId the site has now). The count and the selection of the export use this one condition.
	 */
	private function get_unmarked_condition($user_id_column){
		global $wpdb;
		$org_id = Yespo_Marks::get_org_id();

		// A site without an orgId has no valid marks.
		if ($org_id === '') return '1 = 1';

		$user_meta = esc_sql($wpdb->usermeta);

		return "NOT EXISTS (SELECT 1 FROM {$user_meta} mk WHERE mk.user_id = {$user_id_column} AND mk.meta_key = '" . esc_sql(Yespo_Marks::get_contact_key()) . "' AND mk.meta_value = '" . esc_sql($org_id) . "')";
	}

	public function get_bulk_users_object(){
		global $wpdb;
		$prefix_postmeta_capabilities = esc_sql($wpdb->prefix . 'capabilities');
		$table_users = esc_sql($wpdb->users);
		$user_meta = esc_sql($wpdb->usermeta);
		$number_for_export = absint($this->number_for_export);
		$id_more_then = absint($this->id_more_then);

		// phpcs:ignore WordPress.DB
		return $wpdb->get_col($wpdb->prepare(" SELECT u.ID FROM {$table_users} u INNER JOIN {$user_meta} um ON u.ID = um.user_id WHERE um.meta_key = '{$prefix_postmeta_capabilities}' AND u.ID > %d AND " . $this->get_unmarked_condition('u.ID') . " ORDER BY u.user_registered ASC LIMIT %d",
				$id_more_then, $number_for_export)
		);
	}

	/**
	 * entry to yespo queue
	 **/
	public function add_entry_yespo_queue($session_id){
		global $wpdb;

		$table_yespo_queue = esc_sql($this->table_yespo_queue);
		$session_id = sanitize_text_field($session_id);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (session_id, export_status, local_status) VALUES (%s, %s, %s)",
				$table_yespo_queue,
				$session_id,
				'IMPORTING',
				''
			)
		);
	}

	public function update_entry_yespo_queue($session_id, $export_status = '', $local_status = '') {
		global $wpdb;

		$table_yespo_queue = esc_sql($this->table_yespo_queue);
		$data = [];
		$values = [];

		if (!empty($export_status)) {
			$data[] = 'export_status = %s';
			$values[] = sanitize_text_field($export_status);
		}

		if (!empty($local_status)) {
			$data[] = 'local_status = %s';
			$values[] = sanitize_text_field($local_status);
		}

		if (empty($data)) {
			return false;
		}

		$where_clause = 'session_id = %s';
		$values[] = sanitize_text_field($session_id);

		$set_clause = implode(', ', $data);

		$sql = "UPDATE {$table_yespo_queue} SET {$set_clause} WHERE {$where_clause}";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$prepared_sql = $wpdb->prepare($sql, ...$values);

		// phpcs:ignore WordPress.DB
		return $wpdb->query($prepared_sql);

	}

	/**
	 * entry to yespo queue items
	 **/

	public function add_entry_queue_items($user_id){
		global $wpdb;
		$table_yespo_queue_items = esc_sql($this->table_yespo_queue_items);
		$contact_id = sanitize_text_field($user_id);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (session_id, contact_id) VALUES (%s, %s)",
				$table_yespo_queue_items, '', $contact_id
			)
		);
	}

/*
	public function add_entry_queue_items($user_id){
		global $wpdb;
		$table_yespo_queue_items = esc_sql($this->table_yespo_queue_items);
		$contact_id = sanitize_text_field($user_id);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (session_id, contact_id, yespo_id) VALUES (%s, %s, %s)",
				$table_yespo_queue_items, '', $contact_id, ''
			)
		);
	}
*/
	public function check_queue_items_for_session($session_id) {
		global $wpdb;
		$table_yespo_queue_items = esc_sql($this->table_yespo_queue_items);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) 
             FROM %i
             WHERE session_id = %s",
				$table_yespo_queue_items,
				$session_id
			)
		);
		return $count == 0;
	}
/*
	public function check_queue_items_for_session($session_id) {
		global $wpdb;
		$table_yespo_queue_items = esc_sql($this->table_yespo_queue_items);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) 
				FROM %i
				WHERE session_id = %s 
				AND (yespo_id IS NULL OR yespo_id = '')",
				$table_yespo_queue_items,
				$session_id
			)
		);
		return $count == 0;
	}
*/
	private function update_table_data($id, $exported, $status, $code = null){
		global $wpdb;
		$table_name = esc_sql($this->table_name);

		$id = intval($id);
		$exported = intval($exported);
		$status = sanitize_text_field($status);
		$code = sanitize_text_field($code);
		$updated_at = gmdate('Y-m-d H:i:s', time());

		// A row closed for a new account (code "reset", see Yespo_Account::reset_run_state()) is never written again: a batch that
		// started before the key was saved ends with its old status.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query(
			$wpdb->prepare(
				"
                    UPDATE %i 
                    SET exported = %d, status = %s, code = %s, updated_at = %s 
                    WHERE id = %d AND (code IS NULL OR code <> %s)
                ",
				$table_name,
				$exported, $status, $code, $updated_at, $id, 'reset'
			)
		);
	}

	private function update_table_total($id, $total){
		global $wpdb;
		$table_name = esc_sql($this->table_name);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET total = %d WHERE id = %d AND (code IS NULL OR code <> %s)",
				$table_name,
				$total,
				$id,
				'reset'
			)
		);
	}

	private function check_sessios_importing(){
		global $wpdb;
		$table_yespo_queue = esc_sql($this->table_yespo_queue);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count = $wpdb->get_var($wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE export_status = %s",
			$table_yespo_queue,
				'IMPORTING'
			)
		);

		if ($count > 0) return true;
		else return false;
	}

	private function get_exported_user_id(){
		if ( get_option( 'yespo_options' ) !== false ) {
			$options = get_option('yespo_options', array());
			$yespo_api_key = 0;
			if (isset($options['yespo_highest_exported_user'])) $yespo_api_key = intval($options['yespo_highest_exported_user']);

			return $yespo_api_key;
		}
		return 0;
	}

	private function set_exported_user_id($user){
		yespo_update_options_key('yespo_highest_exported_user', intval($user), $this->started_with_key);
	}

	private function get_last_order_entry_not_completed(){
		global $wpdb;
		$table_name = esc_sql($this->table_name);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE export_type = %s AND status != %s ORDER BY id DESC LIMIT 1",
				$table_name,
				'orders',
				'completed'
			)
		);
	}

	private function insert_export_users_data($data) {
		global $wpdb;
		$table_name = esc_sql($this->table_name);

		$data['export_type'] = sanitize_text_field($data['export_type']);
		$data['total'] = absint($data['total']);
		$data['exported'] = absint($data['exported']);
		$data['status'] = sanitize_text_field($data['status']);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (export_type, total, exported, status)
        VALUES (%s, %d, %d, %s)",
				$table_name,
				$data['export_type'],
				$data['total'],
				$data['exported'],
				$data['status']
			)
		);

	}

}