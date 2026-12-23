<?php

/**
 * Yespo
 *
 * @package   Yespo
 * @author    Yespo Omnichannel CDP <yespoplugin@yespo.io>
 * @copyright 2022 Yespo
 * @license   GPL 3.0+
 * @link      https://yespo.io/
 */

namespace Yespo\Backend;

use Yespo\Engine\Base;

/**
 * Activate and deactive method of the plugin and relates.
 */
class ActDeact extends Base {

	private static $wpdb;

	public function __construct() {
		global $wpdb;
		self::$wpdb = $wpdb;
	}

	/**
	 * Fired when the plugin is activated.
	 *
	 * In a network the plugin is activated one site at a time: a network activation is refused before anything is created,
	 * because every site has its own Yespo account and the plugin has to be set up on the site that uses it.
	 *
	 * @param bool|null $network_wide True if active in a multiste, false if classic site.
	 * @since 1.0.0
	 * @return void
	 */
	public static function activate( $network_wide ) {
		if ( \is_multisite() && $network_wide ) {
			$message = \esc_html__( 'Yespo cannot be activated for the whole network. Every site of a network has its own Yespo account: activate the plugin on each site that needs it (Plugins page of that site).', 'yespo-cdp' );

			// WP-CLI deactivates the plugin on the current site before it runs the activation hook of a network activation.
			if ( \defined( 'WP_CLI' ) && \WP_CLI ) {
				$message .= ' ' . \esc_html__( 'If the plugin was active on this site, activate it there again.', 'yespo-cdp' );
			}

			\wp_die(
				$message, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				\esc_html__( 'Network activation is not supported', 'yespo-cdp' ),
				array(
					'response'  => 403,
					'back_link' => true,
				)
			);
		}

		self::single_activate();
	}

	/**
	 * Fired when the plugin is deactivated.
	 *
	 * @param bool $network_wide True if WPMU superadmin uses
	 * "Network Deactivate" action, false if
	 * WPMU is disabled or plugin is
	 * deactivated on an individual blog.
	 * @since 1.0.0
	 * @return void
	 */
	public static function deactivate( bool $network_wide ) {
		if ( \is_multisite() && $network_wide ) {
			// An install that was network-activated before: every site of the network is deactivated.
			$site_ids = \get_sites(
				array(
					'number'     => 0,
					'fields'     => 'ids',
					'network_id' => \get_current_network_id(),
				)
			);

			foreach ( $site_ids as $site_id ) {
				\switch_to_blog( (int) $site_id );
				self::single_deactivate( false );
				\restore_current_blog();
			}

			return;
		}

		self::single_deactivate();
	}

	/**
	 * Upgrade procedure: stores the plugin version once it is newer than the stored one. Hooked on init from the main file, so
	 * every load compares them (a site that is updated and never opened in the admin gets the version too).
	 *
	 * @return void
	 */
	public static function upgrade_procedure() {
		$version = \strval( \get_option( 'yespo-version' ) );

		if ( !\version_compare( YESPO_VERSION, $version, '>' ) ) {
			return;
		}

		\update_option( 'yespo-version', YESPO_VERSION );
		\delete_option( YESPO_TEXTDOMAIN . '_fake-meta' );
	}

	/**
	 * Fired for the site the plugin is activated on.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private static function single_activate() {
		self::create_databases(self::$wpdb);
		self::upgrade_procedure();

		// A site that has data of an older version is migrated now; a new site just gets the data version.
		\Yespo\Integrations\Esputnik\Yespo_Migration::check();

		// The Yespo account of the site is registered and the changes made while the plugin was off are flagged; nothing is sent here.
		\Yespo\Integrations\Esputnik\Yespo_Act_Deact_Export::activate();

		// The real-time orders window starts from now: older changes are sent by the flags above and by the export below.
		\Yespo\Integrations\Esputnik\Yespo_Export_Orders::reset_window_cursor();

		// A site with a key exports what has no valid mark of the site again: the cron starts the run (it waits while a run is
		// open or paused, and while the data of the site is migrated).
		if (\Yespo\Integrations\Esputnik\Yespo_Site_State::has_key()) {
			\Yespo\Integrations\Esputnik\Yespo_Export_Run::set_pending();
		}

		// With the product sync on, the whole catalog is looked at again: changes made while the plugin was off are not known.
		\Yespo\Integrations\Products\Yespo_Products_Queue::add_catalog();

		// Clear the permalinks
		\flush_rewrite_rules();

	}

	/**
	 * Fired for the site the plugin is deactivated on (for every site on a network deactivation).
	 *
	 * @param bool $flush_rules Flush the rewrite rules (false inside the loop of a network deactivation: the plugin adds none).
	 * @since 1.0.0
	 * @return void
	 */
	private static function single_deactivate( $flush_rules = true ) {
		\Yespo\Integrations\Esputnik\Yespo_Act_Deact_Export::deactivate();

		if ( $flush_rules ) {
			// Clear the permalinks
			\flush_rewrite_rules();
		}
	}

