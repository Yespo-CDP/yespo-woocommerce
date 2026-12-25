<?php

namespace Yespo\Integrations\Esputnik;

use Yespo\Integrations\Webtracking\Yespo_Logger;

/**
 * Moves the data of a site (and of the network) from the layout of version 1.2.2 to the current one.
 *
 * - The data version of the site is compared on every load of the site (front, admin, cron, AJAX), so a site nobody opens
 *   in the admin and a plugin updated by copying files are migrated as well. Nothing depends on the plugin upgrader.
 * - The quick steps run at once: missing tables, unused capabilities, columns of 1.2.2. The order marks go to Action
 *   Scheduler batches (one batch is a filterable number of orders, "yespo_migration_batch_size"): the marks that the order
 *   storage of 1.2.2 left in the post meta of the placeholder posts move to the orders table, the 1.2.2 marks "true" become
 *   the orgId of the account (orders that Yespo rejected are not converted), the data of rejected orders is removed.
 *   A site without WooCommerce, or with no order to convert, is migrated at once.
 * - While the site migrates only the export waits (see is_pending()); sends of single changes work as usual.
 * - Multisite: the network step runs once, before the first site migrates: the unused user meta is removed, the sites that
 *   have an orgId are registered in the account registry (the lowest blog id keeps an account that two sites share) and the
 *   list of sites for the Network Admin notice is stored.
 * - When a site that has a key is migrated, a "re-export pending" option is stored and one more action of the batch hook is
 *   queued: it makes the first step of the export at once (the export cron goes on from it and would start it by itself at its
 *   next run).
 * - A lock (an option that holds the time it expires) keeps two requests from migrating the same site, or the network, at once.
 * - Every change of the data layout is a step of the registry STEPS: the key is a version (up to four parts), the steps run in
 *   the order of the keys and the key of the last finished step is the data version of the site. The step '1.3.1' is all of
 *   the above (the legacy step: the export waits for it, the re-export follows, the network step is its part). A step of the
 *   kind "ddl" is one idempotent change that runs at once, neither pauses the export nor triggers a re-export; when it fails,
 *   the version stays, one line goes to the local log and the next attempt waits (the time is kept in the migration state), so
 *   the database is not asked for it on every page view. A site that is on a higher version than a step skips the step. A
 *   bounded step of the kind "data" (the move of the pending contact deletes) runs and fails in the same way.
 *
 * The class has no constructor: Initialize may instantiate it on every request.
 */
class Yespo_Migration
{
	// Version of the data layout the migration produces (the key of the last step of STEPS); the stored version of a site is
	// compared with it.
	const DATA_VERSION = '1.4.0.4';

	// Key of the legacy step: the migration of the layout of version 1.2.2 (order marks, network step, re-export). Its version
	// is what the network version and the progress of the network step hold; DATA_VERSION is never used for them.
	const LEGACY_VERSION = '1.3.1';

	// Kinds of a step: "ddl" runs at once and is idempotent, "data" works in Action Scheduler batches or, when its work is
	// bounded, at once as well. A step that runs at once names its method ("run").
	const KIND_DDL  = 'ddl';
	const KIND_DATA = 'data';

	/**
	 * The registry of the steps, in the order of the keys (a new key is always the highest). A step declares its kind, whether
	 * the export waits while it is pending and whether it triggers the re-export; a step that runs at once names its method.
	 */
	const STEPS = array(
		'1.3.1'   => array(
			'kind'          => self::KIND_DATA,
			'pauses_export' => true,
			'reexport'      => true,
		),
		'1.4.0.1' => array(
			'kind'          => self::KIND_DDL,
			'pauses_export' => false,
			'reexport'      => false,
			'run'           => 'step_drop_removed_users_table',
		),
		'1.4.0.2' => array(
			'kind'          => self::KIND_DDL,
			'pauses_export' => false,
			'reexport'      => false,
			'run'           => 'step_create_products_sync_table',
		),
		'1.4.0.3' => array(
			'kind'          => self::KIND_DDL,
			'pauses_export' => false,
			'reexport'      => false,
			'run'           => 'step_create_products_queue_table',
		),
		'1.4.0.4' => array(
			'kind'          => self::KIND_DATA,
			'pauses_export' => false,
			'reexport'      => false,
			'run'           => 'step_move_contact_deletes',
		),
	);

	// Seconds a failed step waits before the next attempt: after the first, the second, the third and every later failure.
	const STEP_BACKOFF = array( 60, 300, 900, 3600 );

	// Site option: data version of the site. Network option (sitemeta): data version of the network.
	const DB_VERSION_OPTION      = 'yespo_db_version';
	const NETWORK_VERSION_OPTION = 'yespo_network_version';

	// Site option: progress of the migration (phase, orgId captured at the start of the order marks, cursor, time) and, while a
	// "ddl" step or the start of the legacy step keeps failing, the key of that step (failed_step), the failed attempts in a
	// row (failed_attempts) and the time of the next attempt (retry_at).
	const STATE_OPTION = 'yespo_migration_state';

	// Site option: the full export of the site has to start again (the time the migration ended).
	const REEXPORT_OPTION = 'yespo_reexport_pending';

	// Network option: sites that have WooCommerce and a key while the plugin is network-active.
	const NETWORK_SITES_OPTION = 'yespo_network_active_sites';

	// Locks: an option of the site, and an option of the main site for the network step (sitemeta has no unique key).
	const LOCK_OPTION         = 'yespo_migration_lock';
	const NETWORK_LOCK_OPTION = 'yespo_network_migration_lock';

	// Seconds a lock lives when its owner dies.
	const LOCK_TTL = 600;

	// Action Scheduler hook and group of a batch.
	const BATCH_HOOK  = 'yespo_migration_batch';
	const BATCH_GROUP = 'yespo';

	// Orders per batch.
	const BATCH_SIZE = 1000;

	// Failed batches in a row after which the phase is given up.
	const MAX_ERRORS = 5;

	// Order mark of 1.2.2 and the key that Yespo's rejection was stored under.
	const LEGACY_MARK = 'true';

