<?php

/**
 * Yespo
 *
 * Fired when the plugin is uninstalled.
 *
 * When populating this file, consider the following flow
 * of control:
 *
 * - This method should be static
 * - Check if the $_REQUEST content actually is the plugin name
 * - Run an admin referrer check to make sure it goes through authentication
 * - Verify the output of $_GET makes sense
 * - Repeat with other user roles. Best directly by using the links/query string parameters.
 * - Repeat things for multisite. Once for a single site in the network, once sitewide.
 *
 * @package   Yespo
 * @author    Yespo Omnichannel CDP <yespoplugin@yespo.io>
 * @copyright 2022 Yespo
 * @license   GPL 3.0+
 * @link      https://yespo.io/
 */

// If uninstall not called from WordPress, then exit.
if ( !defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/*
 * The plugin classes are not loaded here: everything is done with WordPress functions and $wpdb, with literal names.
 * Nothing is sent to Yespo.
 */

/**
 * Loop for uninstall: every site of the current network (archived, spam and deleted sites that are not dropped yet
 * included), then the data that is shared by the network, once.
 *
 * @return void
 */
function yespo_uninstall_multisite() {
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions
	}

	if ( is_multisite() ) {
		$site_ids = get_sites(
			array(
				'number'     => 0,
				'fields'     => 'ids',
				'network_id' => get_current_network_id(),
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );

			try {
				yespo_uninstall();
			} finally {
				restore_current_blog();
			}
		}

		yespo_uninstall_users();
		yespo_uninstall_network();

		return;
	}

	yespo_uninstall();
	yespo_uninstall_users();
}

/**
 * What happens on uninstallation of a site (the current one: on a network the loop has switched to it).
 *
 * @global wpdb $wpdb
 * @return void
 */
function yespo_uninstall() { // phpcs:ignore
	global $wpdb;

	$prefix = $wpdb->prefix;

	$tables = array(
		'yespo_contact_log',
		'yespo_order_log',
		'yespo_export_status_log',
		'yespo_queue',
		'yespo_queue_items',
		'yespo_queue_orders',
		'yespo_curl_json',
		'yespo_auth_log',
		'yespo_removed_users',
		'yespo_errors',
		'yespo_pending_deletes',
		'yespo_products_sync',
		'yespo_products_queue',
	);

	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $prefix . $table ) );
	}

	// Order meta of both order storages (the posts and the orders table), in chunks. The flag of the orders of a deleted or erased
	// customer (yespo_removed_customer) is not listed on purpose: it is a privacy marker and stays after the plugin is removed.
	$order_meta_keys = array(
		'sent_order_to_yespo',
		'yespo_order_time',
		'yespo_customer_removed',
		'yespo_bad_request',
		'yespo_change_pending',
	);

	foreach ( array( $prefix . 'postmeta', $prefix . 'wc_orders_meta' ) as $meta_table ) {
		if ( yespo_uninstall_table_exists( $meta_table ) ) {
			yespo_uninstall_delete_order_meta( $meta_table, $order_meta_keys );
		}
	}

	// Pending and finished jobs of the plugin in the Action Scheduler tables of the site (they hold the retry and migration jobs).
	yespo_uninstall_action_scheduler( $prefix );

	// Options of the site; the lock of the network step is an option of the main site.
	$options = array(
		'yespo_options',
		'yespo-version',
		'yespo_db_version',
		'yespo_site_state',
		'yespo_send_pause',
		'yespo_reexport_pending',
		'yespo_export_lock',
		'yespo_export_tick',
		'yespo_pending_delete_lock',
		'yespo_export_last_run',
		'yespo_orders_window_since',
		'yespo_migration_state',
		'yespo_migration_lock',
		'yespo_network_migration_lock',
		'yespo_product_sync',
		'yespo_products_rate_window',
		'yespo_products_queue_lock',
		'yespo_products_queue_state',
	);

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Options with a variable part: the attempt counters of the retry jobs, the transients of the plugin and the translation notice
	// options that versions up to 1.3.1 stored (the hidden flag and one per locale).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'yespo_send_attempt_' ) . '%',
			$wpdb->esc_like( '_transient_yespo_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_yespo_' ) . '%',
			$wpdb->esc_like( 'i18n_notice_yespo-cdp_' ) . '%'
		)
	);

	foreach ( (array) $names as $name ) {
		delete_option( $name );
	}

	foreach ( array( 'yespo_export_data_cron', 'yespo_script_cron_event', 'yespo_remove_old_logs' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	// Capabilities that version 1.2.2 added to the roles.
	$caps = array(
		'create_plugins',
		'read_demo',
		'read_private_demoes',
		'edit_demo',
		'edit_demoes',
		'edit_private_demoes',
		'edit_published_demoes',
		'edit_others_demoes',
		'publish_demoes',
		'delete_demo',
		'delete_demoes',
		'delete_private_demoes',
		'delete_published_demoes',
		'delete_others_demoes',
		'manage_demoes',
	);

	$roles = wp_roles();

	foreach ( array_keys( $roles->roles ) as $role ) {
		foreach ( $caps as $cap ) {
			if ( isset( $roles->roles[ $role ]['capabilities'][ $cap ] ) ) {
				$roles->remove_cap( $role, $cap );
			}
		}
	}

	// Log files, the web push service worker (the uploads folder of the site, which differs on a network).
	$upload_dir = wp_upload_dir( null, false );

	if ( ! empty( $upload_dir['basedir'] ) ) {
		yespo_delete_directory_recursive( trailingslashit( $upload_dir['basedir'] ) . 'yespo-cdp' );
	}
}

/**
 * User meta of the plugin. The user tables are shared by the network, so this runs once, after the loop over the sites:
 * the 1.2.2 keys and the per-site keys "{prefix}yespo_contact", "{prefix}yespo_change_pending" and
 * "{prefix}yespo_product_sync_notice" of every site, also of sites that no longer exist.
 *
 * @global wpdb $wpdb
 * @return void
 */
function yespo_uninstall_users() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->usermeta} WHERE meta_key IN (%s, %s, %s)",
			'yespo_contact_id',
			'yespo_bad_request',
			'user_auth_label'
		)
	);

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->usermeta} WHERE ( meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s ) AND meta_key REGEXP %s",
			'%' . $wpdb->esc_like( 'yespo_contact' ),
			'%' . $wpdb->esc_like( 'yespo_change_pending' ),
			'%' . $wpdb->esc_like( 'yespo_product_sync_notice' ),
			'^' . preg_quote( $wpdb->base_prefix, '/' ) . '([0-9]+_)?yespo_(contact|change_pending|product_sync_notice)$'
		)
	);

	if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
		wp_cache_flush_group( 'user_meta' );
	} else {
		wp_cache_flush();
	}
}

