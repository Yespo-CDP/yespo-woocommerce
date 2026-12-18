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
	// Other sites of the network the selection looks at (read once, see get_network_sites()).
	private $network_sites = null;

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

	/**
	 * One cron step of the contacts pass of a run: up to 3 batches or 7.5 seconds. A batch the account took advances the
	 * cursor; a batch Yespo answered with an error advances it too (the customers stay unmarked, the next run sends them again);
	 * a temporary error leaves everything as it is for the next step; a rejected key ends the step with the code 401.
	 * The pass is complete when the selection has nothing after the cursor.
	 */
	public function start_active_bulk_export_users() {
		// Without the orgId of the account nothing can be marked as sent: the export waits for it.
		if (Yespo_Marks::get_org_id() === '') {
			Yespo_Site_State::log_not_sent('bulk contacts export', 'the site has no orgId yet');
			return;
		}

		$status = $this->get_user_export_status_processed('active');
		$queue = new Yespo_Send_Queue();

		// The account waits after a temporary error (see Yespo_Send_Queue): the export goes on when the pause ends.
		if (empty($status) || $queue->is_waiting()) return;

		// The cursor is read again from the database: another step that took the cron lock later must not start from a value
		// the options cache of this request kept from before the step before it.
		$this->id_more_then = intval($this->get_fresh_options_value('yespo_highest_exported_user', 0));

		$startTime = microtime(true);
		$total = intval($status->total);
		$exported = intval($status->exported);
		$current_status = 'active';
		$code = (string) $status->code;
		$processed = 0;
		$export_quantity = 0;

		do {
			$export_quantity++;

			// A key saved meanwhile: what this step has read belongs to the old account, nothing more is sent.
			if ($this->is_key_replaced()) break;

			$usersForExport = $this->get_bulk_users_object();

			if (empty($usersForExport)) {
				$current_status = 'completed';
				break;
			}

			$last_element = intval(end($usersForExport));
			$is_last_batch = count($usersForExport) < $this->number_for_export;

			// Without WooCommerce a contact with a state is left out: not sent, not marked, the cursor moves on.
			$skipped_users = Yespo_Contact_Mapping::get_unmappable_user_ids($usersForExport);
			if(!empty($skipped_users)) {
				Yespo_Site_State::log_not_sent('bulk contacts', 'WooCommerce is not loaded, contacts with a state left out', count($skipped_users) . ' contacts');
			}
			$send = array_values(array_diff($usersForExport, $skipped_users));

			if (!empty($send)) {
				$batch = $this->esputnikContact->export_bulk_users(Yespo_Contact_Mapping::create_bulk_export_array($send), $last_element);

				// No response, 429 or 5xx (the pause of the account is set), or nothing was sent: the cursor and the counters stay.
				if ($batch['result'] === Yespo_Contact::RESULT_TEMPORARY || $batch['result'] === Yespo_Contact::RESULT_REFUSED) break;

				// The key is rejected: the run ends with the code 401 (a working key continues it), the cursor stays.
				if ($batch['result'] === Yespo_Contact::RESULT_UNAUTHORIZED) {
					$current_status = 'error';
					$code = '401';
					break;
				}
			}

			// A taken batch, a batch Yespo answered with an error and a batch of left-out contacts: the cursor moves on.
			$processed += count($usersForExport);
			$this->set_exported_user_id($last_element);
			$this->id_more_then = $last_element;
			$code = '200';

			if ($is_last_batch) {
				$current_status = 'completed';
				break;
			}

		} while ( !$queue->is_waiting() && (microtime(true) - $startTime) <= $this->export_time && $export_quantity < 3);

		$exported += $processed;

		if ($current_status === 'completed') {
			$exported = max($total, $exported);
			$this->set_exported_user_id(0);
		}

		$this->save_pass($status->id, $exported, $current_status, $code);
	}

	public function stop_export_users(){
		global $wpdb;

		$status = $this->get_user_export_status_processed('active');
		if(!empty($status) && $status->status == 'active'){
			// Only a row that is still active is paused (a step that has just completed it is not turned back), and the counter
			// the step writes is not touched.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$paused = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = %s, code = %s, updated_at = %s WHERE id = %d AND status = %s AND (code IS NULL OR code <> %s)",
					esc_sql($this->table_name),
					'stopped',
					'200',
					gmdate('Y-m-d H:i:s', time()),
					intval($status->id),
					'active',
					'reset'
				)
			);
			if($paused > 0) return $status;
		}
	}
	public function resume_export_users(){
		$status = $this->get_user_export_status_processed('stopped');
		if(!empty($status) && $status->status == 'stopped'){
			$this->update_table_data($status->id, intval($status->exported), 'active', '200');
			return $status;
		}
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
	/**
	 * Customers the selection of the export finds now (the total of a run, counted once when the run starts).
	 *
	 * @return int
	 */
	public function get_users_export_count(){
		global $wpdb;

		$condition = $this->get_selection_condition();
		$sql = 'SELECT COUNT(*) FROM %i u WHERE u.ID > %d AND ' . $condition['sql'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- placeholders and values are built together from fixed pieces
		return intval($wpdb->get_var($wpdb->prepare($sql, array_merge(array($wpdb->users, 0), $condition['args']))));
	}

	/**
	 * Next customers of the export after the cursor, in the order of the customer id (the cursor is an id).
	 *
	 * @return array Customer ids.
	 */
	public function get_bulk_users_object(){
		global $wpdb;
		$number_for_export = absint($this->number_for_export);
		$id_more_then = absint($this->id_more_then);

		$condition = $this->get_selection_condition();
		$sql = 'SELECT u.ID FROM %i u WHERE u.ID > %d AND ' . $condition['sql'] . ' ORDER BY u.ID ASC LIMIT %d';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- placeholders and values are built together from fixed pieces
		return $wpdb->get_col($wpdb->prepare($sql, array_merge(array($wpdb->users, $id_more_then), $condition['args'], array($number_for_export))));
	}

	/**
	 * entry to yespo queue
	 **/
	public function add_entry_yespo_queue($session_id){
		global $wpdb;

		$table_yespo_queue = esc_sql($this->table_yespo_queue);
		$session_id = sanitize_text_field($session_id);

		// The status of the import is not read: the row only keeps the session id for support.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (session_id, export_status, local_status) VALUES (%s, %s, %s)",
				$table_yespo_queue,
				$session_id,
				'FINISHED',
				'FINISHED'
			)
		);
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

	/**
	 * Row of a new contacts pass in the status table (status active). Called by Yespo_Export_Run when a run starts, with the
	 * number of customers the selection has at that moment.
	 *
	 * @param int $total Customers to export.
	 * @return bool
	 */
	public function add_run_row($total){
		return $this->insert_export_users_data([
			'export_type' => 'users',
			'total' => intval($total),
			'exported' => 0,
			'status' => 'active'
		]) !== false;
	}

	/**
	 * Does the selection of the export find a customer. One row is looked for, nothing is counted.
	 *
	 * @return bool
	 */
	public function has_unexported(){
		global $wpdb;

		$condition = $this->get_selection_condition();
		$sql = 'SELECT u.ID FROM %i u WHERE u.ID > %d AND ' . $condition['sql'] . ' LIMIT 1';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- placeholders and values are built together from fixed pieces
		$found = $wpdb->get_var($wpdb->prepare($sql, array_merge(array($wpdb->users, 0), $condition['args'])));

		return $found !== null;
	}

	/**
	 * Would the selection of the export of the current site take this customer now: a member of the site without a valid mark of
	 * the site who is the site's own by the owner rule. Used to find the site a new customer belongs to.
	 *
	 * @param int $user_id Customer id.
	 * @return bool
	 */
	public function is_selected($user_id){
		global $wpdb;

		$condition = $this->get_selection_condition();
		$sql = 'SELECT u.ID FROM %i u WHERE u.ID = %d AND ' . $condition['sql'] . ' LIMIT 1';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- placeholders and values are built together from fixed pieces
		$found = $wpdb->get_var($wpdb->prepare($sql, array_merge(array($wpdb->users, absint($user_id)), $condition['args'])));

		return $found !== null;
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

	/**
	 * Condition on the user table (alias u) that selects the customers the site exports: members of the site without a valid
	 * mark of the site (a mark of the site's key that equals the orgId the site has now).
	 *
	 * In a network a member is exported when the customer has an order on the site, or has no valid mark of any other site and
	 * the site is the customer's owner: the only connected site the customer is a member of, or the one with a trace of the
	 * customer (an order, or the persistent cart row of the site). Only the sites of the connected accounts are looked at
	 * for membership; every existing site that has an orgId counts for marks (as Yespo_Marks::has_valid_mark_anywhere()).
	 * A single site exports every member without its own mark.
	 *
	 * Every test is a lookup of one meta key of the customer (a key at a time, so the index on the user id is used and not a
	 * range of the key index over a huge table).
	 *
	 * @return array array( 'sql' => condition with %i / %s placeholders, 'args' => their values ).
	 */
	private function get_selection_condition(){
		global $wpdb;
		$org_id = Yespo_Marks::get_org_id();

		$parts = [$this->get_meta_exists('mc', $wpdb->get_blog_prefix() . 'capabilities')];

		if ($org_id !== '') {
			$parts[] = $this->get_meta_exists('mk', Yespo_Marks::get_contact_key(), $org_id, false);
		}

		$condition = $this->join_fragments(' AND ', $parts);

		if (!is_multisite()) return $condition;

		$sites = $this->get_network_sites();
		$owner = [];

		if (!empty($sites['connected'])) {
			$others = [];
			foreach ($sites['connected'] as $blog_id) {
				$others[] = $this->get_meta_exists('mo', $wpdb->get_blog_prefix($blog_id) . 'capabilities');
			}
			$trace = $this->get_meta_exists('ct', '_woocommerce_persistent_cart_' . get_current_blog_id());
			$owner[] = $this->join_fragments(' OR ', [$this->join_fragments(' OR ', $others, 'NOT (', ')'), $trace], '(', ')');
		}

		if (!empty($sites['accounts'])) {
			$marks = [];
			foreach ($sites['accounts'] as $blog_id => $other_org_id) {
				$marks[] = $this->get_meta_exists('mm', Yespo_Marks::get_contact_key($blog_id), $other_org_id);
			}
			$owner[] = $this->join_fragments(' OR ', $marks, 'NOT (', ')');
		}

		// Every member without a mark of the site is the site's own when no other site is in play.
		if (empty($owner)) return $condition;

		$customers = Yespo_Marks::get_order_sql()['customer'];
		$owners = $this->join_fragments(' AND ', $owner);
		$own = [
			'sql' => '(u.ID IN (' . $customers['sql'] . ') OR (' . $owners['sql'] . '))',
			'args' => array_merge($customers['args'], $owners['args']),
		];

		return $this->join_fragments(' AND ', [$condition, $own]);
	}

	/**
	 * Fragments (SQL with placeholders and its values) put one after another.
	 *
	 * @param string $glue      Text between the fragments.
	 * @param array  $fragments Each array( 'sql' => string, 'args' => array ).
	 * @param string $before    Text before the first one.
	 * @param string $after     Text after the last one.
	 * @return array array( 'sql' => string, 'args' => array ).
	 */
	private function join_fragments($glue, $fragments, $before = '', $after = ''){
		$sql = [];
		$args = [];

		foreach ($fragments as $fragment) {
			$sql[] = $fragment['sql'];
			$args = array_merge($args, $fragment['args']);
		}

		return ['sql' => $before . implode($glue, $sql) . $after, 'args' => $args];
	}

	/**
	 * Test that the customer has one user meta row (alias u of the outer query), or has none. A scalar subquery with LIMIT 1 on
	 * the user id: the database does not turn it into a materialization of every row of the key (an EXISTS is turned into
	 * one, which reads every row of a key such as the capabilities of a site, a million rows at a large network).
	 *
	 * @param string      $alias    Alias of the meta table in the test.
	 * @param string      $meta_key Meta key.
	 * @param string|null $value    Meta value the row must have, null for any.
	 * @param bool        $has      True: the row exists, false: it does not.
	 * @return array array( 'sql' => the test with %i / %s placeholders, 'args' => their values ).
	 */
	private function get_meta_exists($alias, $meta_key, $value = null, $has = true){
		global $wpdb;

		$test = "(SELECT 1 FROM %i {$alias} WHERE {$alias}.user_id = u.ID AND {$alias}.meta_key = %s";
		$args = [$wpdb->usermeta, $meta_key];
		if ($value !== null) {
			$test .= " AND {$alias}.meta_value = %s";
			$args[] = $value;
		}

		return ['sql' => $test . ' LIMIT 1) IS ' . ($has ? 'NOT ' : '') . 'NULL', 'args' => $args];
	}

	/**
	 * The other sites of the network the selection looks at, read once per request: accounts - blog id => orgId of every site
	 * that exists and has an orgId (their marks count); connected - blog ids of the sites that hold their
	 * account in the registry and have the plugin active (membership of them decides the owner). The current site is in neither.
	 *
	 * @return array
	 */
	private function get_network_sites(){
		global $wpdb;

		if ($this->network_sites !== null) return $this->network_sites;

		$this->network_sites = ['accounts' => [], 'connected' => []];
		$current = (int) get_current_blog_id();

		$site_ids = get_sites(['fields' => 'ids', 'number' => 0, 'network_id' => get_current_network_id()]);

		foreach ((array) $site_ids as $blog_id) {
			$blog_id = (int) $blog_id;
			if ($blog_id === $current) continue;

			// Read straight from the options table of the site: the site is not switched to and its options are not loaded.
			$suppress = $wpdb->suppress_errors(true);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->get_blog_prefix($blog_id) . 'options', Yespo_Marks::OPTIONS_NAME));
			$wpdb->suppress_errors($suppress);

			$options = $raw === null ? false : maybe_unserialize($raw);
			if (!is_array($options) || empty($options[Yespo_Marks::ORG_ID_KEY])) continue;

			$org_id = (string) $options[Yespo_Marks::ORG_ID_KEY];
			$this->network_sites['accounts'][$blog_id] = $org_id;

			if (Yespo_Account_Registry::get_holder($org_id) === $blog_id && Yespo_Site_State::is_active_on_site($blog_id)) {
				$this->network_sites['connected'][] = $blog_id;
			}
		}

		return $this->network_sites;
	}

	/**
	 * Result of a cron step: the counters always move; the status and the code only while the row is still active (a pause
	 * pressed while the step was running is kept). Written code first: the status test of the next assignment sees the new status.
	 */
	private function save_pass($id, $exported, $status, $code){
		global $wpdb;
		$table_name = esc_sql($this->table_name);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET exported = %d, code = IF(status = 'active', %s, code), status = IF(status = 'active', %s, status), updated_at = %s WHERE id = %d AND (code IS NULL OR code <> %s)",
				$table_name,
				intval($exported),
				sanitize_text_field($code),
				sanitize_text_field($status),
				gmdate('Y-m-d H:i:s', time()),
				intval($id),
				'reset'
			)
		);
	}

	/**
	 * The key of the site was replaced after this step began (read from the table, not from the cache of the request).
	 *
	 * @return bool
	 */
	private function is_key_replaced(){
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'yespo_options'));
		$options = null === $raw ? array() : maybe_unserialize($raw);
		$key = is_array($options) ? (string) ($options['yespo_api_key'] ?? '') : '';

		return $key !== $this->started_with_key;
	}

	/**
	 * One value of yespo_options read from the table, not from the cache of the request.
	 *
	 * @param string $name    Key of yespo_options.
	 * @param mixed  $default Value when the key or the option is missing.
	 * @return mixed
	 */
	private function get_fresh_options_value($name, $default){
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'yespo_options'));
		$options = null === $raw ? array() : maybe_unserialize($raw);

		return is_array($options) && isset($options[$name]) ? $options[$name] : $default;
	}

}
