<?php

namespace Yespo\Integrations\Esputnik;

use Yespo\Integrations\Webtracking\Yespo_Logger;
use Yespo\Integrations\Webtracking\Yespo_Logging_Remote;

/**
 * Retries of sends that failed for a temporary reason (no response, 429, 5xx) and the pause of the account.
 *
 * - The pause (site option "yespo_send_pause": until-timestamp and step) belongs to the account of the site. A temporary
 *   failure of any request starts or lengthens it (1, 3, 5, 10, 15 min, then 15 min), the first answer that is not a
 *   temporary error clears it. The initial export waits for it; a runtime send during an outage is queued at once.
 * - A retry is an Action Scheduler job (hook "yespo_send_retry", group "yespo") with the arguments: target blog id, item
 *   type, item id. The job lives in the store of the site the request came from (a job is run by the runner of the site
 *   that owns the store), the payload is built from fresh data when the job runs. The attempt number is kept in a site
 *   option of that site, outside the job arguments, so that arguments identify the item only.
 * - The job remembers the orgId of the account it was scheduled for (in the attempt option). A job that runs after the site
 *   got a key of another account is dropped without a request and without a flag. A job scheduled without an orgId runs as
 *   before.
 * - A job that runs on a site whose account is held by another site (a copy of a site, which carries the jobs of its source and
 *   queues jobs for other sites too) sends nothing: it is dropped, and its item is flagged ("change not sent") at the site it
 *   is aimed at when that is another site and the job is not stale.
 * - 6 retries; after the 6th failure the item is given up (local log).
 *
 * The class has no constructor: Initialize may instantiate it on every request.
 */
class Yespo_Send_Queue
{
	const HOOK = 'yespo_send_retry';
	const GROUP = 'yespo';
	const PAUSE_OPTION = 'yespo_send_pause';
	const ATTEMPT_OPTION_PREFIX = 'yespo_send_attempt_';

	const TYPE_CONTACT = 'contact';
	const TYPE_ORDER = 'order';

	// Outcome of one attempt to send an item.
	const SENT = 'sent';
	const TEMPORARY = 'temporary';
	const UNAUTHORIZED = 'unauthorized';
	const DATA = 'data';
	const MISSING = 'missing';
	const REFUSED = 'refused';
	const PAUSED = 'paused';

	// Seconds a request of a runtime send or of a retry may take.
	const REQUEST_TIMEOUT = 10;
	// Retries of one item after the first attempt.
	const MAX_RETRIES = 6;
	// Longest wait asked for by Retry-After that is obeyed, seconds.
	const MAX_RETRY_AFTER = 3600;
	// Pause by the number of failures in a row (the last value is the cap), seconds.
	const STEPS = array( 60, 180, 300, 600, 900 );
	// Longest part of a failed response kept for the log of a job.
	const MAX_LOGGED_BODY = 2000;

	/**
	 * Failure of the last in-request send that was not remote-logged (the job logs it).
	 *
	 * @var array
	 */
	private static $deferred_failure = array();

	/**
	 * Time (microtime) until which a visitor still waits for the end of the script, 0 when nobody waits. A remote log entry
	 * written by the send path must end before it.
	 *
	 * @var float
	 */
	private static $waiting_until = 0;

	/**
	 * A temporary error: no response (network error, timeout), 429 or 5xx.
	 *
	 * @param array $result Result of Yespo_Api_Client::request().
	 * @return bool
	 */
	public static function is_temporary( $result ) {
		return Yespo_Api_Client::is_unavailable( $result ) || Yespo_Api_Client::is_rate_limited( $result );
	}

	/**
	 * What the answer means for the item: sent (2xx, and 409 when asked), a temporary error, 401 or a data error.
	 *
	 * @param array $result           Result of Yespo_Api_Client::request().
	 * @param bool  $conflict_is_sent 409 counts as sent (a repeated single contact).
	 * @return string One of the outcome constants.
	 */
	public static function classify( $result, $conflict_is_sent = false ) {
		if ( self::is_temporary( $result ) ) {
			return self::TEMPORARY;
		}

		$code = (int) $result['code'];

		if ( ( $code >= 200 && $code < 300 ) || ( $conflict_is_sent && 409 === $code ) ) {
			return self::SENT;
		}

		return Yespo_Api_Client::is_unauthorized( $result ) ? self::UNAUTHORIZED : self::DATA;
	}