	// Capabilities that version 1.2.2 added to the roles of every site and that nothing uses.
	const DEMO_CAPS = array(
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

	// User meta of 1.2.2 that nothing reads any more.
	const UNUSED_USER_META = array(
		'yespo_bad_request',
		'user_auth_label',
	);

	const PHASE_HPOS    = 'hpos';
	const PHASE_MARKS   = 'marks';
	const PHASE_CLEANUP = 'cleanup';

	// Network option: progress of the network step (last handled blog id, sites for the Network Admin notice so far, data
	// version, start time); it lives while the step is under way.
	const NETWORK_PROGRESS_OPTION = 'yespo_network_step_progress';

	// Sites one request handles in the network step (the filter yespo_network_step_sites changes it), and the seconds after
	// which the request stops taking sites (the site it is on is finished).
	const NETWORK_STEP_SITES   = 100;
	const NETWORK_STEP_SECONDS = 15;

	/**
	 * Locks held by this request: option name => the stored value and the number of switched sites when it was taken.
	 *
	 * @var array<string, array{value: string, depth: int}>
	 */
	private static $locks = array();

	/**
	 * The version check, on every load of the site (init, after Action Scheduler started). Starts the migration of the site
	 * or, when it is under way, makes sure its next batch is queued.
	 *
	 * @return void
	 */
	public static function check() {
		if ( wp_installing() ) {
			return;
		}

		$version = self::get_stored_version( false );

		if ( ! self::has_pending_step( $version ) ) {
			return;
		}

		$depth = count( $GLOBALS['_wp_switched_stack'] ?? array() );
		$key   = self::LEGACY_VERSION;

		// The work below runs inside a page load: an exception (another plugin's hook, an object cache) must not take the site
		// down.
		try {
			if ( self::is_step_pending( self::LEGACY_VERSION, $version ) ) {
				$state = self::read_state( false );

				if ( ! empty( $state ) ) {
					self::resume( $state );
				} else {
					self::start();
				}

				// The legacy step is under way (the batches go on) or could not start: the steps after it wait.
				if ( self::is_step_pending( self::LEGACY_VERSION, self::get_stored_version( false ) ) ) {
					return;
				}
			}

			// An exception that comes before the loop of the steps counts for the last step.
			$key = self::DATA_VERSION;
			self::run_steps( $key );
		} catch ( \Throwable $e ) {
			self::handle_exception( $e, $key, $depth );
		}
	}

	/**
	 * Does a pending step make the export wait: the current site has a step that is not finished and that declares it. A step
	 * that only changes the schema never does.
	 *
	 * @return bool
	 */
	public static function is_pending() {
		$version = self::get_stored_version( false );

		foreach ( self::STEPS as $key => $step ) {
			if ( $step['pauses_export'] && self::is_step_pending( $key, $version ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Number of orders in a batch.
	 *
	 * @return int
	 */
	public static function get_batch_size() {
		/**
		 * Number of orders the migration handles in one Action Scheduler batch.
		 *
		 * @param int $size Default 1000.
		 */
		return max( 1, (int) apply_filters( 'yespo_migration_batch_size', self::BATCH_SIZE ) );
	}

	/**
	 * Action Scheduler handler: one batch of the order steps of the current site.
	 *
	 * @return void
	 */
	public static function run_batch() {
		if ( ! self::is_pending() ) {
			// The migration is over: this is the action queued by complete(), the export starts now.
			self::start_export();
			return;
		}

		// A request that holds the lock goes on or queues the next batch itself; the next load of the site queues one otherwise.
		if ( ! self::acquire_lock( self::LOCK_OPTION, false ) ) {
			return;
		}

		try {
			$state = self::read_state( true );

			if ( empty( $state ) ) {
				return;
			}

			if ( ! class_exists( 'WooCommerce' ) ) {
				self::complete( true );
				return;
			}

			try {
				$result = self::run_phase( $state, self::get_batch_size() );
			} catch ( \Throwable $e ) {
				// An exception counts as a failed batch: it is retried later and the phase is given up after repeated failures.
				self::log_error( 'the phase ' . $state['phase'] . ' failed: ' . $e->getMessage() );
				$result = 'error';
			}

			if ( 'wait' === $result ) {
				self::save_state( $state );
				return;
			}

			if ( 'error' === $result ) {
				$state['errors'] = (int) $state['errors'] + 1;

				if ( $state['errors'] >= self::MAX_ERRORS ) {
					self::log_error( 'the phase ' . $state['phase'] . ' is given up after ' . self::MAX_ERRORS . ' failed batches' );
					$result = 'done';
				} else {
					self::save_state( $state );
					self::schedule_batch( 300, true );
					return;
				}
			}

			if ( 'more' === $result ) {
				// Failed batches only count in a row.
				$state['errors'] = 0;
			}

			if ( 'done' === $result ) {
				$state['errors'] = 0;
				$state['cursor'] = 0;

				if ( self::PHASE_HPOS === $state['phase'] ) {
					$state['phase'] = self::PHASE_MARKS;
				} elseif ( self::PHASE_MARKS === $state['phase'] ) {
					$state['phase'] = self::PHASE_CLEANUP;
				} else {
					self::complete( true );
					return;
				}
			}

			self::save_state( $state );
			self::schedule_batch( 0, true );
		} finally {
			self::release_lock( self::LOCK_OPTION, false );
		}
	}

	/**
	 * Network Admin notice: the plugin is network-activated, so every site has to get its own activation.
	 * Lists the sites that have WooCommerce and a key, as the network step stored them.
	 *
	 * @return void
	 */
	public static function render_network_notice() {
		if ( ! is_multisite() || ! current_user_can( 'manage_network_plugins' ) ) {
			return;
		}

		$network_active = get_site_option( 'active_sitewide_plugins', array() );

		if ( ! is_array( $network_active ) || ! isset( $network_active[ plugin_basename( YESPO_PLUGIN_ABSOLUTE ) ] ) ) {
			return;
		}

		$list = get_site_option( self::NETWORK_SITES_OPTION, array() );
		$rows = array();

		foreach ( is_array( $list ) ? $list : array() as $blog_id ) {
			if ( ! get_site( (int) $blog_id ) ) {
				continue;
			}

			$rows[] = sprintf(
				'<li><a href="%1$s">%2$s</a> (ID %3$d)</li>',
				esc_url( get_admin_url( (int) $blog_id, 'plugins.php' ) ),
				esc_html( (string) get_blog_option( (int) $blog_id, 'blogname' ) ),
				(int) $blog_id
			);
		}

		if ( empty( $rows ) ) {
			return;
		}

		echo '<div class="notice notice-warning"><p><strong>Yespo CDP</strong><br>';
		echo esc_html__( 'The plugin is network-activated, but every site of the network has its own Yespo account and the plugin sends data per site. Network-deactivate the plugin, then activate it on each of the sites below. Changes made while the plugin is deactivated are sent after it is activated on the site.', 'yespo-cdp' );
		echo '</p><ul>';
		echo wp_kses(
			implode( '', $rows ),
			array(
				'li' => array(),
				'a'  => array( 'href' => array() ),
			)
		);
		echo '</ul></div>';
	}

	/**
	 * The migration of the site has not started: do the network step, the quick steps and either finish at once or queue the
	 * order batches.
	 *
	 * @return void
	 */
	private static function start() {
		// A start that ended in an exception waits before the next attempt.
		if ( self::get_retry_time( false ) > time() || ! self::acquire_lock( self::LOCK_OPTION, false ) ) {
			return;
		}

		try {
			// Another request may have finished the migration meanwhile: the version is read from the database.
			if ( ! self::is_pending_fresh() || ! empty( self::read_state( true ) ) || self::get_retry_time( true ) > time() ) {
				return;
			}

			// The registry first: a site migrates only once the account of every site is registered (the lowest blog id wins).
			if ( ! self::network_step() ) {
				return;
			}

			self::quick_steps();

			if ( ! class_exists( 'WooCommerce' ) || ! ( new Yespo_Send_Queue() )->can_queue() || ! self::has_order_work() ) {
				self::complete();
				return;
			}

			// The account the 1.2.2 marks belong to is the one the site has now; a site without an orgId captures it in the
			// marks phase.
			$org_id = self::read_org_id_fresh();

			if ( '' !== $org_id ) {
				// The site takes its account in the registry unless another site holds it.
				Yespo_Account_Registry::register();
			}

			self::save_state(
				array(
					'phase'   => self::PHASE_HPOS,
					'org_id'  => $org_id,
					'cursor'  => 0,
					'started' => time(),
					'errors'  => 0,
				)
			);

			self::schedule_batch( 0, false );
		} finally {
			self::release_lock( self::LOCK_OPTION, false );
		}
	}

	/**
	 * The migration is under way: queue the next batch when none is queued (a lost job, a batch that waited for the orgId).
	 *
	 * @param array $state Stored state.
	 * @return void
	 */
	private static function resume( $state ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			// WooCommerce was switched off meanwhile: there are no orders to convert.
			if ( self::acquire_lock( self::LOCK_OPTION, false ) ) {
				try {
					self::complete();
				} finally {
					self::release_lock( self::LOCK_OPTION, false );
				}
			}

			return;
		}

		if ( ! ( new Yespo_Send_Queue() )->can_queue() ) {
			return;
		}

		// The marks wait for the orgId of a site that has a key: the cron of the site fetches it, then the next load queues the batch.
		if ( self::PHASE_MARKS === $state['phase'] && Yespo_Site_State::has_key() && '' === self::read_org_id_fresh() ) {
			return;
		}

		if ( ! self::has_pending_batch() ) {
			self::schedule_batch( 0, false );
		}
	}

	/**
	 * Steps that need no batches: missing tables, unused capabilities, columns of 1.2.2, user meta of a single site.
	 *
	 * @return void
	 */
	private static function quick_steps() {
		self::create_missing_tables();
		self::remove_demo_caps();
		( new Yespo_Logging_Data() )->remove_contact_log_column();

		if ( ! is_multisite() ) {
			self::remove_unused_user_meta();
		}
	}

	/**
	 * Create the plugin tables the site lacks (sites of a network-activated 1.2.2, sites created after the update).
	 *
	 * @return void
	 */
	private static function create_missing_tables() {
		global $wpdb;

		foreach ( Yespo_Act_Deact_Export::TABLES as $table ) {
			if ( ! self::table_exists( $wpdb->prefix . $table ) ) {
				\Yespo\Backend\ActDeact::create_databases( $wpdb );
				return;
			}
		}
	}

	/**
	 * Remove the capabilities of 1.2.2 from every role of the site.
	 *
	 * @return void
	 */
	private static function remove_demo_caps() {
		$roles = wp_roles();

		foreach ( array_keys( $roles->roles ) as $role ) {
			foreach ( self::DEMO_CAPS as $cap ) {
				if ( isset( $roles->roles[ $role ]['capabilities'][ $cap ] ) ) {
					$roles->remove_cap( $role, $cap );
				}
			}
		}
	}

	/**
	 * Delete the user meta of 1.2.2 that nothing reads (the user table is shared by the network).
	 *
	 * @return void
	 */
	private static function remove_unused_user_meta() {
		global $wpdb;

		// phpcs:ignore WordPress.DB
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key IN (%s, %s)", self::UNUSED_USER_META[0], self::UNUSED_USER_META[1] ) );

		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'user_meta' );
		}
	}

	/**
	 * Does the site have order meta to move or convert.
	 *
	 * @return bool
	 */
	private static function has_order_work() {
		global $wpdb;

		$prefix  = $wpdb->get_blog_prefix();
		$storage = Yespo_Marks::get_order_storage();

		list( $table ) = Yespo_Marks::get_meta_tables( Yespo_Send_Queue::TYPE_ORDER, 0 )[0];

		if ( self::table_exists( $table ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE meta_key = %s AND meta_value = %s LIMIT 1', $table, Yespo_Marks::ORDER_KEY, self::LEGACY_MARK ) );

			if ( null !== $found ) {
				return true;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE meta_key = %s LIMIT 1', $table, Yespo_Errors::BAD_REQUEST ) );

			if ( null !== $found ) {
				return true;
			}
		}

		if ( ! $storage['hpos'] ) {
			return false;
		}

		// Version 1.2.2 kept the marks in the post meta even when the orders table is the order storage.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE meta_key IN (%s, %s) LIMIT 1', $prefix . 'postmeta', Yespo_Marks::ORDER_KEY, Yespo_Errors::BAD_REQUEST ) );

		return null !== $found;
	}

	/**
	 * Run one batch of the current phase.
	 *
	 * @param array $state Stored state, changed by the phase (cursor, captured orgId).
	 * @param int   $size  Orders per batch.
	 * @return string 'more' (run the phase again), 'done' (next phase), 'wait' (no orgId yet) or 'error'.
	 */
	private static function run_phase( &$state, $size ) {
		if ( self::PHASE_HPOS === $state['phase'] ) {
			return self::move_marks_to_orders_table( $state, $size );
		}

		if ( self::PHASE_MARKS === $state['phase'] ) {
			return self::convert_marks( $state, $size );
		}

		return self::remove_bad_request_meta( $size );
	}

	/**
	 * Copy the order meta that 1.2.2 left in the post meta of the placeholder posts to the orders table (what it already
	 * holds there stays). The post meta rows stay, so that the storage that is not in use keeps its marks (they are converted
	 * with the others in the next phase).
	 *
	 * @param array $state Stored state.
	 * @param int   $size  Rows per batch.
	 * @return string
	 */
	private static function move_marks_to_orders_table( &$state, $size ) {
		global $wpdb;

		$storage = Yespo_Marks::get_order_storage();
		$prefix  = $wpdb->get_blog_prefix();

		if ( ! $storage['hpos'] || ! self::table_exists( $prefix . 'wc_orders_meta' ) ) {
			return 'done';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE meta_key IN (%s, %s) AND meta_id > %d ORDER BY meta_id ASC LIMIT %d', $prefix . 'postmeta', Yespo_Marks::ORDER_KEY, Yespo_Errors::BAD_REQUEST, (int) $state['cursor'], $size ) );

		if ( ! is_array( $ids ) || '' !== $wpdb->last_error ) {
			self::log_error( 'the order meta of the post meta could not be read: ' . $wpdb->last_error );
			return 'error';
		}

		if ( empty( $ids ) ) {
			return 'done';
		}

		$ids = array_map( 'intval', $ids );
		$in  = Yespo_Marks::int_placeholders( count( $ids ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
		$copied = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (order_id, meta_key, meta_value) SELECT pm.post_id, pm.meta_key, pm.meta_value FROM %i pm INNER JOIN %i o ON o.id = pm.post_id WHERE pm.meta_id IN ({$in}) AND NOT EXISTS (SELECT 1 FROM %i x WHERE x.order_id = pm.post_id AND x.meta_key = pm.meta_key)", array_merge( array( $prefix . 'wc_orders_meta', $prefix . 'postmeta', $prefix . 'wc_orders' ), $ids, array( $prefix . 'wc_orders_meta' ) ) ) );

		if ( false === $copied ) {
			self::log_error( 'the order meta could not be copied to the orders table: ' . $wpdb->last_error );
			return 'error';
		}

		$state['cursor'] = max( $ids );

		return count( $ids ) < $size ? 'done' : 'more';
	}

	/**
	 * Convert the marks "true" of 1.2.2 to the orgId of the site, with the orgId captured when the conversion started. An
	 * order that Yespo rejected is not converted and loses its mark (the export sends it once); when the orgId of the site
	 * changed meanwhile (the key of another account was entered) the remaining marks are deleted instead. The "change not
	 * sent" flags of the orders that lose their mark are dropped.
	 *
	 * @param array $state Stored state.
	 * @param int   $size  Orders per batch.
	 * @return string
	 */
	private static function convert_marks( &$state, $size ) {
		global $wpdb;

		$org_now = self::read_org_id_fresh();

		// A site with a key gets its orgId from the cron: an empty orgId is never a change of the account, the marks wait.
		if ( '' === $org_now && Yespo_Site_State::has_key() ) {
			return 'wait';
		}

		if ( '' === $state['org_id'] ) {
			if ( '' === $org_now ) {
				// A site without a key has no account the marks could belong to.
				return 'done';
			}

			$state['org_id'] = $org_now;

			// The site has just got its orgId: it takes its account in the registry unless another site holds it.
			Yespo_Account_Registry::register();
		}

		$changed = $org_now !== $state['org_id'];

		list( $table, $column ) = Yespo_Marks::get_meta_tables( Yespo_Send_Queue::TYPE_ORDER, 0 )[0];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i WHERE meta_key = %s AND meta_value = %s AND %i > %d ORDER BY %i ASC LIMIT %d', $column, $table, Yespo_Marks::ORDER_KEY, self::LEGACY_MARK, $column, (int) $state['cursor'], $column, $size ) );

		if ( ! is_array( $ids ) || '' !== $wpdb->last_error ) {
			self::log_error( 'the order marks could not be read: ' . $wpdb->last_error );
			return 'error';
		}

		if ( empty( $ids ) ) {
			return 'done';
		}

		$ids  = array_map( 'intval', $ids );
		$drop = $ids;

		if ( ! $changed ) {
			$in = Yespo_Marks::int_placeholders( count( $ids ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list holds %d placeholders only
			$rejected = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT %i FROM %i WHERE meta_key = %s AND %i IN ({$in})", array_merge( array( $column, $table, Yespo_Errors::BAD_REQUEST, $column ), $ids ) ) );

			if ( ! is_array( $rejected ) || '' !== $wpdb->last_error ) {
				self::log_error( 'the rejected orders could not be read: ' . $wpdb->last_error );
				return 'error';
			}

			$drop = array_map( 'intval', $rejected );

			$converted = array();

			foreach ( array_diff( $ids, $drop ) as $order_id ) {
				if ( Yespo_Marks::replace_meta_if( Yespo_Send_Queue::TYPE_ORDER, $order_id, Yespo_Marks::ORDER_KEY, self::LEGACY_MARK, $state['org_id'] ) ) {
					$converted[] = $order_id;
				}
			}

			// The other order storage got the new value only where it held a mark row. An order that has a row there but no mark
			// gets the mark now (one set of queries per batch), so a later switch of the storage finds it; a value that is
			// already there stays.
			if ( ! empty( $converted ) ) {
				Yespo_Marks::upsert_order_meta( $converted, Yespo_Marks::ORDER_KEY, $state['org_id'], 0, false );
			}
		}

		if ( ! empty( $drop ) ) {
			if ( ! Yespo_Marks::delete_meta_if( Yespo_Send_Queue::TYPE_ORDER, array_fill_keys( $drop, self::LEGACY_MARK ), Yespo_Marks::ORDER_KEY ) ) {
				return 'error';
			}

			Yespo_Change_Flags::clear( Yespo_Send_Queue::TYPE_ORDER, Yespo_Change_Flags::read( Yespo_Send_Queue::TYPE_ORDER, $drop ) );
		}

		$state['cursor'] = max( $ids );

		return count( $ids ) < $size ? 'done' : 'more';
	}

	/**
	 * Delete the order meta "yespo_bad_request" (nothing reads it) from both order storages.
	 *
	 * @param int $size Rows per batch.
	 * @return string
	 */
	private static function remove_bad_request_meta( $size ) {
		global $wpdb;

		$prefix = $wpdb->get_blog_prefix();
		$more   = false;

		foreach ( array( $prefix . 'postmeta', $prefix . 'wc_orders_meta' ) as $table ) {
			if ( ! self::table_exists( $table ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s LIMIT %d', $table, Yespo_Errors::BAD_REQUEST, $size ) );

			if ( false === $deleted ) {
				self::log_error( 'the order meta ' . Yespo_Errors::BAD_REQUEST . ' could not be deleted: ' . $wpdb->last_error );
				return 'error';
			}

			if ( (int) $deleted >= $size ) {
				$more = true;
			}
		}

		return $more ? 'more' : 'done';
	}

	/**
	 * The legacy step is finished: the re-export is announced (the site has a key) and its key stored as the data version.
	 *
	 * @param bool $from_batch True when called by a running batch: the action that runs is not counted as queued, so the action
	 *                         that starts the export is queued without looking. From a page request the usual check
	 *                         applies: a batch that is still queued runs after the migration and starts the export itself.
	 * @return void
	 */
	private static function complete( $from_batch = false ) {
		// The announcement goes first: a request that dies in between repeats the migration, which is harmless.
		if ( self::STEPS[ self::LEGACY_VERSION ]['reexport'] && Yespo_Site_State::has_key() ) {
			update_option( self::REEXPORT_OPTION, array( 'since' => time() ), false );
		}

		// The legacy step is finished, not the registry: the steps after it store their own keys.
		update_option( self::DB_VERSION_OPTION, self::LEGACY_VERSION );
		delete_option( self::STATE_OPTION );

		// The export has waited for the migration: one more action of the batch hook starts it at once, in the queue run that
		// is going on or the next one, and the site does not wait for its next cron run. Not done in this request: it may be
		// a page view, and the export step takes seconds.
		if ( Yespo_Site_State::has_key() ) {
			self::schedule_batch( 0, $from_batch );
		}
	}

	/**
	 * One step of the export of the site, made by the action that complete() queued: the run starts from the "export pending"
	 * state the migration set (what the cron does every minute). Nothing happens on a site that cannot send; the cron goes on.
	 *
	 * @return void
	 */
	private static function start_export() {
		if ( ! Yespo_Site_State::has_key() || ! Yespo_Site_State::can_send() ) {
			return;
		}

		Yespo_Export_Run::tick();
	}

	/**
	 * The network step, once per network version (Multisite). The caller holds the lock of the site.
	 *
	 * @return bool True when the network version is current (the site may migrate), false when another request does the step.
	 */
	private static function network_step() {
		if ( ! is_multisite() || ! self::is_network_pending() ) {
			return true;
		}

		if ( ! self::acquire_lock( self::NETWORK_LOCK_OPTION, true ) ) {
			return false;
		}

		try {
			if ( ! self::is_network_pending( true ) ) {
				return true;
			}

			// A portion of the sites per request: while sites are left, the next request goes on (the site waits for the network
			// version, as before) and the network version is stored by the request that handled the last site.
			if ( ! self::register_accounts() ) {
				return false;
			}

			update_network_option( get_current_network_id(), self::NETWORK_VERSION_OPTION, self::LEGACY_VERSION );

			return true;
		} finally {
			self::release_lock( self::NETWORK_LOCK_OPTION, true );
		}
	}

	/**
	 * Register the accounts of the sites that run the plugin (ascending blog id: of two sites on one account the lower id
	 * keeps it) and store the sites that have WooCommerce and a key for the Network Admin notice. One call handles a portion
	 * of the sites (their number and the time are limited) after the last one stored in the progress option; the notice list
	 * is written when the last site is done. The unused user meta is deleted once, in the first portion.
	 *
	 * @return bool True when the last site is done, false when sites are left for the next request.
	 */
	private static function register_accounts() {
		global $wpdb;

		$network_id     = (int) get_current_network_id();
		$plugin         = plugin_basename( YESPO_PLUGIN_ABSOLUTE );
		$network_active = get_site_option( 'active_sitewide_plugins', array() );
		$network_active = is_array( $network_active ) && isset( $network_active[ $plugin ] );
		$progress       = self::read_network_progress();

		if ( empty( $progress ) ) {
			self::remove_unused_user_meta();

			$progress = array(
				'version' => self::LEGACY_VERSION,
				'last'    => 0,
				'notice'  => array(),
				'started' => time(),
			);

			update_network_option( $network_id, self::NETWORK_PROGRESS_OPTION, $progress );
		}

		$limit   = max( 1, (int) apply_filters( 'yespo_network_step_sites', self::NETWORK_STEP_SITES ) );
		$started = microtime( true );

		// One site more than the portion tells whether sites are left.
		// phpcs:ignore WordPress.DB
		$site_ids = $wpdb->get_col( $wpdb->prepare( "SELECT blog_id FROM {$wpdb->blogs} WHERE site_id = %d AND blog_id > %d ORDER BY blog_id ASC LIMIT %d", $network_id, $progress['last'], $limit + 1 ) );
		$more     = count( $site_ids ) > $limit;

		foreach ( array_slice( $site_ids, 0, $limit ) as $position => $site_id ) {
			if ( $position > 0 && microtime( true ) - $started >= self::NETWORK_STEP_SECONDS ) {
				$more = true;
				break;
			}

			$site_id          = (int) $site_id;
			$progress['last'] = $site_id;
			$site             = get_site( $site_id );

			if ( ! $site || ! Yespo_Site_State::is_active_on_site( $site_id ) ) {
				continue;
			}

			if ( '' !== Yespo_Marks::get_org_id( $site_id ) ) {
				Yespo_Account_Registry::register( $site_id );
			}

			if ( $network_active && Yespo_Site_State::has_key( $site_id ) && Yespo_Site_State::is_plugin_active_on_site( 'woocommerce/woocommerce.php', $site_id ) ) {
				$progress['notice'][] = $site_id;
			}
		}

		if ( $more ) {
			update_network_option( $network_id, self::NETWORK_PROGRESS_OPTION, $progress );

			return false;
		}

		if ( empty( $progress['notice'] ) ) {
			delete_network_option( $network_id, self::NETWORK_SITES_OPTION );
		} else {
			update_network_option( $network_id, self::NETWORK_SITES_OPTION, $progress['notice'] );
		}

		delete_network_option( $network_id, self::NETWORK_PROGRESS_OPTION );

		return true;
	}

	/**
	 * Is the network version behind.
	 *
	 * @param bool $fresh Read it from the database, not from the cache.
	 * @return bool
	 */
	private static function is_network_pending( $fresh = false ) {
		global $wpdb;

		if ( $fresh ) {
			// phpcs:ignore WordPress.DB
			$version = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", get_current_network_id(), self::NETWORK_VERSION_OPTION ) );
		} else {
			$version = get_network_option( get_current_network_id(), self::NETWORK_VERSION_OPTION, '' );
		}

		// The network step belongs to the legacy step only.
		return empty( $version ) || version_compare( (string) $version, self::LEGACY_VERSION, '<' );
	}

	/**
	 * Is the legacy step of the site not finished, read from the database.
	 *
	 * @return bool
	 */
	private static function is_pending_fresh() {
		return self::is_step_pending( self::LEGACY_VERSION, self::get_stored_version( true ) );
	}

	/**
	 * Data version of the site: the key of the last finished step, empty when none is (a site of version 1.2.2).
	 *
	 * @param bool $fresh Read it from the database, not from the cache.
	 * @return string
	 */
	private static function get_stored_version( $fresh ) {
		global $wpdb;

		if ( ! $fresh ) {
			return (string) get_option( self::DB_VERSION_OPTION, '' );
		}

		// phpcs:ignore WordPress.DB
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::DB_VERSION_OPTION ) );
	}

	/**
	 * Is a step not finished on a site of the given data version. A site on a higher version than the key skips the step; an
	 * empty version is a site of 1.2.2 (no step is skipped).
	 *
	 * @param string $key     Key of the step.
	 * @param string $version Data version of the site.
	 * @return bool
	 */
	private static function is_step_pending( $key, $version ) {
		return '' === $version || version_compare( $version, (string) $key, '<' );
	}

	/**
	 * @param string $version Data version of the site.
	 * @return bool True when at least one step of the registry is not finished.
	 */
	private static function has_pending_step( $version ) {
		return self::is_step_pending( self::DATA_VERSION, $version );
	}

	/**
	 * Run the steps the site has not finished and that run at once, in the order of the keys, after the legacy step. One request
	 * does it: the lock of the site is taken first, the others return. A step that fails keeps the version and the steps after it;
	 * the next attempt waits (see STEP_BACKOFF).
	 *
	 * @param string $current Set to the key of the step the request is on.
	 * @return void
	 */
	private static function run_steps( &$current ) {
		if ( self::get_retry_time( false ) > time() || ! self::acquire_lock( self::LOCK_OPTION, false ) ) {
			return;
		}

		try {
			// Another request may have failed the step while this one waited for the lock.
			if ( self::get_retry_time( true ) > time() ) {
				return;
			}

			foreach ( self::STEPS as $key => $step ) {
				if ( ! self::is_step_pending( $key, self::get_stored_version( true ) ) ) {
					continue;
				}

				// The legacy step is done by its own batches; so is any step without a method to run at once.
				if ( self::LEGACY_VERSION === $key || ! isset( $step['run'] ) ) {
					return;
				}

				$current = $key;
				$error   = self::run_step( $step['run'] );

				if ( '' !== $error ) {
					self::record_step_failure( $key, $error );
					return;
				}

				update_option( self::DB_VERSION_OPTION, $key );
				self::clear_step_failure();
			}
		} finally {
			self::release_lock( self::LOCK_OPTION, false );
		}
	}

	/**
	 * Run one step that runs at once. An exception counts as a failure; the errors of the database are kept out of the page
	 * (the step reports them itself).
	 *
	 * @param string $method Name of the method of the step.
	 * @return string Empty when the step succeeded, otherwise what went wrong.
	 */
	private static function run_step( $method ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );

		try {
			return (string) self::$method();
		} catch ( \Throwable $e ) {
			return 'an exception: ' . $e->getMessage();
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * Step '1.4.0.1': the table of the deleted customers' emails of version 1.2.2 is dropped (nothing reads or writes it since
	 * the guard that used it was removed).
	 *
	 * @return string Empty on success.
	 */
	private static function step_drop_removed_users_table() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'yespo_removed_users' ) );

		return false === $result ? 'the table yespo_removed_users could not be dropped: ' . $wpdb->last_error : '';
	}

	/**
	 * Step '1.4.0.2': the table of the product sync (dbDelta: an existing table is compared, never recreated). dbDelta reports
	 * nothing, so the table is looked for afterwards.
	 *
	 * @return string Empty on success.
	 */
	private static function step_create_products_sync_table() {
		global $wpdb;

		\Yespo\Backend\ActDeact::create_products_sync_table( $wpdb );

		// The error of dbDelta is read before the next query replaces it.
		$error = $wpdb->last_error;

		if ( ! self::table_exists( $wpdb->prefix . 'yespo_products_sync' ) ) {
			return 'the table yespo_products_sync could not be created' . ( '' !== $error ? ': ' . $error : '' );
		}

		return '';
	}

	/**
	 * Step '1.4.0.3': the table of the products that wait to be sent (as the step '1.4.0.2').
	 *
	 * @return string Empty on success.
	 */
	private static function step_create_products_queue_table() {
		global $wpdb;

		\Yespo\Backend\ActDeact::create_products_queue_table( $wpdb );

		// The error of dbDelta is read before the next query replaces it.
		$error = $wpdb->last_error;

		if ( ! self::table_exists( $wpdb->prefix . 'yespo_products_queue' ) ) {
			return 'the table yespo_products_queue could not be created' . ( '' !== $error ? ': ' . $error : '' );
		}

		return '';
	}

	/**
	 * Step '1.4.0.4': the contact deletes and erasures that wait in yespo_contact_log (status 0) move to the table of the
	 * pending deletes, one row per user and type with the time of the first of them, and leave the log. Both statements run in
	 * one transaction and take the rows that were there when it began. A row that is pending already stays as it is, so a
	 * repeated step (a failure, a table without transactions) records nothing twice. A site without the log table has nothing
	 * to move.
	 *
	 * @return string Empty on success.
	 */
	private static function step_move_contact_deletes() {
		global $wpdb;

		$log   = $wpdb->prefix . 'yespo_contact_log';
		$table = $wpdb->prefix . Yespo_Pending_Deletes::TABLE;

		if ( ! self::table_exists( $log ) ) {
			return '';
		}

		if ( ! self::table_exists( $table ) ) {
			\Yespo\Backend\ActDeact::create_pending_deletes_table( $wpdb );

			$error = $wpdb->last_error;

			if ( ! self::table_exists( $table ) ) {
				return 'the table yespo_pending_deletes could not be created' . ( '' !== $error ? ': ' . $error : '' );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return 'no transaction could be started: ' . $wpdb->last_error;
		}

		$committed = false;

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$last = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM %i WHERE action IN ('delete', 'erase') AND yespo = 0", $log ) );

			if ( '' !== $wpdb->last_error ) {
				return 'the table yespo_contact_log could not be read: ' . $wpdb->last_error;
			}

			if ( null !== $last ) {
				$now = gmdate( 'Y-m-d H:i:s' );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$moved = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (type, external_id, code, rev, created_at, updated_at) SELECT CASE action WHEN 'erase' THEN %s ELSE %s END, user_id, 0, 1, MIN(log_date), %s FROM %i WHERE action IN ('delete', 'erase') AND yespo = 0 AND id <= %d GROUP BY action, user_id", $table, Yespo_Pending_Deletes::TYPE_CONTACT_ERASE, Yespo_Pending_Deletes::TYPE_CONTACT_DELETE, $now, $log, (int) $last ) );

				if ( false === $moved ) {
					return 'the pending contact deletes could not be copied to yespo_pending_deletes: ' . $wpdb->last_error;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE action IN ('delete', 'erase') AND yespo = 0 AND id <= %d", $log, (int) $last ) );

				if ( false === $removed ) {
					return 'the copied contact deletes could not be removed from yespo_contact_log: ' . $wpdb->last_error;
				}
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				return 'the move of the contact deletes could not be committed: ' . $wpdb->last_error;
			}

			$committed = true;

			return '';
		} finally {
			if ( ! $committed ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( 'ROLLBACK' );
			}
		}
	}

	/**
	 * Time of the next attempt of a failed step.
	 *
	 * @param bool $fresh Read it from the database, not from the cache.
	 * @return int Zero when no step failed.
	 */
	private static function get_retry_time( $fresh ) {
		$state = self::read_step_failure( $fresh );

		return isset( $state['retry_at'] ) ? (int) $state['retry_at'] : 0;
	}

	/**
	 * Stored failure of a step (see STATE_OPTION).
	 *
	 * @param bool $fresh Read it from the database, not from the cache.
	 * @return array Empty when no step failed.
	 */
	private static function read_step_failure( $fresh ) {
		global $wpdb;

		if ( $fresh ) {
			// phpcs:ignore WordPress.DB
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::STATE_OPTION ) );
			$state = null === $value ? array() : maybe_unserialize( $value );
		} else {
			$state = get_option( self::STATE_OPTION, array() );
		}

		if ( ! is_array( $state ) || empty( $state['failed_step'] ) ) {
			return array();
		}

		return $state;
	}

	/**
	 * A step failed: count the attempt, set the time of the next one and write one line to the local log.
	 *
	 * @param string $key   Key of the step.
	 * @param string $error What went wrong.
	 * @return void
	 */
	private static function record_step_failure( $key, $error ) {
		$previous = self::read_step_failure( true );
		$attempts = ( isset( $previous['failed_step'] ) && $key === $previous['failed_step'] ? (int) $previous['failed_attempts'] : 0 ) + 1;
		$delay    = self::STEP_BACKOFF[ min( $attempts, count( self::STEP_BACKOFF ) ) - 1 ];

		update_option(
			self::STATE_OPTION,
			array(
				'failed_step'     => $key,
				'failed_attempts' => $attempts,
				'retry_at'        => time() + $delay,
			),
			false
		);

		self::log_error( 'the step ' . $key . ' failed (attempt ' . $attempts . ', the next one in ' . $delay . ' s): ' . $error );
	}

	/**
	 * A step succeeded: its failure is forgotten.
	 *
	 * @return void
	 */
	private static function clear_step_failure() {
		if ( ! empty( self::read_step_failure( false ) ) ) {
			delete_option( self::STATE_OPTION );
		}
	}

	/**
	 * Stored state of the migration of the site.
	 *
	 * @param bool $fresh Read it from the database, not from the cache.
	 * @return array Empty when there is none.
	 */
	private static function read_state( $fresh ) {
		global $wpdb;

		if ( $fresh ) {
			// phpcs:ignore WordPress.DB
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::STATE_OPTION ) );
			$state = null === $value ? array() : maybe_unserialize( $value );
		} else {
			$state = get_option( self::STATE_OPTION, array() );
		}

		if ( ! is_array( $state ) || empty( $state['phase'] ) ) {
			return array();
		}

		return array_merge(
			array(
				'org_id'  => '',
				'cursor'  => 0,
				'started' => 0,
				'errors'  => 0,
			),
			$state
		);
	}

	/**
	 * orgId of the current site read from the database: a key saved by another request is seen even with a persistent
	 * object cache.
	 *
	 * @return string Empty when the site has none.
	 */
	private static function read_org_id_fresh() {
		global $wpdb;

		// phpcs:ignore WordPress.DB
		$value   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", Yespo_Marks::OPTIONS_NAME ) );
		$options = null === $value ? array() : maybe_unserialize( $value );

		if ( ! is_array( $options ) || empty( $options[ Yespo_Marks::ORG_ID_KEY ] ) ) {
			return '';
		}

		return (string) $options[ Yespo_Marks::ORG_ID_KEY ];
	}

	/**
	 * @param array $state State of the migration.
	 * @return void
	 */
	private static function save_state( $state ) {
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Queue the next batch on the current site.
	 *
	 * @param int  $delay      Seconds from now.
	 * @param bool $from_batch Called by a batch: its own action is still running, so it does not count as queued.
	 * @return bool
	 */
	private static function schedule_batch( $delay, $from_batch ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}

		if ( ! $from_batch && self::has_pending_batch() ) {
			return true;
		}

		return 0 !== (int) as_schedule_single_action( time() + (int) $delay, self::BATCH_HOOK, array(), self::BATCH_GROUP );
	}

	/**
	 * Is a batch queued or running on the current site.
	 *
	 * @return bool
	 */
	private static function has_pending_batch() {
		return function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::BATCH_HOOK, null, self::BATCH_GROUP );
	}

	/**
	 * Take a lock: add its option, or take it over when the stored expiry time has passed (compare-and-set on the value).
	 * The option of a site lock is in the table of the site, the network lock in the table of the main site.
	 *
	 * @param string $name    Option name.
	 * @param bool   $network True for the lock of the network step.
	 * @return bool
	 */
	private static function acquire_lock( $name, $network ) {
		global $wpdb;

		$table  = self::get_lock_table( $network );
		$now    = time();
		$expiry = (string) ( $now + self::LOCK_TTL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$added = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $table, $name, $expiry ) );

		if ( 1 !== $added ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$current = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $name ) );

			if ( null === $current || (int) $current >= $now ) {
				return false;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$taken = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $table, $expiry, $name, $current ) );