/**
 * Data of the network: the account registry and the update markers (network options), and the tables of sites that were
 * deleted without the plugin cleaning them (the plugin was not active there, or the site was removed by hand).
 *
 * @global wpdb $wpdb
 * @return void
 */
function yespo_uninstall_network() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$keys = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT meta_key FROM {$wpdb->sitemeta} WHERE site_id = %d AND ( meta_key LIKE %s OR meta_key IN (%s, %s, %s) )",
			get_current_network_id(),
			$wpdb->esc_like( 'yespo_account_' ) . '%',
			'yespo_network_version',
			'yespo_network_active_sites',
			'yespo_network_step_progress'
		)
	);

	foreach ( (array) $keys as $key ) {
		delete_network_option( get_current_network_id(), $key );
	}

	$names = array(
		'yespo_contact_log',
		'yespo_order_log',
		'yespo_export_status_log',
		'yespo_queue',
		'yespo_queue_items',
		'yespo_queue_orders',
		'yespo_curl_json',
		'yespo_auth_log',
		'yespo_removed_users',
		'yespo_errors',
		'yespo_pending_deletes',
		'yespo_products_sync',
		'yespo_products_queue',
	);

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', '%' . $wpdb->esc_like( 'yespo_' ) . '%' ) );

	$pattern = '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '([0-9]+)_(' . implode( '|', $names ) . ')$/';

	foreach ( (array) $tables as $table ) {
		if ( ! preg_match( $pattern, $table, $found ) ) {
			continue;
		}

		// A site that exists (also one of another network) keeps its tables, and so does a site whose own tables are still there.
		if ( get_site( (int) $found[1] ) || yespo_uninstall_table_exists( $wpdb->base_prefix . (int) $found[1] . '_options' ) ) {
			continue;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}
}

/**
 * Delete the jobs of the plugin (hooks "yespo_*") with their log rows from the Action Scheduler tables of a site.
 * Plain SQL: the tables are those of the site the loop has switched to, whether or not Action Scheduler is loaded.
 *
 * @global wpdb $wpdb
 * @param string $prefix Table prefix of the site.
 * @return void
 */
function yespo_uninstall_action_scheduler( $prefix ) {
	global $wpdb;

	$actions = $prefix . 'actionscheduler_actions';

	if ( ! yespo_uninstall_table_exists( $actions ) ) {
		return;
	}

	$hook = $wpdb->esc_like( 'yespo_' ) . '%';

	if ( yespo_uninstall_table_exists( $prefix . 'actionscheduler_logs' ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE l FROM %i l INNER JOIN %i a ON a.action_id = l.action_id WHERE a.hook LIKE %s', $prefix . 'actionscheduler_logs', $actions, $hook ) );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE hook LIKE %s', $actions, $hook ) );

	// A group of the plugin goes when no job uses it any more.
	if ( yespo_uninstall_table_exists( $prefix . 'actionscheduler_groups' ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE slug IN ( %s, %s ) AND group_id NOT IN ( SELECT group_id FROM %i )', $prefix . 'actionscheduler_groups', 'yespo', 'yespo-products', $actions ) );
	}
}

/**
 * Delete order meta rows by key from one meta table, in chunks (a shop can have millions of rows).
 *
 * @global wpdb $wpdb
 * @param string   $table Meta table.
 * @param string[] $keys  Meta keys.
 * @return void
 */
function yespo_uninstall_delete_order_meta( $table, $keys ) {
	global $wpdb;

	$list = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );

	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the IN list holds %s placeholders only
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE meta_key IN ({$list}) LIMIT 5000", array_merge( array( $table ), $keys ) ) );
	} while ( is_int( $deleted ) && $deleted >= 5000 );
}

/**
 * @global wpdb $wpdb
 * @param string $table Table name with the prefix.
 * @return bool
 */
function yespo_uninstall_table_exists( $table ) {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * Delete a folder with its content (a link is removed, not followed).
 *
 * @param string $dir Folder.
 * @return void
 */
function yespo_delete_directory_recursive( $dir ) {
	if ( is_link( $dir ) ) {
		@unlink( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		return;
	}

	if ( ! is_dir( $dir ) ) {
		return;
	}

	$entries = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

	// An unreadable folder is left as it is.
	if ( false === $entries ) {
		return;
	}

	foreach ( array_diff( $entries, array( '.', '..' ) ) as $item ) {
		$path = $dir . DIRECTORY_SEPARATOR . $item;

		if ( is_dir( $path ) && ! is_link( $path ) ) {
			yespo_delete_directory_recursive( $path );
		} else {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
	}

	@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
}

yespo_uninstall_multisite();
