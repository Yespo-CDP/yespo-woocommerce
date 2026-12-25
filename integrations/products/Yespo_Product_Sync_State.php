<?php

namespace Yespo\Integrations\Products;

use Yespo\Integrations\Esputnik\Yespo_Marks;

/**
 * State of the product sync of the current site: the option "yespo_product_sync" (autoload off) and the counters, which are
 * counted from the table of the sync (Yespo_Products_Sync_Table).
 *
 * - enabled: the administrator turned the sync on (it is off for every connection until then, also after an update).
 * - ever_enabled: it was on at least once (used by the notice "the sync is off" and by the account_changed flag of the
 *   status, Yespo_Products_Pass::get_status()).
 * - org_id: the Yespo account (orgId) the state belongs to; empty until the first write.
 * - locked_org_id: the orgId the brand source was locked for (after the first Enable); it survives an account change.
 * - run: idle, in_progress, complete or error; run_id: the full pass in progress or the last one (0 = none); total: the
 *   estimate of the pass at its start; error_code: only for a section error the administrator can retry; cursor: where the
 *   pass goes on (the pass chooses its form).
 * - night_run_id, night_cursor: the same for the nightly pass (Yespo_Products_Night_Pass): the one unfinished or the last one,
 *   and where it goes on, null when none is unfinished. Nothing of it shows in the section.
 * - last_updated_date: the newest "updatedDate" given to a request (Unix time, 0 = none), see next_updated_date().
 * - catalog_language: the pinned "languageCode" of the catalog, empty = not pinned (the main language of the site counts).
 *   Another code would open a second catalog in Yespo. The catalog belongs to the account: an account change unpins it.
 * - brand_source, brand_attribute: where the brand of a product comes from (Yespo_Product_Brand_Source), empty = nothing was
 *   chosen (the default counts). brand_attribute is the name of the attribute when the source is an attribute by name. Both
 *   are a setting of the site and survive an account change; the source is stored at the latest when it is locked. The source
 *   of a global attribute follows a new slug of that attribute (rename_brand_attribute()).
 * Synchronized and failed are never stored: they are counted from the table (get_counters()).
 *
 * Reading an absent option answers the defaults (the sync is off) and writes nothing. The state belongs to one account: when
 * the account of the site (the orgId in the options) is another one than the state's, the state is reset on the next read;
 * a state that has no org_id yet is never reset. The account change and a takeover call reset_for_account() themselves.
 *
 * Writes of several processes do not overwrite each other: whatever writes reads the option from the database, not from the
 * cache of the request, and replaces it only while it still holds the value that was read (compare-and-set).
 *
 * The class has no constructor and calls no WooCommerce function: Initialize and the class loader may touch it on every
 * request.
 */
class Yespo_Product_Sync_State
{
	const OPTION_NAME = 'yespo_product_sync';

	const RUN_IDLE        = 'idle';
	const RUN_IN_PROGRESS = 'in_progress';
	const RUN_COMPLETE    = 'complete';
	const RUN_ERROR       = 'error';

	const RUNS = array(
		self::RUN_IDLE,
		self::RUN_IN_PROGRESS,
		self::RUN_COMPLETE,
		self::RUN_ERROR,
	);

	// Action Scheduler group of the actions of the product sync.
	const ACTION_GROUP = 'yespo-products';

	// Tries of a write that other processes keep getting ahead of.
	const WRITE_ATTEMPTS = 10;

	/**
	 * State of a site that never turned the sync on.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			'enabled'       => false,
			'ever_enabled'  => false,
			'org_id'        => '',
			'locked_org_id' => '',
			'run'           => self::RUN_IDLE,
			'run_id'        => 0,
			'total'         => 0,
			'error_code'    => '',
			'cursor'        => null,
			'night_run_id'  => 0,
			'night_cursor'  => null,

			'last_updated_date' => 0,
			'catalog_language'  => '',

			'brand_source'    => '',
			'brand_attribute' => '',
		);
	}

	/**
	 * The state of the site. A state that belongs to another account than the site's is reset first.
	 *
	 * @return array See get_defaults().
	 */
	public static function get() {
		$stored = self::parse( get_option( self::OPTION_NAME, false ) );

		if ( null === $stored ) {
			return self::get_defaults();
		}

		if ( self::is_other_account( $stored['org_id'], Yespo_Marks::get_org_id() ) ) {
			// The cached copies may be old: the reset is decided on what the database holds.
			self::reset_if_other_account();

			return self::read_fresh() ?? self::get_defaults();
		}

		return $stored;
	}

