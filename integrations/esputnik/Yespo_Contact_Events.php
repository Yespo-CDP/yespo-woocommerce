<?php

namespace Yespo\Integrations\Esputnik;

/**
 * Runtime contact events: a customer registers, shows first activity, or changes the profile.
 *
 * The hooks only record who is concerned (and where the event happened); nothing is sent in the hook. One sender runs at
 * the end of the request (the "shutdown" action, after the session of WooCommerce is saved and the queue of Action
 * Scheduler is started) and sends every customer once per account, built from the customer as it is saved by then:
 * WooCommerce fires the profile hooks several times per save, before the billing fields are written.
 *
 * - Profile change: the contact is updated in every account where the customer has a valid mark (Yespo_Marks). A single
 *   site sends to its own account also when the customer has no mark yet.
 * - Registration on the front of a site: the contact goes to that site. A user created or added in the admin area, by
 *   WP-CLI, by the REST API or by the network sign-up goes to the site that owns the customer (the selection of the initial
 *   export for one customer); a customer without an owner waits for the first activity.
 * - First activity (login, password reset, add to cart, the account pages of WooCommerce): a customer without a valid mark
 *   anywhere is sent to the site of the activity.
 *
 * Where the web server can end the response (FastCGI, LiteSpeed) it is ended first and the sends take their time. On a
 * web request that cannot be ended early the customer waits, so each request is short and the whole sender has a budget;
 * what does not fit is flagged ("change not sent") for the sites that have the customer marked, the rest is left to the
 * initial export. Cron, Action Scheduler and WP-CLI requests have nobody waiting and are not limited.
 *
 * Data: a customer in a request is sent at most once per account. A customer that WooCommerce's personal data eraser saved
 * in the request is not sent to any account (the eraser outside the admin AJAX request is caught by its filter). Not here:
 * deletion and erasure, order events.
 *
 * The class has no constructor: Initialize may instantiate it on every request.
 */
class Yespo_Contact_Events
{
	// Priority of the sender on "shutdown": after the session of WooCommerce (20) and the async runner of Action Scheduler (10).
	const SHUTDOWN_PRIORITY = 30;

	// Customers one request sends; the others with a mark are flagged, the others are left to the initial export.
	const MAX_USERS = 20;

	// Where a user was created.
	const PATH_FRONT = 'front';
	const PATH_ADMIN = 'admin';

	// Seconds one request may take while the customer waits for the response, and the time after which no new send starts.
	const WAITING_TIMEOUT = 5;
	const WAITING_BUDGET = 3;

	// Name of the AJAX action of the personal data eraser of WordPress.
	const ERASE_ACTION = 'wp-privacy-erase-personal-data';

	/**
	 * Customers whose profile changed in this request (id => true).
	 *
	 * @var array
	 */
	private static $changed = array();

	/**
	 * Users created in this request (id => blog id the request ran on and the path they were created by).
	 *
	 * @var array
	 */
	private static $created = array();

	/**
	 * Customers that showed activity in this request (id => blog id of the activity).
	 *
	 * @var array
	 */
	private static $activity = array();

	/**
	 * Customers that WooCommerce's personal data eraser saved in this request (id => true).
	 *
	 * @var array
	 */
	private static $erased = array();

	/**
	 * The sender is hooked to "shutdown".
	 *
	 * @var bool
	 */
	private static $hooked = false;

	/**
	 * The sender is running (events are not recorded then).
	 *
	 * @var bool
	 */
	private static $sending = false;

	/**
	 * The visitor waits for the end of the script (set when the first request to Yespo starts; null before that).
	 *
	 * @var bool|null
	 */
	private static $waiting = null;

	/**
	 * Time (microtime) after which no new request starts while the visitor waits; 0 without a limit.
	 *
	 * @var float
	 */
	private static $deadline = 0;

