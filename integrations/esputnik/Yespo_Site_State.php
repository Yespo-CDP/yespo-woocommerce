<?php

namespace Yespo\Integrations\Esputnik;

/**
 * Answers "may this site send data to Yespo, and if not, why".
 *
 * An idle site sends nothing (no export, no events, no tracking script) but keeps its key, marks and data.
 * Nothing is cached in the class: the answer is built from the stored state option, the site record and the key at
 * every call (all of them are read through the WordPress object cache), so a change made in the same request is
 * seen at once. The constructor does nothing: Initialize may instantiate it on every request.
 */
class Yespo_Site_State
{
	const OPTION_NAME = 'yespo_site_state';

	// The site is archived, marked as spam or deactivated (Multisite only).
	const REASON_SITE_FLAG = 'site_flag';
	// Yespo rejected the stored key (401).
	const REASON_UNAUTHORIZED = 'unauthorized';
	// The Yespo account is taken by another site.
	const REASON_ACCOUNT_TAKEN = 'account_taken';
	// There is no key to send with.
	const REASON_NO_KEY = 'no_key';
	// The plugin is not active on the site (Multisite): checked for a site other than the one the request started on.
	const REASON_PLUGIN_INACTIVE = 'plugin_inactive';

	/**
	 * Idle reasons kept in the site state option, in the order they are checked.
	 */
	const STORED_REASONS = array(
		self::REASON_UNAUTHORIZED,
		self::REASON_ACCOUNT_TAKEN,
	);

	/**
	 * Blog id the current run_for_site() chain started from; 0 outside of it.
	 *
	 * @var int
	 */
	private static $origin_blog_id = 0;

	/**
	 * Why the site sends nothing.
	 *
	 * @param int $blog_id Blog id, 0 for the current site. A single site always answers for itself.
	 * @return string Empty when the site may send, otherwise one of the REASON_* constants.
	 */
	public static function get_idle_reason( $blog_id = 0 ) {
		return self::detect_idle_reason( self::resolve_blog_id( $blog_id ) );
	}

	/**
	 * @param int $blog_id Blog id, 0 for the current site.
	 * @return bool
	 */
	public static function can_send( $blog_id = 0 ) {
		return '' === self::get_idle_reason( $blog_id );
	}

	/**
	 * Store an idle reason for the site.
	 *
	 * @param string $reason  One of the stored reasons (STORED_REASONS).
	 * @param int    $blog_id Blog id, 0 for the current site.
	 * @return bool False when the reason is not a stored one or the site does not exist.
	 */
	public static function set_state( $reason, $blog_id = 0 ) {
		if ( ! in_array( $reason, self::STORED_REASONS, true ) ) {
			return false;
		}

		$blog_id = self::resolve_blog_id( $blog_id );

		if ( ! self::site_exists( $blog_id ) ) {
			return false;
		}

		$state = self::get_state( $blog_id );

		$state[ $reason ] = time();

		self::write_state( $state, $blog_id );

		return true;
	}

	/**
	 * Remove stored idle reasons of the site.
	 *
	 * @param string[] $reasons Reasons to remove, empty for all of them.
	 * @param int      $blog_id Blog id, 0 for the current site.
	 * @return bool False when the site does not exist.
	 */
	public static function clear_state( $reasons = array(), $blog_id = 0 ) {
		$blog_id = self::resolve_blog_id( $blog_id );

		if ( ! self::site_exists( $blog_id ) ) {
			return false;
		}

		$state = self::get_state( $blog_id );

		if ( empty( $reasons ) ) {
			$state = array();
		} else {
			foreach ( (array) $reasons as $reason ) {
				unset( $state[ $reason ] );
			}
		}

		self::write_state( $state, $blog_id );

		return true;
	}

	/**
	 * A new key was accepted: the rejected-key and account-taken states no longer apply to the current site.
	 *
	 * @return bool
	 */
	public static function clear_after_key_save() {
		return self::clear_state( array( self::REASON_UNAUTHORIZED, self::REASON_ACCOUNT_TAKEN ) );
	}