	/**
	 * @return bool
	 */
	public static function is_enabled() {
		return self::get()['enabled'];
	}

	/**
	 * @return bool The sync was on at least once.
	 */
	public static function has_ever_enabled() {
		return self::get()['ever_enabled'];
	}

	/**
	 * Is the source of the brand locked: after the first Enable it cannot be changed. A state of another account never gets
	 * here (get() resets it), and the lock survives that reset: an account change does not unlock the source.
	 *
	 * @return bool
	 */
	public static function is_brand_locked() {
		return '' !== self::get()['locked_org_id'];
	}

	/**
	 * Change fields of the state. The first write binds the state to the account of the site (org_id). Turning the sync on
	 * also marks it as ever enabled.
	 *
	 * @param array $changes Any fields of get_defaults(), except those the counters replace.
	 * @return bool False when a field is unknown or does not fit, or other writes got ahead every time; nothing is written then.
	 */
	public static function update( array $changes ) {
		self::reset_if_other_account();

		return self::write( $changes );
	}

	/**
	 * Store the source of the brand, only while it is not locked: the lock is checked against the state that is replaced, so a
	 * save that was on its way when the lock was set changes nothing.
	 *
	 * @param string $source    Source of the brand (Yespo_Product_Brand_Source).
	 * @param string $attribute Name of the attribute for a source by name, else empty.
	 * @return bool False when the source is locked, or other writes got ahead every time; nothing is written then.
	 */
	public static function set_brand_source( $source, $attribute ) {
		self::reset_if_other_account();

		return self::write(
			array(
				'brand_source'    => $source,
				'brand_attribute' => $attribute,
			),
			null,
			true
		);
	}

	/**
	 * Change fields of the state only while the run and the account are still the ones the caller started with: a request that
	 * was on its way when the state was reset or the account changed does not write its result.
	 *
	 * @param int    $run_id  Run of the caller (0 when it works outside a run).
	 * @param string $org_id  Account of the caller.
	 * @param array  $changes As in update().
	 * @return bool False when the run or the account changed meanwhile, or a field does not fit, or other writes got ahead
	 *              every time; nothing is written then.
	 */
	public static function update_if_current( $run_id, $org_id, array $changes ) {
		return self::write( $changes, array( $run_id, $org_id ) );
	}

	/**
	 * Is the state still the one of the run and the account a request started with (its result may be written).
	 *
	 * @param int    $run_id Run of the caller (0 when it works outside a run).
	 * @param string $org_id Account of the caller.
	 * @return bool
	 */
	public static function is_current( $run_id, $org_id ) {
		return self::matches( self::read_fresh() ?? self::get_defaults(), $run_id, $org_id );
	}

	/**
	 * Pin the language of the catalog: every later send of products uses it, whatever the language of the site becomes.
	 *
	 * @param string $language_code "languageCode" of the catalog (Yespo_Product_Mapper::get_language_code()); empty unpins.
	 * @return bool As in update().
	 */
	public static function set_catalog_language( $language_code ) {
		return self::update( array( 'catalog_language' => $language_code ) );
	}