	/**
	 * A visitor waits for the end of the script until this time: the remote log of the sends takes only the time that is left.
	 *
	 * @param float $until Time (microtime), 0 when nobody waits.
	 * @return void
	 */
	public static function set_waiting_until( $until ) {
		self::$waiting_until = (float) $until;
	}

	/**
	 * The site starts with a new account: the pause belongs to the old one and is dropped. Called on the current site.
	 *
	 * @return void
	 */
	public static function clear_pause() {
		delete_option( self::PAUSE_OPTION );
	}

	/**
	 * Action Scheduler is there, started, and the retries can be queued.
	 *
	 * @return bool
	 */
	public function can_queue() {
		return class_exists( 'WooCommerce' )
			&& function_exists( 'as_has_scheduled_action' )
			&& function_exists( 'as_schedule_single_action' )
			&& did_action( 'action_scheduler_init' ) > 0;
	}

	/**
	 * The account has an unfinished outage (a pause record without a later success) and a job can be queued.
	 *
	 * @return bool
	 */
	public function should_queue_at_once() {
		return $this->has_pause() && $this->can_queue();
	}

	/**
	 * @return bool The pause record of the current site exists.
	 */
	public function has_pause() {
		return array() !== $this->get_pause();
	}

	/**
	 * @return int Until when the current site's account waits, 0 without a pause.
	 */
	public function get_pause_until() {
		$pause = $this->get_pause();

		return isset( $pause['until'] ) ? (int) $pause['until'] : 0;
	}

	/**
	 * The initial export and the jobs do not send while this is true.
	 *
	 * @return bool
	 */
	public function is_waiting() {
		return $this->get_pause_until() > time();
	}

	/**
	 * A request got a temporary error: start or lengthen the pause of the account.
	 *
	 * @param array $result Result of Yespo_Api_Client::request().
	 * @return int Until when the account waits.
	 */
	public function register_failure( $result ) {
		$pause = $this->get_pause();
		$now   = time();
		$step  = isset( $pause['step'] ) ? (int) $pause['step'] : 0;
		$until = isset( $pause['until'] ) ? (int) $pause['until'] : 0;

		// A failure that arrives while the account already waits (a request that started earlier) does not advance the step.
		if ( $until <= $now ) {
			$step  = min( $step + 1, count( self::STEPS ) );
			$until = $now + self::STEPS[ $step - 1 ];
		}

		if ( Yespo_Api_Client::is_rate_limited( $result ) && null !== $result['retry_after'] ) {
			$asked = (int) $result['retry_after'];

			if ( $asked > self::MAX_RETRY_AFTER ) {
				$this->log( 'RETRY-AFTER CAPPED', 'Yespo asked to wait ' . $asked . ' s, waiting ' . self::MAX_RETRY_AFTER . ' s' );
				$asked = self::MAX_RETRY_AFTER;
			}

			$until = max( $until, $now + $asked );
		}

		update_option( self::PAUSE_OPTION, array( 'until' => $until, 'step' => $step ), false );

		return $until;
	}

	/**
	 * An answer that is not a temporary error arrived: the outage is over.
	 *
	 * @return void
	 */
	public function register_success() {
		if ( false !== get_option( self::PAUSE_OPTION ) ) {
			delete_option( self::PAUSE_OPTION );
		}
	}

