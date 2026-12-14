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

	/**
	 * Account of a key (GET /v1/account/info).
	 *
	 * @param string|null $api_key Key to ask with (a key that is being saved is not stored yet), null for the key of the
	 *                             current site: a 401 to the stored key puts the site idle (see Yespo_Site_State).
	 * @return array Result of Yespo_Api_Client::request().
	 */
	public function get_account_info( $api_key = null ) {
		$args = array(
			'timeout' => 30,
			'headers' => array( 'Content-Type' => null ),
		);

		if ( null !== $api_key ) {
			$args['options'] = array( 'yespo_api_key' => (string) $api_key );
		} else {
			$args['json_log']   = true;
			$args['remote_log'] = true;
		}

		$result = ( new Yespo_Api_Client() )->request( 'GET', self::YESPO_REMOTE_ESPUTNIK_URL, null, $args );

		if ( null === $api_key ) {
			Yespo_Site_State::set_unauthorized_from( $result );
		}

		return $result;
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

	/**
	 * Fetch and store the orgId of the account of the site when the site has a key and no orgId (absent or empty). The site
	 * is registered as the holder of the account in the registry (Multisite); the caller looks at the gate again: another site
	 * may hold the account.
	 *
	 * @return bool True when an orgId was stored.
	 */
	public function set_orgId() {
		$options = get_option( 'yespo_options', array() );

		if ( ! is_array( $options ) || empty( $options['yespo_api_key'] ) || ! empty( $options['yespo_orgId'] ) ) {
			return false;
		}

		// The key this run started with: a key saved while the request below is on its way is not touched.
		$started_with_key = (string) $options['yespo_api_key'];

		$result = $this->get_account_info();

		if ( 200 !== (int) $result['code'] || ! is_array( $result['body'] ) || empty( $result['body']['orgId'] ) ) {
			return false;
		}

		$org_id = sanitize_text_field( (string) $result['body']['orgId'] );

		if ( '' === $org_id || ! yespo_update_options_key( 'yespo_orgId', $org_id, $started_with_key ) ) {
			return false;
		}

		// A site that gets its orgId here (a 1.2.2 site, or a key saved without one) takes its account in the registry.
		Yespo_Account_Registry::register( 0, $org_id );

		return true;
	}

	/**
	 * The site starts again with a new account (a key of another account was saved): every export run of the site that is not
	 * completed is closed and none of them is continued. The cursors and the stored deactivation time live in yespo_options,
	 * which the key save replaces; the lock of the run and the pending state are dropped (the key save sets the pending state
	 * for the new account) and the deletes that waited to be sent to the old account; the real-time orders window starts again
	 * from now; the send pause of the old account is dropped (the retry jobs of the old account drop themselves when they run).
	 * The one place for what has to be forgotten about the old account.
	 *
	 * @return void
	 */
	public static function reset_run_state() {
		self::close_run_rows();
		Yespo_Export_Run::reset();
		Yespo_Contact::drop_pending_deletes();
		Yespo_Export_Orders::reset_window_cursor();
		Yespo_Send_Queue::clear_pause();
	}

	/**
	 * Close the rows of the export status table that are not completed. The rows become completed with the code "reset" (the
	 * exported count stays): an unfinished row of the old account would make the new run of the other kind wait for it, a
	 * stopped row would pause the new run and an error row would mark the new run as failed. Also used when a run starts, for
	 * rows that an earlier version left unfinished.
	 *
	 * @return void
	 */
	public static function close_run_rows() {
		global $wpdb;

		$table = esc_sql( $wpdb->prefix . 'yespo_export_status_log' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, code = %s, updated_at = %s WHERE export_type IN ('users', 'orders') AND status <> %s",
				$table,
				'completed',
				'reset',
				gmdate( 'Y-m-d H:i:s' ),
				'completed'
			)
		);
	}
}
