<?php

namespace Yespo\Integrations\Esputnik;

/**
 * What happens to the data of a site while the plugin is off, and the cron events of the site.
 *
 * - Deactivation of a connected site writes the time to yespo_options (yespo_plugin_deactivated_unix and
 *   yespo_plugin_deactivated_datetime, as 1.2.2), clears the cron events and turns the pending retry jobs of the site into
 *   "change not sent" flags. A site without a key stores nothing.
 * - Activation registers the site as the holder of its Yespo account (Multisite). When the account is held by another site
 *   nothing is flagged and the stored time is dropped. Otherwise the customers and orders changed since the stored time are
 *   flagged (see Yespo_Change_Flags); the flags are sent by the export cron, so the activation makes no Yespo request.
 *   A connected site that has no orgId yet keeps the stored time: the export cron flags the changes once the orgId is saved.
 * - The cron events exist only while the site has a key.
 *
 * The class has no constructor: Initialize may instantiate it on every request.
 */
class Yespo_Act_Deact_Export
{
	// Tables the plugin creates on every site it is activated on (without the blog prefix).
	const TABLES = array(
		'yespo_contact_log',
		'yespo_order_log',
		'yespo_export_status_log',
		'yespo_queue',
		'yespo_queue_items',
		'yespo_queue_orders',
		'yespo_curl_json',
		'yespo_auth_log',
		'yespo_errors',
		'yespo_pending_deletes',
		'yespo_products_sync',
		'yespo_products_queue',
	);

	// Tables of earlier versions that nothing creates, reads or writes any more: dropped by the step that retires them, and
	// with the tables of a deleted site (a site that was never updated still has them).
	const LEGACY_TABLES = array(
		'yespo_removed_users',
	);

	// Cron events of a site that has a key: hook => recurrence.
	const CRON_EVENTS = array(
		'yespo_export_data_cron'  => 'every_minute',
		'yespo_script_cron_event' => 'hourly',
		'yespo_remove_old_logs'   => 'daily',
	);

	public static function activate() {
		// The account of the site is held by another site of the network: no changes are flagged for it.
		if (is_multisite() && Yespo_Marks::get_org_id() !== '' && !Yespo_Account_Registry::register(get_current_blog_id())) {
			self::remove_deactivation_time();
			return;
		}

		self::catch_up();
	}

	public static function deactivate() {
		self::clear_cron();

		if (Yespo_Site_State::has_key()) {
			$options = get_option('yespo_options');

			// A time that is still stored (the changes since then are not flagged yet) stays: it covers the earlier period too.
			if (!isset($options['yespo_plugin_deactivated_unix'], $options['yespo_plugin_deactivated_datetime'])) {
				yespo_change_options(array(
					'yespo_plugin_deactivated_unix' => time(),
					'yespo_plugin_deactivated_datetime' => gmdate('Y-m-d H:i:s'),
				), array(), isset($options['yespo_api_key']) ? (string) $options['yespo_api_key'] : '');
			}
		}

		(new Yespo_Send_Queue())->release_pending_jobs();

		// The pending deletes stay in their table; the export cron sends them once the plugin is active again.
		Yespo_Pending_Deletes::unschedule();

		// The queued products stay in their table; the activation queues them and the catalog again.
		\Yespo\Integrations\Products\Yespo_Products_Queue::unschedule();
	}

	/**
	 * Flag the customers and orders changed since the plugin was deactivated, once the site has a key and an orgId. The
	 * stored time is removed when the flags are set.
	 *
	 * @return bool True when the flags were set.
	 */
	public static function catch_up() {
		$options = get_option('yespo_options');

		if (!is_array($options) || !isset($options['yespo_plugin_deactivated_unix'], $options['yespo_plugin_deactivated_datetime'])) {
			return false;
		}

		if (empty($options['yespo_api_key']) || Yespo_Marks::get_org_id() === '') {
			return false;
		}

		if (!Yespo_Change_Flags::flag_changes_since((int) $options['yespo_plugin_deactivated_unix'], sanitize_text_field($options['yespo_plugin_deactivated_datetime']))) {
			return false;
		}

		self::remove_deactivation_time();

		return true;
	}

	/**
	 * The account of the site is held by another site of the network (the site has just got its orgId): the stored
	 * deactivation time is dropped and nothing is flagged, as on an activation that finds the account taken.
	 *
	 * @return bool True when the account is taken.
	 */
	public static function drop_deactivation_time_if_taken() {
		if (!is_multisite() || !Yespo_Account_Registry::is_taken_by_other(get_current_blog_id())) {
			return false;
		}

		self::remove_deactivation_time();

		return true;
	}

	/**
	 * Schedule the cron events of the site when it has a key and clear them when it has none (nothing is sent without a key).
	 * Runs on every load of the site.
	 *
	 * @return void
	 */
	public static function reconcile_cron() {
		if (Yespo_Site_State::has_key()) {
			foreach (self::CRON_EVENTS as $hook => $recurrence) {
				if (!wp_next_scheduled($hook)) {
					wp_schedule_event(time(), $recurrence, $hook);
				}
			}

			return;
		}

		self::clear_cron(true);
	}

	/**
	 * Clear the cron events of the current site.
	 *
	 * @param bool $only_scheduled Skip a hook that has no event (no write to the cron option).
	 * @return void
	 */
	public static function clear_cron($only_scheduled = false) {
		foreach (array_keys(self::CRON_EVENTS) as $hook) {
			if (!$only_scheduled || wp_next_scheduled($hook)) {
				wp_clear_scheduled_hook($hook);
			}
		}
	}

	private static function remove_deactivation_time() {
		$options = get_option('yespo_options');

		if (!is_array($options) || (!isset($options['yespo_plugin_deactivated_unix']) && !isset($options['yespo_plugin_deactivated_datetime']))) {
			return;
		}

		yespo_remove_options_keys(array('yespo_plugin_deactivated_unix', 'yespo_plugin_deactivated_datetime'), isset($options['yespo_api_key']) ? (string) $options['yespo_api_key'] : '');
	}
}