	/**
	 * Bookkeeping of one request to Yespo, called by the send classes with the result they got: the pause, and the remote
	 * log that the client does not write itself. A temporary error is not remote-logged in the request of a customer
	 * ($log_temporary false): the failure is kept and the job that is queued for it logs it. A 401 stores the idle state
	 * "unauthorized" of the current site and nothing else (no pause reset, no remote log).
	 *
	 * @param array  $result        Result of Yespo_Api_Client::request().
	 * @param string $type          Type of the request ("users", "orders" or empty), as the client's log_type.
	 * @param int    $offset        Offset of the request, as the client's offset.
	 * @param bool   $log_temporary The caller is a job or an export batch: write a temporary error to the remote log now.
	 * @param bool   $keep_failure  The caller queues a job for a temporary error: keep the failure for that job's log. Calls
	 *                              without a job pass false and write nothing to the remote log.
	 * @param bool   $remote_log    Write a final non-2xx answer (not 401, not 409) to the remote log. A caller that writes its own
	 *                              entry passes false.
	 * @return void
	 */
	public function after_request( $result, $type, $offset, $log_temporary, $keep_failure = false, $remote_log = true ) {
		if ( self::is_temporary( $result ) ) {
			$this->register_failure( $result );
			$failure = $this->describe_failure( $result, $type, $offset );

			if ( $log_temporary ) {
				$this->remote_log_failure( $failure );
			} elseif ( $keep_failure ) {
				self::$deferred_failure = $failure;
			}

			return;
		}

		// The key of the site is rejected: the site is idle from now on, the answer is not a sign that the account works.
		// Inside run_for_site() the current site is the target. The items are flagged by the places that know them.
		if ( Yespo_Site_State::set_unauthorized_from( $result ) ) {
			return;
		}

		$this->register_success();

		// 409 is a repeated single contact, counted as sent: not an error for the log.
		if ( 409 === (int) $result['code'] ) {
			return;
		}

		if ( ! $remote_log ) {
			return;
		}

		// A waiting visitor does not wait for the log: it gets the time that is left, and nothing when none is left.
		$left = null;

		if ( self::$waiting_until > 0 ) {
			$left = self::$waiting_until - microtime( true );

			if ( $left <= 0 ) {
				return;
			}
		}

		// Logging must not change what the caller does with the answer.
		try {
			Yespo_Logging_Remote::limit_time( $left );
			Yespo_Logging_Remote::export_data_dealing( $result['raw_body'], (int) $result['code'], $type, $offset );
		} catch ( \Throwable $e ) {
			unset( $e );
		} finally {
			Yespo_Logging_Remote::limit_time( null );
		}
	}

	/**
	 * Queue the retry of an item whose in-request send failed (or was skipped because of an outage). The job runs when the
	 * pause of the account ends. The target is the current site.
	 *
	 * @param string $type    TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $item_id User id or order id.
	 * @return bool False when the item is given up (logged).
	 */
	public function queue_item( $type, $item_id ) {
		$blog_id = (int) get_current_blog_id();
		$failure = self::$deferred_failure;

		self::$deferred_failure = array();

		if ( ! $this->can_queue() ) {
			$this->give_up( $blog_id, $type, $item_id, 'no queue available' );
			return false;
		}

		if ( ! $this->schedule( $blog_id, $type, $item_id, 1, max( time(), $this->get_pause_until() ), $failure ) ) {
			$this->give_up( $blog_id, $type, $item_id, 'the job could not be scheduled' );
			return false;
		}

		return true;
	}