	/**
	 * Stored idle reasons of the site.
	 *
	 * @param int $blog_id Blog id, 0 for the current site.
	 * @return array<string, int> Reason => time it was set.
	 */
	public static function get_state( $blog_id = 0 ) {
		$blog_id = self::resolve_blog_id( $blog_id );

		if ( ! self::site_exists( $blog_id ) ) {
			return array();
		}

		$state = self::read_option( self::OPTION_NAME, $blog_id );

		if ( ! is_array( $state ) ) {
			return array();
		}

		return array_intersect_key( $state, array_flip( self::STORED_REASONS ) );
	}

	/**
	 * Entry-point check: true when the current site may send, otherwise the refusal is logged and false returned.
	 *
	 * @param string $where Short name of the place that is about to send (goes to the log).
	 * @param array  $flag  Optional customer or order the place is about to send: 'type' (Yespo_Send_Queue::TYPE_CONTACT or
	 *                      TYPE_ORDER) and 'id'. When the site is idle the item gets a "change not sent" flag, so it is sent
	 *                      when the site can send again. A site that was never connected (no key) flags nothing: the
	 *                      initial export sends everything.
	 * @return bool
	 */
	public static function gate( $where, $flag = array() ) {
		$reason = self::get_idle_reason();

		if ( '' === $reason ) {
			return true;
		}

		self::log_not_sent( $where, 'site is idle: ' . $reason );

		if ( ! empty( $flag['type'] ) && ! empty( $flag['id'] ) && self::REASON_NO_KEY !== $reason ) {
			Yespo_Change_Flags::set( $flag['type'], $flag['id'] );
		}

		return false;
	}

	/**
	 * Write a "not sent" entry to the plugin's local log (uploads/yespo-cdp). The same place and reason is written at most
	 * once an hour, so a site that stays idle does not fill the log on every cron run or request. The detail (a user id,
	 * a count) is only added to the entry and does not take part in that.
	 *
	 * @param string $where  Short name of the place that did not send.
	 * @param string $why    What stopped it.
	 * @param string $detail Optional detail for the entry.
	 * @return void
	 */
	public static function log_not_sent( $where, $why, $detail = '' ) {
		$key = 'yespo_not_sent_' . md5( $where . '|' . $why );

		if ( get_transient( $key ) ) {
			return;
		}

		set_transient( $key, 1, HOUR_IN_SECONDS );

		( new \Yespo\Integrations\Webtracking\Yespo_Logger() )->write_to_file(
			'NOT SENT',
			array(
				'where' => $where,
				'blog'  => (int) get_current_blog_id(),
			),
			'' === $detail ? $why : $why . ' (' . $detail . ')'
		);
	}

	/**
	 * Run a send on another site of the network (the account of that site, its key, its log tables, its language).
	 * Switches to the site, checks that site's state, sets its locale, runs the callback and switches back in any case.
	 * On a single site, or when the target is the current site, nothing is switched: only the check and the callback.
	 *
	 * Build every object that sends (Yespo_Contact, Yespo_Order and the like) INSIDE the callback: such objects remember
	 * the site they were built on and refuse to send from another one.
	 *
	 * @param int      $blog_id  Target blog id.
	 * @param callable $callback Called without arguments inside the target site.
	 * @return mixed The callback result; null when the callback did not run (the target is idle or does not exist).
	 */
	public static function run_for_site( $blog_id, $callback ) {
		$blog_id = self::resolve_blog_id( $blog_id );

		if ( ! self::site_exists( $blog_id ) ) {
			self::log_not_sent( 'send to site', 'the site does not exist', 'site ' . $blog_id );
			return null;
		}

		if ( ! is_multisite() || (int) get_current_blog_id() === $blog_id ) {
			return self::gate( 'send to site' ) ? call_user_func( $callback ) : null;
		}

		$previous_origin = self::$origin_blog_id;
		if ( 0 === $previous_origin ) {
			self::$origin_blog_id = (int) get_current_blog_id();
		}

		switch_to_blog( $blog_id );
		$locale_switched = false;

		try {
			if ( ! self::gate( 'send to site' ) ) {
				return null;
			}

			$locale_switched = switch_to_locale( self::get_site_locale() );

			return call_user_func( $callback );
		} finally {
			if ( $locale_switched ) {
				restore_previous_locale();
			}

			restore_current_blog();
			self::$origin_blog_id = $previous_origin;
		}
	}

	/**
	 * Site the current request or job belongs to: inside run_for_site() the site it was called from, otherwise the current
	 * site. Jobs of the send queue live in the store of this site.
	 *
	 * @return int
	 */
	public static function get_origin_blog_id() {
		return self::$origin_blog_id > 0 ? self::$origin_blog_id : (int) get_current_blog_id();
	}