	/**
	 * The "updatedDate" of the next request: the current time, but always later than the one given before. Yespo ignores an
	 * update whose date is older than the one it holds, although it answers "accepted", so the dates of a site only grow.
	 *
	 * @return string RFC 3339, UTC.
	 */
	public static function next_updated_date() {
		self::reset_if_other_account();

		$time = time();

		for ( $attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++ ) {
			$raw   = self::read_raw( self::OPTION_NAME );
			$state = self::parse( maybe_unserialize( $raw ) ) ?? self::get_defaults();
			$time  = max( time(), $state['last_updated_date'] + 1 );

			$state['last_updated_date'] = $time;

			if ( '' === $state['org_id'] ) {
				$state['org_id'] = self::read_org_id();
			}

			if ( self::replace( $raw, $state ) ) {
				break;
			}
		}

		return gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * The counters of the section. During a run, also while it is stopped with an error: the products of the run, counted by
	 * its run_id (a batch sent twice counts once); the total is the estimate of the start, at least what is counted.
	 * Otherwise: the table as it is now.
	 *
	 * @return array{total: int, synchronized: int, failed: int}
	 */
	public static function get_counters() {
		$state = self::get();

		$run_id = self::get_unfinished_run_id( $state );

		if ( $run_id > 0 ) {
			$counts = Yespo_Products_Sync_Table::count_by_status( $run_id );
			$done   = $counts[ Yespo_Products_Sync_Table::STATUS_ACCEPTED ] + $counts[ Yespo_Products_Sync_Table::STATUS_FAILED ];

			return array(
				'total'        => max( $state['total'], $done ),
				'synchronized' => $counts[ Yespo_Products_Sync_Table::STATUS_ACCEPTED ],
				'failed'       => $counts[ Yespo_Products_Sync_Table::STATUS_FAILED ],
			);
		}

		$counts = Yespo_Products_Sync_Table::count_by_status();

		return array(
			'total'        => array_sum( $counts ),
			'synchronized' => $counts[ Yespo_Products_Sync_Table::STATUS_ACCEPTED ],
			'failed'       => $counts[ Yespo_Products_Sync_Table::STATUS_FAILED ],
		);
	}

	/**
	 * The site starts product sync again with another account (another orgId, or a takeover of the account of another site):
	 * the rows of the table, the queued products and the actions of the sync are removed, the sync is off and idle, the run and the cursor are
	 * forgotten, the state is bound to the account the site has now. What stays: the brand source and its lock, ever_enabled and
	 * last_updated_date.
	 * Nothing is sent to the new account until the administrator turns the sync on. A state that was never written stays
	 * absent. Called by Yespo_Account::reset_run_state() and by get() when it finds another account.
	 *
	 * @return void
	 */
	public static function reset_for_account() {
		// The state first: a request that is on its way finds another run and account and drops its result.
		for ( $attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++ ) {
			$raw    = self::read_raw( self::OPTION_NAME );
			$stored = self::parse( maybe_unserialize( $raw ) );

			if ( null === $stored ) {
				break;
			}

			$state                  = self::get_defaults();
			$state['ever_enabled']  = $stored['ever_enabled'];
			$state['locked_org_id'] = $stored['locked_org_id'];
			$state['org_id']        = self::read_org_id();

			$state['last_updated_date'] = $stored['last_updated_date'];
			$state['brand_source']      = $stored['brand_source'];
			$state['brand_attribute']   = $stored['brand_attribute'];

			if ( self::replace( $raw, $state ) ) {
				break;
			}
		}

		Yespo_Products_Sync_Table::delete_all();
		Yespo_Products_Queue_Runner::discard();
		Yespo_Products_Queue::unschedule();
	}

	/**
	 * A global attribute got another slug: when exactly its taxonomy is the stored source of the brand, the source moves to
	 * the new one, also while it is locked, as it is the same attribute and not another choice. Nothing else of the state
	 * changes, and a state that was never written stays absent.
	 *
	 * @param string $old_slug Slug the attribute had, without "pa_".
	 * @param string $new_slug Slug it has now, without "pa_".
	 * @return bool The source was moved.
	 */
	public static function rename_brand_attribute( $old_slug, $new_slug ) {
		$old_source = 'pa_' . $old_slug;
		$new_source = 'pa_' . $new_slug;

		if ( '' === (string) $new_slug || $old_source === $new_source ) {
			return false;
		}

		for ( $attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++ ) {
			$raw   = self::read_raw( self::OPTION_NAME );
			$state = self::parse( maybe_unserialize( $raw ) );

			if ( null === $state || $old_source !== $state['brand_source'] ) {
				self::forget_cached();

				return false;
			}

			$state['brand_source'] = $new_source;

			if ( self::replace( $raw, $state ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The state as the database holds it now, past the cache of the request: a long process sees what another one changed
	 * (the sync was turned off, a new pass was started). A state of another account is reset first, as in get().
	 *
	 * @return array See get_defaults().
	 */
	public static function get_fresh() {
		self::reset_if_other_account();

		return self::read_fresh() ?? self::get_defaults();
	}

	/**
	 * Turn the sync on and start a pass, only while no pass was started: the sync is off, or it is on and idle. Of several
	 * calls at the same time one writes.
	 *
	 * @param array $changes As in update().
	 * @return bool False when a pass was started already, or other writes got ahead every time.
	 */
	public static function start_run( array $changes ) {
		self::reset_if_other_account();

		return self::write(
			$changes,
			null,
			false,
			static function ( array $state ) {
				return ! $state['enabled'] || self::RUN_IDLE === $state['run'];
			}
		);
	}

	/**
	 * Change fields only while the sync is on (turning it off).
	 *
	 * @param array $changes As in update().
	 * @return bool False when the sync is off, or other writes got ahead every time.
	 */
	public static function update_if_enabled( array $changes ) {
		self::reset_if_other_account();

		return self::write(
			$changes,
			null,
			false,
			static function ( array $state ) {
				return $state['enabled'];
			}
		);
	}

	/**
	 * Change fields only while the sync is on and the pass stopped with an error (trying again).
	 *
	 * @param array $changes As in update().
	 * @return bool False when there is no such error, or other writes got ahead every time.
	 */
	public static function update_if_failed( array $changes ) {
		self::reset_if_other_account();

		return self::write(
			$changes,
			null,
			false,
			static function ( array $state ) {
				return $state['enabled'] && self::RUN_ERROR === $state['run'];
			}
		);
	}

	/**
	 * Change fields of a pass in progress, only while it is still the pass and the account the caller works on.
	 *
	 * @param int    $run_id  Run of the caller.
	 * @param string $org_id  Account of the caller.
	 * @param array  $changes As in update().
	 * @return bool False when the pass is over, was turned off or replaced, the account changed, or other writes got ahead.
	 */
	public static function update_run( $run_id, $org_id, array $changes ) {
		return self::write(
			$changes,
			array( $run_id, $org_id ),
			false,
			static function ( array $state ) {
				return $state['enabled'] && self::RUN_IN_PROGRESS === $state['run'];
			}
		);
	}

	/**
	 * Start a nightly pass: only while the sync is on, no pass of the administrator is unfinished and no nightly one is.
	 *
	 * @param array $changes As in update().
	 * @return bool False when one of these does not hold, or other writes got ahead every time; nothing is written then.
	 */
	public static function start_night( array $changes ) {
		self::reset_if_other_account();

		return self::write(
			$changes,
			null,
			false,
			static function ( array $state ) {
				return $state['enabled'] && null === $state['night_cursor'] && 0 === self::get_unfinished_run_id( $state );
			}
		);
	}

	/**
	 * Change fields of an unfinished nightly pass, only while it is still the pass and the account the caller works on.
	 *
	 * @param int    $night_run_id Nightly pass of the caller.
	 * @param string $org_id       Account of the caller.
	 * @param array  $changes      As in update().
	 * @return bool False when the pass is over, was turned off or replaced, the account changed, or other writes got ahead.
	 */
	public static function update_night( $night_run_id, $org_id, array $changes ) {
		return self::write(
			$changes,
			null,
			false,
			static function ( array $state ) use ( $night_run_id, $org_id ) {
				return $state['enabled'] && null !== $state['night_cursor'] && $state['night_run_id'] === (int) $night_run_id && $state['org_id'] === (string) $org_id;
			}
		);
	}

	/**
	 * The plugin options whose key belongs to the account: the key and its orgId are read in one go, past the cache of the
	 * request. What was built for one account and is sent with these options never reaches another one, also when a key is
	 * saved at the same moment.
	 *
	 * @param string $org_id Account of the caller.
	 * @return array|null Null when the stored key is not known to be a key of this account.
	 */
	public static function get_account_options( $org_id ) {
		$options = maybe_unserialize( self::read_raw( Yespo_Marks::OPTIONS_NAME ) );

		if ( ! is_array( $options ) || empty( $options['yespo_api_key'] ) || empty( $options[ Yespo_Marks::ORG_ID_KEY ] ) ) {
			return null;
		}

		return (string) $options[ Yespo_Marks::ORG_ID_KEY ] === (string) $org_id ? $options : null;
	}

	/**
	 * The pass the results of a send are counted for: the one in progress, also while it is stopped with an error.
	 *
	 * @param array $state State of the sync.
	 * @return int Its run_id, 0 when no pass is unfinished.
	 */
	public static function get_unfinished_run_id( array $state ) {
		return self::RUN_IN_PROGRESS === $state['run'] || self::RUN_ERROR === $state['run'] ? $state['run_id'] : 0;
	}

	/**
	 * The run_id a result sets on a row, so the reconciliation of the unfinished pass, visible or nightly, takes it as seen.
	 *
	 * @param array $state State of the sync.
	 * @return int 0 when no pass is unfinished.
	 */
	public static function get_write_run_id( array $state ) {
		$run_id = self::get_unfinished_run_id( $state );

		if ( 0 === $run_id && null !== $state['night_cursor'] ) {
			return $state['night_run_id'];
		}

		return $run_id;
	}

	/**
	 * @param array  $state  State as it is stored.
	 * @param int    $run_id Run of the caller.
	 * @param string $org_id Account of the caller.
	 * @return bool
	 */
	private static function matches( array $state, $run_id, $org_id ) {
		return (int) $run_id === $state['run_id'] && (string) $org_id === $state['org_id'];
	}

	/**
	 * Write the changes onto the state the database holds now. When another write gets in between, the state is read and the
	 * changes are applied again.
	 *
	 * @param array         $changes       Changes, see update().
	 * @param array|null    $started       Run and account of the caller (see update_if_current()), checked against every state
	 *                                     read.
	 * @param bool          $unlocked_only Write only while the brand source is not locked, checked against every state read.
	 * @param callable|null $allowed       Called with every state read; write only while it answers true.
	 * @return bool
	 */
	private static function write( array $changes, $started = null, $unlocked_only = false, $allowed = null ) {
		$changes = self::prepare( $changes );

		if ( false === $changes ) {
			return false;
		}

		for ( $attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++ ) {
			$raw   = self::read_raw( self::OPTION_NAME );
			$state = self::parse( maybe_unserialize( $raw ) ) ?? self::get_defaults();

			if ( null !== $started && ! self::matches( $state, $started[0], $started[1] ) ) {
				// The caller is behind: its later reads see the state as it is now.
				self::forget_cached();

				return false;
			}

			if ( $unlocked_only && '' !== $state['locked_org_id'] ) {
				self::forget_cached();

				return false;
			}

			if ( null !== $allowed && ! call_user_func( $allowed, $state ) ) {
				self::forget_cached();

				return false;
			}

			$state = array_merge( $state, $changes );

			if ( $state['enabled'] ) {
				$state['ever_enabled'] = true;
			}

			if ( '' === $state['org_id'] ) {
				$state['org_id'] = self::read_org_id();
			}

			// A locked source has to be one that is stored: the default may change with the version of WooCommerce.
			if ( '' !== $state['locked_org_id'] && '' === $state['brand_source'] ) {
				$state['brand_source'] = Yespo_Product_Brand_Source::get_default();
			}

			if ( self::replace( $raw, $state ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array $changes Fields as the caller gave them.
	 * @return array|false The fields with their types; false when one is unknown or does not fit.
	 */
	private static function prepare( array $changes ) {
		$defaults = self::get_defaults();

		foreach ( $changes as $name => $value ) {
			if ( ! array_key_exists( $name, $defaults ) ) {
				return false;
			}

			switch ( $name ) {
				case 'enabled':
				case 'ever_enabled':
					if ( ! is_bool( $value ) ) {
						return false;
					}
					break;

				case 'org_id':
				case 'locked_org_id':
				case 'error_code':
				case 'catalog_language':
				case 'brand_source':
				case 'brand_attribute':
					if ( ! is_string( $value ) ) {
						return false;
					}
					break;

				case 'run':
					if ( ! in_array( $value, self::RUNS, true ) ) {
						return false;
					}
					break;

				case 'run_id':
				case 'night_run_id':
				case 'total':
				case 'last_updated_date':
					if ( ! is_numeric( $value ) || (int) $value < 0 ) {
						return false;
					}

					$changes[ $name ] = (int) $value;
					break;

				case 'cursor':
					if ( null !== $value && ! is_scalar( $value ) && ! is_array( $value ) ) {
						return false;
					}
					break;

				case 'night_cursor':
					if ( null !== $value && ! is_array( $value ) ) {
						return false;
					}
					break;
			}
		}

		return $changes;
	}

	/**
	 * The state as the database holds it now.
	 *
	 * @return array|null Null when the option does not exist (nothing is written by this call).
	 */
	private static function read_fresh() {
		return self::parse( maybe_unserialize( self::read_raw( self::OPTION_NAME ) ) );
	}

	/**
	 * A stored value with every field present and typed.
	 *
	 * @param mixed $stored Value of the option.
	 * @return array|null Null when it is no state.
	 */
	private static function parse( $stored ) {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		$state = array_merge( self::get_defaults(), array_intersect_key( $stored, self::get_defaults() ) );

		$state['enabled']       = (bool) $state['enabled'];
		$state['ever_enabled']  = (bool) $state['ever_enabled'];
		$state['org_id']        = (string) $state['org_id'];
		$state['locked_org_id'] = (string) $state['locked_org_id'];
		$state['run']           = in_array( $state['run'], self::RUNS, true ) ? $state['run'] : self::RUN_IDLE;
		$state['run_id']        = max( 0, (int) $state['run_id'] );
		$state['total']         = max( 0, (int) $state['total'] );
		$state['error_code']    = (string) $state['error_code'];
		$state['night_run_id']  = max( 0, (int) $state['night_run_id'] );
		$state['night_cursor']  = is_array( $state['night_cursor'] ) ? $state['night_cursor'] : null;

		$state['last_updated_date'] = max( 0, (int) $state['last_updated_date'] );
		$state['catalog_language']  = (string) $state['catalog_language'];

		$state['brand_source']    = (string) $state['brand_source'];
		$state['brand_attribute'] = (string) $state['brand_attribute'];

		return $state;
	}

	/**
	 * An option of the current site as it is in the table, past the cache of the request.
	 *
	 * @param string $name Option name.
	 * @return string|null The stored (serialized) value; null when there is no such option.
	 */
	private static function read_raw( $name ) {
		global $wpdb;

		// Not get_var(): it answers null for an empty value too, and such a row is not an absent one.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );

		return null === $row ? null : (string) $row->option_value;
	}

	/**
	 * Store the state only if the option is still what was read: the same bytes (the collation of the column would take
	 * values that differ in letter case as equal), or still absent (add_option() would overwrite a row created meanwhile).
	 *
	 * @param string|null $raw   Value read_raw() gave.
	 * @param array       $state New state.
	 * @return bool False when another write got in between (or the query failed).
	 */
	private static function replace( $raw, array $state ) {
		global $wpdb;

		$value = maybe_serialize( $state );

		if ( null === $raw ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$written = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPTION_NAME, $value ) );
		} elseif ( $value === $raw ) {
			// Nothing to change: an update would report no row, as for a conflict.
			$written = 1;
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)", $value, self::OPTION_NAME, $raw ) );
		}

		self::forget_cached();

		return 1 === $written;
	}

	/**
	 * Drop the cached copies of the option: they may hold an old value.
	 *
	 * @return void
	 */
	private static function forget_cached() {
		wp_cache_delete( self::OPTION_NAME, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * orgId of the account of the current site as the database holds it now: a long process may still have the one of the
	 * account before in its cache, and would take a state of the new account for another one.
	 *
	 * @return string Empty when the site has no orgId.
	 */
	private static function read_org_id() {
		$options = maybe_unserialize( self::read_raw( Yespo_Marks::OPTIONS_NAME ) );

		if ( ! is_array( $options ) || empty( $options[ Yespo_Marks::ORG_ID_KEY ] ) ) {
			return '';
		}

		return (string) $options[ Yespo_Marks::ORG_ID_KEY ];
	}

	/**
	 * An empty orgId on either side is not an account change: the site has no account yet, or the state was never bound.
	 *
	 * @param string $state_org_id orgId the state belongs to.
	 * @param string $site_org_id  orgId of the account of the site.
	 * @return bool
	 */
	private static function is_other_account( $state_org_id, $site_org_id ) {
		return '' !== $site_org_id && '' !== $state_org_id && $site_org_id !== $state_org_id;
	}

	/**
	 * Reset a stored state that belongs to another account than the site's.
	 *
	 * @return void
	 */
	private static function reset_if_other_account() {
		// The state first, then the account: a key save stores the account before it resets the state.
		$stored = self::read_fresh();

		if ( null !== $stored && self::is_other_account( $stored['org_id'], self::read_org_id() ) ) {
			self::reset_for_account();
		}
	}
}