	/**
	 * Handler of the retry job; runs on the site that owns the job store.
	 *
	 * @param int    $blog_id Blog id of the account the item belongs to.
	 * @param string $type    TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $item_id User id or order id.
	 * @return void
	 */
	public function run_job( $blog_id, $type, $item_id ) {
		$blog_id = (int) $blog_id;
		$item_id = (int) $item_id;
		$state   = $this->get_attempt_state( $blog_id, $type, $item_id );
		$attempt = $state['attempt'];
		$failure = $state['failure'];

		// The site the job is aimed at no longer exists (it was deleted after the job was queued, or the job is a copy that a
		// cloned site carries): there is nothing to send to and no options of that site to read, so the job is dropped quietly.
		if ( is_multisite() && $blog_id !== (int) get_current_blog_id() && ! get_site( $blog_id ) ) {
			$this->forget_attempt( $blog_id, $type, $item_id );
			return;
		}

		// A job that runs on a site whose account is held by another site sends nothing from here: it is a copy that a cloned
		// site carries, or a job the clone queued itself for another site (its own requests queue jobs in its store for any
		// site). The item is flagged at its site when that is another site and the job is not stale, so that site sends it
		// (a copy of a source job gives one idempotent re-send by the source); a job aimed at this site is dropped.
		if ( is_multisite() && Yespo_Account_Registry::is_taken_by_other() ) {
			$flagged = $blog_id !== (int) get_current_blog_id() && ! $this->is_stale( $blog_id, $state['org'] );

			if ( $flagged ) {
				Yespo_Change_Flags::set( $type, $item_id, $blog_id, false );
			}

			$this->forget_attempt( $blog_id, $type, $item_id );
			$this->log( 'RETRY DROPPED', $type . ' ' . $item_id . ' of site ' . $blog_id . ': the account of the site running the job is held by another site' . ( $flagged ? ', the item is flagged at site ' . $blog_id : ', not flagged' ) );
			return;
		}

		// A job of the account the site had before (a key of another account was saved since): nothing is sent for it and the
		// item is not flagged, the site sends its items to the new account by the export.
		if ( $this->is_stale( $blog_id, $state['org'] ) ) {
			$this->forget_attempt( $blog_id, $type, $item_id );
			$this->log( 'RETRY DROPPED', $type . ' ' . $item_id . ' of site ' . $blog_id . ': the site has another account now' );
			return;
		}

		$outcome = Yespo_Site_State::run_for_site(
			$blog_id,
			function () use ( $type, $item_id, $failure ) {
				return $this->attempt_item( $type, $item_id, $failure );
			}
		);

		// The account does not send now (the site is idle or gone): the item is given up, the site state decides what is next.
		if ( ! is_array( $outcome ) || ! isset( $outcome['status'] ) ) {
			$this->forget_attempt( $blog_id, $type, $item_id );
			$this->log( 'RETRY DROPPED', $type . ' ' . $item_id . ' of site ' . $blog_id . ': the site does not send' );
			// The item waits for the site (a site that is gone gets no flag).
			Yespo_Change_Flags::set( $type, $item_id, $blog_id, false );
			return;
		}

		// The account waits for a pause that is not over: the same attempt again when it ends, no request.
		if ( self::PAUSED === $outcome['status'] ) {
			if ( ! $this->schedule( $blog_id, $type, $item_id, $attempt, (int) $outcome['until'], $failure, true ) ) {
				$this->give_up( $blog_id, $type, $item_id, 'the job could not be rescheduled' );
			}

			return;
		}

		if ( self::TEMPORARY !== $outcome['status'] ) {
			// A 401 ends here without a retry: the item was flagged by the send itself and the site is idle until a key works.
			$this->forget_attempt( $blog_id, $type, $item_id );

			// The attempt was refused (the site, the key or WooCommerce were not ready): the item waits for the next try.
			if ( self::REFUSED === $outcome['status'] ) {
				Yespo_Change_Flags::set( $type, $item_id, $blog_id, false );
			}

			return;
		}

		if ( $attempt >= self::MAX_RETRIES ) {
			$this->give_up( $blog_id, $type, $item_id, 'retries exhausted' );
			return;
		}

		if ( ! $this->schedule( $blog_id, $type, $item_id, $attempt + 1, (int) $outcome['until'], array(), true ) ) {
			$this->give_up( $blog_id, $type, $item_id, 'the next job could not be scheduled' );
		}
	}

	/**
	 * The plugin is being deactivated on the current site: its pending retry jobs are cancelled and their items flagged
	 * ("change not sent") on the sites they were meant for, so they are sent when those sites can send. Nothing is done
	 * without Action Scheduler or on a site without WooCommerce (it has no job tables).
	 *
	 * @return int Number of jobs turned into flags.
	 */
	public function release_pending_jobs() {
		return $this->cancel_pending_jobs( true );
	}

	/**
	 * The current site starts with a new account (a key of another account was saved, or the site took over the account of a
	 * site that was not using it): its pending retry jobs are cancelled. A job aimed at this site belongs to the old account
	 * (or is a copy of a job of another site) and is just cancelled with its attempt state, the export sends the items to the
	 * new account. A job aimed at another site is cancelled and its item flagged there, as on deactivation, so that site sends
	 * it (an item that was sent already is sent again, which Yespo accepts).
	 *
	 * @return int Number of jobs cancelled.
	 */
	public function cancel_jobs_for_new_account() {
		return $this->cancel_pending_jobs( false );
	}

	/**
	 * One attempt of a job, inside the account's site.
	 *
	 * @param string $type    TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $item_id User id or order id.
	 * @param array  $failure Failure of the first attempt to remote-log (empty if none).
	 * @return array status (outcome constant) and, for a temporary error or a pause, until.
	 */
	private function attempt_item( $type, $item_id, $failure ) {
		$until = $this->get_pause_until();

		// One probe per account: while the pause lasts, nothing is sent.
		if ( $until > time() ) {
			return array( 'status' => self::PAUSED, 'until' => $until );
		}

		$this->remote_log_failure( $failure );

		if ( self::TYPE_CONTACT === $type ) {
			$outcome = ( new Yespo_Contact() )->retry_on_yespo( $item_id );
		} elseif ( self::TYPE_ORDER === $type ) {
			$outcome = ( new Yespo_Order() )->retry_on_yespo( $item_id );
		} else {
			$outcome = array( 'status' => self::REFUSED );
		}

		if ( self::TEMPORARY === $outcome['status'] ) {
			$outcome['until'] = $this->get_pause_until();
		}

		// The item no longer exists (or is not sent any more): nothing is left to send, so it needs no flag.
		if ( self::MISSING === $outcome['status'] ) {
			Yespo_Change_Flags::clear( $type, Yespo_Change_Flags::read( $type, array( $item_id ) ) );
		}

		return $outcome;
	}