	/**
	 * Guard of the send objects that remember the site they were built on: false (logged, and a developer notice
	 * under WP_DEBUG) when the current site is another one, so a send never goes to the wrong account.
	 *
	 * @param int    $built_on_blog Blog id the object was built on.
	 * @param string $where         Short name of the place that is about to send.
	 * @return bool
	 */
	public static function is_built_on_current_site( $built_on_blog, $where ) {
		$current = (int) get_current_blog_id();

		if ( (int) $built_on_blog === $current ) {
			return true;
		}

		$message = sprintf( 'The object was built on site %d and is used on site %d; build send objects inside run_for_site().', (int) $built_on_blog, $current );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			_doing_it_wrong( esc_html( $where ), esc_html( $message ), esc_html( YESPO_VERSION ) );
		}

		self::log_not_sent( $where, 'object used on another site', 'built on ' . (int) $built_on_blog . ', used on ' . $current );

		return false;
	}

	/**
	 * Is a plugin active on a site: in the plugins of the site, or network-activated (installs from before network
	 * activation was refused). The site is not switched.
	 *
	 * @param string $plugin  Plugin basename ("woocommerce/woocommerce.php").
	 * @param int    $blog_id Blog id, 0 for the current site.
	 * @return bool
	 */
	public static function is_plugin_active_on_site( $plugin, $blog_id = 0 ) {
		$blog_id = self::resolve_blog_id( $blog_id );
		$site    = is_multisite() ? get_site( $blog_id ) : null;

		if ( is_multisite() && ! $site ) {
			return false;
		}

		$active = self::read_option( 'active_plugins', $blog_id );

		if ( is_array( $active ) && in_array( $plugin, $active, true ) ) {
			return true;
		}

		if ( ! is_multisite() ) {
			return false;
		}

		$network = get_network_option( (int) $site->network_id, 'active_sitewide_plugins', array() );

		return is_array( $network ) && isset( $network[ $plugin ] );
	}

	/**
	 * Is this plugin active on a site.
	 *
	 * @param int $blog_id Blog id, 0 for the current site.
	 * @return bool
	 */
	public static function is_active_on_site( $blog_id = 0 ) {
		return self::is_plugin_active_on_site( plugin_basename( YESPO_PLUGIN_ABSOLUTE ), $blog_id );
	}

	/**
	 * @param int $blog_id Blog id.
	 * @return string
	 */
	private static function detect_idle_reason( $blog_id ) {
		if ( is_multisite() && self::is_site_flagged( $blog_id ) ) {
			return self::REASON_SITE_FLAG;
		}

		// A site the request did not start on that does not run the plugin cannot take the data (nothing there handles it):
		// the change waits as a flag until the plugin is active there again. The site of the request is running the plugin.
		if ( is_multisite() && $blog_id !== self::get_origin_blog_id() && ! self::is_active_on_site( $blog_id ) ) {
			return self::REASON_PLUGIN_INACTIVE;
		}

		// The account of the site is held by another site of the network. Checked before the stored reasons: a cloned site
		// carries the source's copied stored state, and it must show that the account is taken, not the source's reason.
		if ( is_multisite() && Yespo_Account_Registry::is_taken_by_other( $blog_id ) ) {
			return self::REASON_ACCOUNT_TAKEN;
		}

		$state = self::get_state( $blog_id );

		foreach ( self::STORED_REASONS as $reason ) {
			if ( isset( $state[ $reason ] ) ) {
				return $reason;
			}
		}

		if ( ! self::has_key( $blog_id ) ) {
			return self::REASON_NO_KEY;
		}

		return '';
	}

	/**
	 * Locale of the current site as the site itself would use it (its own setting, then the network setting;
	 * empty means English).
	 *
	 * @return string
	 */
	private static function get_site_locale() {
		$locale = get_option( 'WPLANG' );

		if ( false === $locale ) {
			$locale = get_site_option( 'WPLANG' );
		}

		return empty( $locale ) ? 'en_US' : (string) $locale;
	}

	/**
	 * A single site always exists; in Multisite the site must be in the network.
	 *
	 * @param int $blog_id Resolved blog id.
	 * @return bool
	 */
	private static function site_exists( $blog_id ) {
		return ! is_multisite() || (bool) get_site( $blog_id );
	}

	/**
	 * Archived, spam or deleted site (a site missing from the network counts as deleted).
	 *
	 * @param int $blog_id Blog id.
	 * @return bool
	 */
	private static function is_site_flagged( $blog_id ) {
		$site = get_site( $blog_id );

		if ( ! $site ) {
			return true;
		}

		return ! empty( (int) $site->archived ) || ! empty( (int) $site->spam ) || ! empty( (int) $site->deleted );
	}

	/**
	 * Does the site have an API key.
	 *
	 * @param int $blog_id Blog id, 0 for the current site.
	 * @return bool
	 */
	public static function has_key( $blog_id = 0 ) {
		$options = self::read_option( 'yespo_options', self::resolve_blog_id( $blog_id ) );

		return is_array( $options ) && ! empty( $options['yespo_api_key'] );
	}

	/**
	 * A Yespo answer made with the stored key of the site: a 401 means the key is rejected, so the site is idle from now on
	 * (stored state "unauthorized") until a key is saved or the key check of the admin page gets a 200. Nothing is stored for
	 * any other answer. Never call it for a call made with a key that is not stored yet (the key save).
	 *
	 * @param array $result  Result of Yespo_Api_Client::request().
	 * @param int   $blog_id Blog id of the site whose key made the call, 0 for the current site.
	 * @return bool True when the answer was a 401.
	 */
	public static function set_unauthorized_from( $result, $blog_id = 0 ) {
		if ( ! Yespo_Api_Client::is_unauthorized( $result ) ) {
			return false;
		}

		// The time of the first 401 stays: the state is written once.
		$state = self::get_state( $blog_id );

		if ( ! isset( $state[ self::REASON_UNAUTHORIZED ] ) ) {
			self::set_state( self::REASON_UNAUTHORIZED, $blog_id );
		}

		return true;
	}

	/**
	 * Has the current site stopped being one that sends while this process was working: the plugin was deactivated on it, or
	 * another site took its account over? Both are read from the database, for a long process right before a request.
	 *
	 * @return bool
	 */
	public static function has_stopped_sending() {
		global $wpdb;

		if ( Yespo_Account_Registry::is_taken_now() ) {
			return true;
		}

		// Not get_option(): the list the process read at its start is still in its cache.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$active = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'active_plugins' ) ) );
		$plugin = plugin_basename( YESPO_PLUGIN_ABSOLUTE );

		if ( is_array( $active ) && in_array( $plugin, $active, true ) ) {
			return false;
		}

		// Network-activated: installations from before network activation was refused.
		$network = is_multisite() ? get_network_option( get_current_network_id(), 'active_sitewide_plugins', array() ) : array();

		return ! isset( $network[ $plugin ] );
	}

	/**
	 * @param array $state   Reason => time.
	 * @param int   $blog_id Blog id.
	 * @return void
	 */
	private static function write_state( $state, $blog_id ) {
		if ( self::is_other_site( $blog_id ) ) {
			if ( empty( $state ) ) {
				delete_blog_option( $blog_id, self::OPTION_NAME );
			} else {
				update_blog_option( $blog_id, self::OPTION_NAME, $state );
			}
			return;
		}

		if ( empty( $state ) ) {
			delete_option( self::OPTION_NAME );
		} else {
			update_option( self::OPTION_NAME, $state );
		}
	}

	/**
	 * Option of the current site, or of another site of the network (Multisite only).
	 *
	 * @param string $name    Option name.
	 * @param int    $blog_id Blog id.
	 * @return mixed
	 */
	private static function read_option( $name, $blog_id ) {
		if ( self::is_other_site( $blog_id ) ) {
			return get_blog_option( $blog_id, $name, false );
		}

		return get_option( $name, false );
	}

	/**
	 * @param int $blog_id Resolved blog id.
	 * @return bool
	 */
	private static function is_other_site( $blog_id ) {
		return is_multisite() && $blog_id !== (int) get_current_blog_id();
	}

	/**
	 * @param int $blog_id Blog id, 0 for the current site.
	 * @return int The current site on a single site install, whatever id is given.
	 */
	private static function resolve_blog_id( $blog_id ) {
		$blog_id = (int) $blog_id;

		if ( $blog_id <= 0 || ! is_multisite() ) {
			return (int) get_current_blog_id();
		}

		return $blog_id;
	}
}