	/**
	 * Hook the collectors to the events that concern a customer.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'profile_update', array( __CLASS__, 'on_profile_change' ), 10, 1 );
		add_action( 'woocommerce_update_customer', array( __CLASS__, 'on_profile_change' ), 10, 1 );
		add_action( 'woocommerce_save_account_details', array( __CLASS__, 'on_account_details_saved' ), 10, 1 );
		add_action( 'woocommerce_customer_save_address', array( __CLASS__, 'on_address_saved' ), 10, 1 );
		add_action( 'user_register', array( __CLASS__, 'on_user_register' ), 10, 1 );
		add_action( 'wpmu_new_user', array( __CLASS__, 'on_network_user_created' ), 10, 1 );
		add_action( 'add_user_to_blog', array( __CLASS__, 'on_user_added_to_site' ), 10, 1 );
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
		add_action( 'after_password_reset', array( __CLASS__, 'on_password_reset' ), 10, 1 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add_to_cart' ), 10, 0 );
		add_filter( 'woocommerce_privacy_erase_personal_data_customer', array( __CLASS__, 'on_customer_erased' ), 10, 2 );
	}

	/**
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function on_profile_change( $user_id ) {
		self::record_change( $user_id );
	}

	/**
	 * "Account details" of the account pages of WooCommerce: a change of the profile and an activity of the customer.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function on_account_details_saved( $user_id ) {
		self::record_change( $user_id );
		self::record_activity( $user_id );
	}

	/**
	 * Address form: a change of the profile; on the front also an activity of the customer (an admin editing the user is not).
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function on_address_saved( $user_id ) {
		self::record_change( $user_id );

		if ( ! is_admin() ) {
			self::record_activity( $user_id );
		}
	}

	/**
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function on_user_register( $user_id ) {
		self::record_created( $user_id, self::is_admin_request() ? self::PATH_ADMIN : self::PATH_FRONT );
	}

	/**
	 * A user made by the network (Network Admin, the sign-up activation): never a self-registration on a site.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function on_network_user_created( $user_id ) {
		self::record_created( $user_id, self::PATH_ADMIN );
	}

	/**
	 * A user added to a site by an administrator. The addition of a customer by WooCommerce on the front is not recorded: the
	 * activity of the customer decides there.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function on_user_added_to_site( $user_id ) {
		if ( self::is_admin_request() ) {
			self::record_created( $user_id, self::PATH_ADMIN );
		}
	}

	/**
	 * @param string          $user_login Login.
	 * @param \WP_User|object $user       User.
	 * @return void
	 */
	public static function on_login( $user_login, $user = null ) {
		if ( $user instanceof \WP_User ) {
			self::record_activity( $user->ID );
		}
	}

	/**
	 * @param \WP_User|object $user User.
	 * @return void
	 */
	public static function on_password_reset( $user ) {
		if ( $user instanceof \WP_User ) {
			self::record_activity( $user->ID );
		}
	}

	/**
	 * @return void
	 */
	public static function on_add_to_cart() {
		self::record_activity( get_current_user_id() );
	}

	/**
	 * The customer eraser of WooCommerce has saved the customer. The filter value is returned as it is.
	 *
	 * @param mixed $response Response of the eraser.
	 * @param mixed $customer The customer (WC_Customer).
	 * @return mixed
	 */
	public static function on_customer_erased( $response, $customer = null ) {
		if ( is_object( $customer ) && is_callable( array( $customer, 'get_id' ) ) ) {
			$user_id = absint( $customer->get_id() );

			if ( $user_id ) {
				self::$erased[ $user_id ] = true;
			}
		}

		return $response;
	}

	/**
	 * The sender of the request. Called by "shutdown"; also callable by hand (WP-CLI scripts that end without it).
	 *
	 * @return void
	 */
	public static function send_all() {
		if ( self::$sending ) {
			return;
		}

		$changed  = self::$changed;
		$created  = self::$created;
		$activity = self::$activity;

		self::$changed  = array();
		self::$created  = array();
		self::$activity = array();

		// An erased customer is sent nowhere (before the per-request limit counts customers).
		if ( ! empty( self::$erased ) ) {
			$changed  = array_diff_key( $changed, self::$erased );
			$created  = array_diff_key( $created, self::$erased );
			$activity = array_diff_key( $activity, self::$erased );
		}

		$user_ids = array_unique( array_merge( array_keys( $changed ), array_keys( $created ), array_keys( $activity ) ) );

		if ( empty( $user_ids ) ) {
			return;
		}

		self::$sending = true;

		try {
			// The sends go on when the visitor leaves.
			ignore_user_abort( true );

			// Code that switched to a site and did not come back (the Network Admin screens that add a user to a site) leaves
			// the request on another site; the site of every event was recorded, the sender works from the site the request began on.
			while ( function_exists( 'ms_is_switched' ) && ms_is_switched() ) {
				restore_current_blog();
			}

			// The response is ended (where the server can) only when the first request to Yespo is about to start: a request that
			// sends nothing (a login of a customer that is marked) is not held back.
			self::$waiting  = null;
			self::$deadline = 0;

			self::send_users( $user_ids, $changed, $created, $activity );
		} finally {
			self::$sending = false;

			Yespo_Send_Queue::set_waiting_until( 0 );
		}
	}