	/**
	 * Schedule the job of an item on the site the request came from. A pending job of the same item is kept as it is.
	 *
	 * @param int    $blog_id        Target blog id.
	 * @param string $type           TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $item_id        User id or order id.
	 * @param int    $attempt        Number of the retry the job is.
	 * @param int    $when           Timestamp.
	 * @param array  $failure        Failure to remote-log when the job runs.
	 * @param bool   $from_job       Called by the job itself (its own action is still running).
	 * @return bool
	 */
	private function schedule( $blog_id, $type, $item_id, $attempt, $when, $failure, $from_job = false ) {
		if ( ! $this->can_queue() ) {
			return false;
		}

		// The account of the target, read before the switch to the site that owns the store.
		$org_id   = Yespo_Marks::get_org_id( $blog_id );
		$origin   = Yespo_Site_State::get_origin_blog_id();
		$switched = is_multisite() && (int) get_current_blog_id() !== $origin;

		if ( $switched ) {
			switch_to_blog( $origin );
		}

		try {
			$args = array( (int) $blog_id, (string) $type, (int) $item_id );

			if ( $this->has_pending_job( $args, $from_job ) ) {
				return true;
			}

			$state = array( 'attempt' => (int) $attempt, 'failure' => $failure );

			if ( '' !== $org_id ) {
				$state['org'] = $org_id;
			}

			update_option( $this->get_attempt_option_name( $blog_id, $type, $item_id ), $state, false );

			return 0 !== (int) as_schedule_single_action( (int) $when, self::HOOK, $args, self::GROUP );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * @param array $args     Job arguments.
	 * @param bool  $from_job Called by a running job: that job's own action does not count (as_has_scheduled_action()
	 *                        counts running actions too).
	 * @return bool A job of the item waits in the store of the current site.
	 */
	private function has_pending_job( $args, $from_job ) {
		if ( ! $from_job ) {
			return as_has_scheduled_action( self::HOOK, $args, self::GROUP );
		}

		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);

		return ! empty( $ids );
	}

	/**
	 * The item is given up: the retries are over. It is flagged (a flag that is already there keeps its time, so the item is
	 * tried again after the hour the flag was handed over with).
	 *
	 * @param int    $blog_id Target blog id.
	 * @param string $type    TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $item_id User id or order id.
	 * @param string $why     Reason.
	 * @return void
	 */
	private function give_up( $blog_id, $type, $item_id, $why ) {
		$this->forget_attempt( $blog_id, $type, $item_id );
		$this->log( 'RETRIES EXHAUSTED', $type . ' ' . $item_id . ' of site ' . $blog_id . ': ' . $why );
		Yespo_Change_Flags::set( $type, $item_id, $blog_id, false );
	}

	/**
	 * Attempt number and the failure to log of the job of an item (stored on the site that owns the job).
	 *
	 * @param int    $blog_id Target blog id.
	 * @param string $type    TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $item_id User id or order id.
	 * @return array attempt (int, 1 when unknown), failure (array) and org (orgId the job was scheduled for, empty when unknown).
	 */
	private function get_attempt_state( $blog_id, $type, $item_id ) {
		$state = get_option( $this->get_attempt_option_name( $blog_id, $type, $item_id ) );

		return array(
			'attempt' => ( is_array( $state ) && isset( $state['attempt'] ) ) ? max( 1, (int) $state['attempt'] ) : 1,
			'failure' => ( is_array( $state ) && ! empty( $state['failure'] ) && is_array( $state['failure'] ) ) ? $state['failure'] : array(),
			'org'     => ( is_array( $state ) && ! empty( $state['org'] ) ) ? (string) $state['org'] : '',
		);
	}