			if ( 1 !== $taken ) {
				return false;
			}
		}

		self::$locks[ $name ] = array(
			'value' => $expiry,
			'depth' => count( $GLOBALS['_wp_switched_stack'] ?? array() ),
		);

		return true;
	}

	/**
	 * Release a lock this request holds (a lock that was taken over meanwhile is left alone).
	 *
	 * @param string $name    Option name.
	 * @param bool   $network True for the lock of the network step.
	 * @return void
	 */
	private static function release_lock( $name, $network ) {
		global $wpdb;

		if ( ! isset( self::$locks[ $name ] ) ) {
			return;
		}

		// An exception may have left the request switched to another site: the lock is in the table of the site that took it.
		self::restore_blog( self::$locks[ $name ]['depth'] );

		$table = self::get_lock_table( $network );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $table, $name, self::$locks[ $name ]['value'] ) );

		unset( self::$locks[ $name ] );
	}

	/**
	 * @param bool $network True for the lock of the network step.
	 * @return string Options table of the lock.
	 */
	private static function get_lock_table( $network ) {
		global $wpdb;

		return $network ? $wpdb->get_blog_prefix( get_main_site_id() ) . 'options' : $wpdb->options;
	}

	/**
	 * @param string $table Table name with the prefix.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

		// The name may come back in another case (a case-insensitive file system).
		return is_string( $found ) && 0 === strcasecmp( $table, $found );
	}

	/**
	 * @param string $message Message.
	 * @return void
	 */
	private static function log_error( $message ) {
		( new Yespo_Logger() )->write_to_file( 'MIGRATION', array( 'blog' => (int) get_current_blog_id() ), $message );
	}

	/**
	 * Stored progress of the network step, read from the database (the lock holder is the only writer).
	 *
	 * @return array Version, last handled blog id, sites for the notice and start time; empty when the step has not started or
	 *               the progress belongs to another data version.
	 */
	private static function read_network_progress() {
		global $wpdb;

		// phpcs:ignore WordPress.DB
		$value    = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", get_current_network_id(), self::NETWORK_PROGRESS_OPTION ) );
		$progress = is_string( $value ) ? maybe_unserialize( $value ) : array();

		if ( ! is_array( $progress ) || ! isset( $progress['version'], $progress['last'] ) || self::LEGACY_VERSION !== $progress['version'] ) {
			return array();
		}

		$progress['last']   = (int) $progress['last'];
		$progress['notice'] = isset( $progress['notice'] ) && is_array( $progress['notice'] ) ? array_map( 'intval', $progress['notice'] ) : array();

		return $progress;
	}

	/**
	 * An exception under check(): the load goes on, the step stays as it is and a later load tries again. It does not throw.
	 *
	 * @param \Throwable $e     The exception.
	 * @param string     $key   Key of the step the request was on.
	 * @param int        $depth Number of switched sites when check() began.
	 * @return void
	 */
	private static function handle_exception( $e, $key, $depth ) {
		self::restore_blog( $depth );

		$error = 'an exception: ' . $e->getMessage();

		// The line goes first and each part has its own guard: what broke the step can break the log or the record too.
		try {
			self::log_error( 'the step ' . $key . ': ' . $error );
		} catch ( \Throwable $second ) {
			// No line: the attempt is still recorded.
		}

		try {
			// A step whose version is stored is done. A retry of a step without stored progress does all of its work again, so
			// it waits; stored progress of the legacy step stays as it is.
			if ( self::is_step_pending( $key, self::get_stored_version( true ) ) && ( self::LEGACY_VERSION !== $key || empty( self::read_state( true ) ) ) ) {
				self::record_step_failure( $key, $error );
			}
		} catch ( \Throwable $second ) {
			// Not recorded: the next load tries again without a wait.
		}
	}

	/**
	 * Back to the site the request was on: core reads an option of another site between switch_to_blog() and
	 * restore_current_blog() without a finally, so an exception there leaves the request switched. It does not throw.
	 *
	 * @param int $depth Number of switched sites to return to.
	 * @return void
	 */
	private static function restore_blog( $depth ) {
		while ( count( $GLOBALS['_wp_switched_stack'] ?? array() ) > $depth ) {
			try {
				restore_current_blog();
			} catch ( \Throwable $e ) {
				// A hook of the switch threw: the level is off the stack already, the loop goes on.
				continue;
			}
		}
	}
}