	/**
	 * @param int $user_id User id.
	 * @return void
	 */
	private static function record_change( $user_id ) {
		$user_id = absint( $user_id );

		if ( ! $user_id || ! self::can_record() ) {
			return;
		}

		self::$changed[ $user_id ] = true;
		self::hook_sender();
	}

	/**
	 * @param int    $user_id User id.
	 * @param string $path    PATH_FRONT or PATH_ADMIN; an admin path stays admin.
	 * @return void
	 */
	private static function record_created( $user_id, $path ) {
		$user_id = absint( $user_id );

		if ( ! $user_id || ! self::can_record() ) {
			return;
		}

		if ( isset( self::$created[ $user_id ] ) && self::PATH_ADMIN === self::$created[ $user_id ]['path'] ) {
			return;
		}

		self::$created[ $user_id ] = array(
			'blog' => (int) get_current_blog_id(),
			'path' => $path,
		);
		self::hook_sender();
	}

	/**
	 * First activity is decided by the sender; the request only notes the site. A site without a key has nothing to send to.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	private static function record_activity( $user_id ) {
		$user_id = absint( $user_id );

		if ( ! $user_id || isset( self::$activity[ $user_id ] ) || ! self::can_record() || ! Yespo_Site_State::has_key() ) {
			return;
		}

		self::$activity[ $user_id ] = (int) get_current_blog_id();
		self::hook_sender();
	}

	/**
	 * Events are not recorded while the sender runs, while WordPress installs or upgrades itself (the first administrator and
	 * the administrator of a new site are made then, before the plugin has anything to send with) and during an erasure of
	 * personal data (the erasure saves the customer; it must not send the customer to other accounts). The page that activates
	 * a user from the e-mail link runs in the installing mode too, and its user is recorded.
	 *
	 * @return bool
	 */
	private static function can_record() {
		global $pagenow;

		if ( self::$sending || ( wp_installing() && 'wp-activate.php' !== $pagenow ) ) {
			return false;
		}

		if ( doing_action( 'wp_ajax_' . self::ERASE_ACTION ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return ! ( isset( $_POST['action'] ) && self::ERASE_ACTION === sanitize_text_field( wp_unslash( $_POST['action'] ) ) );
	}

	/**
	 * @return void
	 */
	private static function hook_sender() {
		if ( self::$hooked ) {
			return;
		}

		self::$hooked = true;
		add_action( 'shutdown', array( __CLASS__, 'send_all' ), self::SHUTDOWN_PRIORITY );
	}

	/**
	 * The request creates a user for somebody else: the admin area, WP-CLI, or the REST API of a user who may create users.
	 * (is_admin() alone is not enough: the activation page and WP-CLI are not admin screens.)
	 *
	 * @return bool
	 */
	private static function is_admin_request() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}

		if ( is_admin() ) {
			return true;
		}

		return defined( 'REST_REQUEST' ) && REST_REQUEST && current_user_can( 'create_users' );
	}

	/**
	 * Nobody waits for the response: cron, WP-CLI, an Action Scheduler run.
	 *
	 * @return bool
	 */
	private static function is_background_request() {
		return wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || did_action( 'action_scheduler_before_execute' ) > 0;
	}

	/**
	 * End the response to the visitor and go on working, where the server can do it.
	 *
	 * @return bool False when the visitor keeps waiting for the end of the script.
	 */
	private static function finish_response() {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
			return true;
		}