	/**
	 * The site has another account than the one the job was scheduled for. A job without a stored orgId, or a site without
	 * an orgId now, is not stale (it runs as before).
	 *
	 * @param int    $blog_id Target blog id.
	 * @param string $org_id  orgId stored with the job.
	 * @return bool
	 */
	private function is_stale( $blog_id, $org_id ) {
		if ( '' === $org_id ) {
			return false;
		}

		$current = Yespo_Marks::get_org_id( $blog_id );

		return '' !== $current && $current !== $org_id;
	}

	/**
	 * @param int    $blog_id Target blog id.
	 * @param string $type    TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $item_id User id or order id.
	 * @return void
	 */
	private function forget_attempt( $blog_id, $type, $item_id ) {
		delete_option( $this->get_attempt_option_name( $blog_id, $type, $item_id ) );
	}

	/**
	 * @param int    $blog_id Target blog id.
	 * @param string $type    TYPE_CONTACT or TYPE_ORDER.
	 * @param int    $item_id User id or order id.
	 * @return string
	 */
	private function get_attempt_option_name( $blog_id, $type, $item_id ) {
		return self::ATTEMPT_OPTION_PREFIX . md5( (int) $blog_id . '|' . $type . '|' . (int) $item_id );
	}

	/**
	 * @return array until and step of the pause of the current site, empty without a pause.
	 */
	private function get_pause() {
		$pause = get_option( self::PAUSE_OPTION );

		return ( is_array( $pause ) && isset( $pause['until'] ) ) ? $pause : array();
	}

	/**
	 * @param array  $result Result of Yespo_Api_Client::request().
	 * @param string $type   Type of the request.
	 * @param int    $offset Offset of the request.
	 * @return array What the remote log needs to describe the failure.
	 */
	private function describe_failure( $result, $type, $offset ) {
		return array(
			'code'   => (int) $result['code'],
			'body'   => substr( (string) $result['raw_body'], 0, self::MAX_LOGGED_BODY ),
			'error'  => (string) $result['error'],
			'type'   => (string) $type,
			'offset' => (int) $offset,
		);
	}

	/**
	 * Write a failed attempt (HTTP error, network error or timeout) to the remote log of the current site's account.
	 *
	 * @param array $failure Result of describe_failure(); nothing is written for an empty one.
	 * @return void
	 */
	private function remote_log_failure( $failure ) {
		if ( empty( $failure ) ) {
			return;
		}

		// Logging must not change what the caller does.
		try {
			if ( 0 === (int) $failure['code'] ) {
				Yespo_Logging_Remote::export_no_response( $failure['error'], $failure['type'], $failure['offset'] );
			} else {
				Yespo_Logging_Remote::export_data_dealing( $failure['body'], $failure['code'], $failure['type'], $failure['offset'] );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * @param string $property Short name of the entry.
	 * @param string $detail   What happened.
	 * @return void
	 */
	private function log( $property, $detail ) {
		( new Yespo_Logger() )->write_to_file( $property, array( 'blog' => (int) get_current_blog_id() ), $detail );
	}

	/**
	 * Cancel the pending retry jobs of the current site.
	 *
	 * @param bool $flag_own_site True flags the items of jobs aimed at the current site too (deactivation); false leaves them
	 *                            to the export (a new account).
	 * @return int Number of jobs cancelled.
	 */
	private function cancel_pending_jobs( $flag_own_site ) {
		if ( ! $this->can_queue() || ! Yespo_Site_State::is_plugin_active_on_site( 'woocommerce/woocommerce.php' ) ) {
			return 0;
		}

		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => -1,
			),
			'ids'
		);

		$store     = \ActionScheduler::store();
		$cancelled = 0;
		$current   = (int) get_current_blog_id();

		foreach ( (array) $ids as $id ) {
			$args = $store->fetch_action( $id )->get_args();

			if ( is_array( $args ) && 3 === count( $args ) ) {
				list( $blog_id, $type, $item_id ) = array_values( $args );

				if ( $flag_own_site || (int) $blog_id !== $current ) {
					Yespo_Change_Flags::set( (string) $type, (int) $item_id, (int) $blog_id, false );
				}

				$this->forget_attempt( (int) $blog_id, (string) $type, (int) $item_id );
			}

			$store->cancel_action( $id );
			$cancelled++;
		}

		return $cancelled;
	}
}