	/** this code creates new table in database **/
	public static function create_databases($wpdb){

		require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
		$charset_collate = $wpdb->get_charset_collate();

		$table_name = $wpdb->prefix . 'yespo_contact_log';
		$sql = "CREATE TABLE IF NOT EXISTS $table_name (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			user_id varchar(255) NOT NULL,
			action varchar(255) NOT NULL,
			yespo INT NULL,
			log_date datetime NOT NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";
		dbDelta($sql);


		$table_name_order_log = $wpdb->prefix . 'yespo_order_log';
		$sql_order_log = "CREATE TABLE IF NOT EXISTS $table_name_order_log (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			order_id varchar(255) NOT NULL,
			action varchar(255) NOT NULL,
			status varchar(255) NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime default NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";
		dbDelta($sql_order_log);


		$table_export_name = $wpdb->prefix . 'yespo_export_status_log';
		$sqlExport = "CREATE TABLE IF NOT EXISTS $table_export_name (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			export_type varchar(255) NOT NULL,
			total varchar(255) NOT NULL,
			exported varchar(255) NOT NULL,
			status varchar(255) NOT NULL,
			code varchar(255) default NULL,
			updated_at datetime default NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";
		dbDelta($sqlExport);


		$table_yespo_queue = $wpdb->prefix . 'yespo_queue';
		$sqlQueue = "CREATE TABLE IF NOT EXISTS $table_yespo_queue (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			session_id varchar(255) NOT NULL,
			export_status varchar(255) default NULL,
			local_status varchar(255) default NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";
		dbDelta($sqlQueue);


		$table_yespo_queue_items = $wpdb->prefix . 'yespo_queue_items';
		$sqlQueueItems = "CREATE TABLE IF NOT EXISTS $table_yespo_queue_items (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			session_id varchar(255) default NULL,
			contact_id varchar(255) NOT NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";
		dbDelta($sqlQueueItems);


		$table_yespo_queue_orders = $wpdb->prefix . 'yespo_queue_orders';
		$sqlQueueOrders = "CREATE TABLE IF NOT EXISTS $table_yespo_queue_orders (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			yespo_status varchar(255) NOT NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";
		dbDelta($sqlQueueOrders);


		$table_yespo_curl_json = $wpdb->prefix . 'yespo_curl_json';
		$sqlOrdersJson = "CREATE TABLE IF NOT EXISTS $table_yespo_curl_json (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			text longtext default NULL,
			created_at datetime default NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";
		dbDelta($sqlOrdersJson);


		$table_yespo_auth = $wpdb->prefix . 'yespo_auth_log';
		$sqlYespoAuth = "CREATE TABLE IF NOT EXISTS $table_yespo_auth (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			api_key varchar(255) default NULL,
			response varchar(255) default NULL,
			time datetime default NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";
		dbDelta($sqlYespoAuth);


		$table_yespo_errors = $wpdb->prefix . 'yespo_errors';
		$sqlYespoErrors = "CREATE TABLE IF NOT EXISTS $table_yespo_errors (
			id mediumint(9) NOT NULL AUTO_INCREMENT,
			error varchar(255) default NULL,
			time datetime default NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";
		dbDelta($sqlYespoErrors);

		self::create_pending_deletes_table($wpdb);
		self::create_products_sync_table($wpdb);
		self::create_products_queue_table($wpdb);

	}

	/**
	 * Create the table of the deletions that wait to be sent to Yespo (dbDelta format: no IF NOT EXISTS, so that dbDelta
	 * reads the table name and compares an existing table).
	 *
	 * @param \wpdb       $wpdb   Database object.
	 * @param string|null $prefix Table prefix of another site of the network; null for the current site.
	 * @return void
	 */
	public static function create_pending_deletes_table($wpdb, $prefix = null){

		require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

		$table_name = ( null === $prefix ? $wpdb->prefix : $prefix ) . 'yespo_pending_deletes';
		$sql = "CREATE TABLE $table_name (
			type varchar(20) NOT NULL,
			external_id varchar(64) NOT NULL,
			code int(11) NOT NULL default 0,
			rev int(10) unsigned NOT NULL default 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (type,external_id)
		) " . $wpdb->get_charset_collate() . ";";
		dbDelta($sql);
	}

	/**
	 * Create the table of the product sync: one row per product, the state of its last send (dbDelta format: no IF NOT EXISTS,
	 * so that dbDelta reads the table name and compares an existing table; a second call changes nothing).
	 *
	 * @param \wpdb $wpdb Database object; the table gets the prefix of the current site.
	 * @return void
	 */
	public static function create_products_sync_table($wpdb){

		require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

		$table_name = $wpdb->prefix . 'yespo_products_sync';
		$sql = "CREATE TABLE $table_name (
			product_id bigint(20) unsigned NOT NULL,
			parent_id bigint(20) unsigned NOT NULL default 0,
			status varchar(20) NOT NULL default 'pending',
			payload_hash char(40) default NULL,
			tag_keys text default NULL,
			run_id bigint(20) unsigned NOT NULL default 0,
			retries tinyint(3) unsigned NOT NULL default 0,
			PRIMARY KEY  (product_id),
			KEY parent_id (parent_id),
			KEY run_status (run_id,status)
		) " . $wpdb->get_charset_collate() . ";";
		dbDelta($sql);
	}

	/**
	 * Create the table of the products that wait to be sent to Yespo (dbDelta format: no IF NOT EXISTS, so that dbDelta reads
	 * the table name and compares an existing table).
	 *
	 * @param \wpdb $wpdb Database object; the table gets the prefix of the current site.
	 * @return void
	 */
	public static function create_products_queue_table($wpdb){

		require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

		$table_name = $wpdb->prefix . 'yespo_products_queue';
		$sql = "CREATE TABLE $table_name (
			product_id bigint(20) unsigned NOT NULL,
			rev int(10) unsigned NOT NULL default 1,
			queued_at datetime NOT NULL,
			PRIMARY KEY  (product_id),
			KEY queued_at (queued_at)
		) " . $wpdb->get_charset_collate() . ";";
		dbDelta($sql);
	}

}