		if ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
			return true;
		}

		return false;
	}

	/**
	 * Send the customers of the request.
	 *
	 * @param int[] $user_ids Customers concerned.
	 * @param array $changed  Customers whose profile changed (id => true).
	 * @param array $created  Created users (id => blog, path).
	 * @param array $activity Customers with an activity (id => blog id).
	 * @return void
	 */
	private static function send_users( $user_ids, $changed, $created, $activity ) {
		$sent = 0;

		foreach ( $user_ids as $user_id ) {
			$targets = self::get_targets( $user_id, $changed, $created, $activity );

			if ( empty( $targets ) ) {
				continue;
			}

			$sent++;

			foreach ( $targets as $target ) {
				$over = $sent > self::MAX_USERS || ( true === self::$waiting && microtime( true ) >= self::$deadline );

				if ( $over ) {
					self::defer( $user_id, $target );
					continue;
				}

				self::send_target( $user_id, $target );
			}
		}
	}

	/**
	 * Sites a customer is sent to.
	 *
	 * @param int   $user_id  User id.
	 * @param array $changed  Customers whose profile changed.
	 * @param array $created  Created users.
	 * @param array $activity Customers with an activity.
	 * @return array[] Each: blog (target site, 0 for the owner rule: the sites the user is a member of), marked (the customer
	 *                 has a valid mark there).
	 */
	private static function get_targets( $user_id, $changed, $created, $activity ) {
		$marked_sites = Yespo_Marks::get_valid_mark_sites( $user_id );
		$targets      = array();

		// A customer that was sent before: a change of the profile updates every account that has it.
		if ( ! empty( $marked_sites ) ) {
			if ( isset( $changed[ $user_id ] ) ) {
				foreach ( $marked_sites as $blog_id ) {
					$targets[] = array( 'blog' => (int) $blog_id, 'marked' => true );
				}
			}

			return $targets;
		}

		// A single site has one account: any event sends the customer to it.
		if ( ! is_multisite() ) {
			return array( array( 'blog' => (int) get_current_blog_id(), 'marked' => false ) );
		}

		// Without a mark anywhere only an explicit sign counts (an edit by an administrator is not one).
		if ( isset( $activity[ $user_id ] ) ) {
			return array( array( 'blog' => (int) $activity[ $user_id ], 'marked' => false ) );
		}

		if ( isset( $created[ $user_id ] ) ) {
			if ( self::PATH_FRONT === $created[ $user_id ]['path'] ) {
				return array( array( 'blog' => (int) $created[ $user_id ]['blog'], 'marked' => false ) );
			}

			return array( array( 'blog' => 0, 'marked' => false ) );
		}

		return $targets;
	}

	/**
	 * Send one customer to the account of one site, or to the account of the site that owns the customer.
	 *
	 * @param int       $user_id User id.
	 * @param array     $target  See get_targets().
	 * @return void
	 */
	private static function send_target( $user_id, $target ) {
		$blogs = $target['blog'] > 0 ? array( $target['blog'] ) : array_keys( get_blogs_of_user( $user_id, true ) );

		foreach ( $blogs as $blog_id ) {
			$blog_id = (int) $blog_id;
			$reason  = Yespo_Site_State::get_idle_reason( $blog_id );

			if ( '' !== $reason ) {
				// A site that has no key never had the customer; the other reasons keep the change for the site.
				if ( $target['marked'] && Yespo_Site_State::REASON_NO_KEY !== $reason ) {
					Yespo_Change_Flags::set( Yespo_Send_Queue::TYPE_CONTACT, $user_id, $blog_id );
					Yespo_Site_State::log_not_sent( 'contact event', 'site is idle: ' . $reason, 'user ' . $user_id . ', site ' . $blog_id );
				}

				continue;
			}

			$owner_rule = 0 === $target['blog'];

			Yespo_Site_State::run_for_site(
				$blog_id,
				function () use ( $user_id, $owner_rule ) {
					if ( $owner_rule && ! ( new Yespo_Export_Users() )->is_selected( $user_id ) ) {
						return false;
					}

					// The time a request may take depends on whether the visitor waits for the end of the script.
					self::prepare_requests();

					$timeout = self::$waiting ? self::WAITING_TIMEOUT : Yespo_Send_Queue::REQUEST_TIMEOUT;

					return ( new Yespo_Contact() )->send_at_request_end( $user_id, $timeout, self::$deadline );
				}
			);
		}
	}

	/**
	 * Called before the first request to Yespo of the request: ends the response to the visitor where the server can, and starts
	 * the budget of the visitor who has to wait for the end of the script.
	 *
	 * @return void
	 */
	private static function prepare_requests() {
		if ( null !== self::$waiting ) {
			return;
		}

		self::$waiting = ! self::is_background_request() && ! self::finish_response();

		if ( self::$waiting ) {
			self::$deadline = microtime( true ) + self::WAITING_BUDGET;

			Yespo_Send_Queue::set_waiting_until( self::$deadline );
		}
	}

	/**
	 * A customer that does not fit into the request: flagged where the customer has a mark and the site has a key (the flag is
	 * sent by the next run of the cron of the site), otherwise left to the initial export.
	 *
	 * @param int   $user_id User id.
	 * @param array $target  See get_targets().
	 * @return void
	 */
	private static function defer( $user_id, $target ) {
		// A site without a key never had the customer: no flag there.
		if ( $target['marked'] && Yespo_Site_State::REASON_NO_KEY !== Yespo_Site_State::get_idle_reason( $target['blog'] ) ) {
			Yespo_Change_Flags::set( Yespo_Send_Queue::TYPE_CONTACT, $user_id, $target['blog'] );
		}

		Yespo_Site_State::log_not_sent( 'contact event', 'the request has sent as much as it may, the rest waits for the flag or the export', 'user ' . $user_id );
	}
}
