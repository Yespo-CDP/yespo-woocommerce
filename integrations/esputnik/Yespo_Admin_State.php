<?php

namespace Yespo\Integrations\Esputnik;

use Yespo\Integrations\Webpush\Yespo_Web_Push;
use Yespo\Integrations\Webtracking\Yespo_Site_Url;
use Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script;

/**
 * What the admin pages tell about the Yespo connection of the current site: the admin notices and the status line of the
 * plugin page are built from this state.
 *
 * Everything here is read from the site itself (options, the registry in the network options, local tables): nothing calls
 * Yespo, so no admin page load makes a request to it. The class has no constructor: Initialize may instantiate it on every
 * request.
 */
class Yespo_Admin_State
{
	/**
	 * State of the connection of the current site.
	 *
	 * Always: reason (idle reason of the site, empty when it sends), pause_until (the account waits after a temporary error
	 * until this time, 0 when it does not wait), webpush_message (Yespo's message when web push is unavailable), tracking_error
	 * (message when the tracking domain is not registered), address_changed (old, new and time of a site address change that
	 * was not dismissed, empty array when none).
	 * Only for a site that sends and only with $full: migrating (the data is updated after a plugin update), catch_up (the site
	 * has "change not sent" flags), held_domain (the domain Yespo holds), webpush_registered, tracking_registered. For an idle
	 * site the stored web push and tracking states are not reported: a copy of a site carries the ones of its source.
	 *
	 * @param bool $full Also the parts only the status line of the plugin page needs (they cost a few queries).
	 * @return array
	 */
	public static function get( $full = false ) {
		$options = get_option( Yespo_Marks::OPTIONS_NAME, array() );
		$options = is_array( $options ) ? $options : array();
		$reason  = Yespo_Site_State::get_idle_reason();

		$state = array(
			'reason'              => $reason,
			'pause_until'         => 0,
			'webpush_message'     => '',
			'tracking_error'      => '',
			'address_changed'     => array(),
			'migrating'           => false,
			'catch_up'            => false,
			'held_domain'         => '',
			'webpush_registered'  => false,
			'tracking_registered' => false,
		);

		if ( '' !== $reason ) {
			return $state;
		}

		$pause_until = ( new Yespo_Send_Queue() )->get_pause_until();

		if ( $pause_until > time() ) {
			$state['pause_until'] = $pause_until;
		}

		if ( ! empty( $options[ Yespo_Web_Push::WEBPUSH_MESSAGE ] ) && is_string( $options[ Yespo_Web_Push::WEBPUSH_MESSAGE ] ) ) {
			$state['webpush_message'] = $options[ Yespo_Web_Push::WEBPUSH_MESSAGE ];
		}

		$tracking = isset( $options[ Yespo_Web_Tracking_Script::TRACKING_DOMAIN_STATE ] ) ? $options[ Yespo_Web_Tracking_Script::TRACKING_DOMAIN_STATE ] : null;

		if ( is_array( $tracking ) ) {
			$state['tracking_error'] = ( isset( $tracking['message'] ) && is_scalar( $tracking['message'] ) ) ? (string) $tracking['message'] : '';
			$state['tracking_error'] = '' === $state['tracking_error'] ? __( 'no details', 'yespo-cdp' ) : $state['tracking_error'];
		}

		$changed = isset( $options[ Yespo_Site_Url::ADDRESS_CHANGED ] ) ? $options[ Yespo_Site_Url::ADDRESS_CHANGED ] : null;

		if ( is_array( $changed ) && ! empty( $changed['new'] ) && empty( $changed['dismissed'] ) ) {
			$state['address_changed'] = $changed;
		}

		if ( ! $full ) {
			return $state;
		}

		$state['migrating']           = Yespo_Migration::is_pending();
		$state['catch_up']            = Yespo_Change_Flags::has_flags();
		// Registered = the script is stored and the service worker file exists: the same check as the page's web push flag.
		$state['webpush_registered']  = ( new Yespo_Web_Push() )->check_webpush_installation();
		$state['tracking_registered'] = ! empty( $options['yespo_tracking_script'] );

		if ( ! empty( $options[ Yespo_Web_Tracking_Script::HELD_DOMAIN ] ) && is_string( $options[ Yespo_Web_Tracking_Script::HELD_DOMAIN ] ) ) {
			$state['held_domain'] = $options[ Yespo_Web_Tracking_Script::HELD_DOMAIN ];
		}

		return $state;
	}

	/**
	 * The status line of a site that sends (also set by the plugin page script when its key check succeeds).
	 *
	 * @return string
	 */
	public static function get_connected_text() {
		return __( 'Connected to Yespo.', 'yespo-cdp' );
	}

	/**
	 * Why the site sends nothing, in words (the notices, the status line and the answers of the page requests that were
	 * refused use it).
	 *
	 * @param string $reason One of the Yespo_Site_State::REASON_* constants.
	 * @return string Empty for a reason that has no text.
	 */
	public static function get_idle_text( $reason ) {
		switch ( $reason ) {
			case Yespo_Site_State::REASON_UNAUTHORIZED:
				return __( 'Yespo rejected the API key of this site, so no data is sent. Enter a valid API key with Full access permissions to resume synchronization.', 'yespo-cdp' );
			case Yespo_Site_State::REASON_ACCOUNT_TAKEN:
				return __( 'The Yespo account of this site may already be in use on another site (for example, if this site is a copy of another one), so no data is sent. Enter an API key for this site to connect it.', 'yespo-cdp' );
			case Yespo_Site_State::REASON_NO_KEY:
				return __( 'There is no API key yet. Enter it to connect the site to Yespo.', 'yespo-cdp' );
			case Yespo_Site_State::REASON_SITE_FLAG:
				return __( 'The site is archived, marked as spam or deactivated, so no data is sent.', 'yespo-cdp' );
			case Yespo_Site_State::REASON_PLUGIN_INACTIVE:
				return __( 'The plugin is not active on this site, so no data is sent.', 'yespo-cdp' );
		}

		return '';
	}

	/**
	 * The "site address changed" message with its links, the same for the admin notice and the status line of the plugin page.
	 * The text does not ask to change anything in Yespo: it points to Yespo support to check the events from the new address.
	 *
	 * @param array $changed The stored change: old and new host.
	 * @return array text, link_url, link_text (Yespo support), dismiss_url (a link with a nonce, handled on admin_init) and
	 *               dismiss_text.
	 */
	public static function get_address_changed_item( $changed ) {
		return array(
			/* translators: 1: the old site address, 2: the new site address. */
			'text'         => sprintf( __( 'The address of this site changed from %1$s to %2$s. To make sure Yespo receives the events from the new address, please contact Yespo support.', 'yespo-cdp' ), isset( $changed['old'] ) ? (string) $changed['old'] : '', isset( $changed['new'] ) ? (string) $changed['new'] : '' ),
			'link_url'     => 'https://yespo.io/support',
			'link_text'    => __( 'Yespo support', 'yespo-cdp' ),
			'dismiss_url'  => wp_nonce_url( add_query_arg( 'yespo_dismiss_address_changed', '1' ), 'yespo_dismiss_address_changed' ),
			'dismiss_text' => __( 'Dismiss', 'yespo-cdp' ),
		);
	}

	/**
	 * The web push line of the status panel, built from the stored state: Yespo's message when web push is unavailable, a note
	 * when it is registered. The plugin page (on load) and the answers of its requests (after a key check, a key save, "try
	 * again") show this same line, so the page never says two things about the one stored state.
	 *
	 * @param array $state The result of get() with $full: webpush_message and webpush_registered are read.
	 * @return array type and text; an empty array when there is nothing to tell.
	 */
	public static function get_webpush_line( $state ) {
		if ( ! empty( $state['webpush_message'] ) ) {
			return array(
				'type' => 'warning',
				/* translators: %s: message of Yespo. */
				'text' => sprintf( __( 'Web push is unavailable: %s', 'yespo-cdp' ), $state['webpush_message'] ),
			);
		}

		if ( ! empty( $state['webpush_registered'] ) ) {
			return array(
				'type' => 'info',
				'text' => __( 'Web push is registered.', 'yespo-cdp' ),
			);
		}

		return array();
	}

	/**
	 * The account waits after a temporary error: the text of the status line and of the export block of the plugin page.
	 *
	 * @param int $pause_until Time the sending resumes at.
	 * @return string
	 */
	public static function get_pause_text( $pause_until ) {
		/* translators: %s: date and time the sending resumes at. */
		return sprintf( __( 'Yespo is unavailable. Sending data to Yespo is paused until %s and resumes by itself.', 'yespo-cdp' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $pause_until ) );
	}

	/**
	 * The data is being updated after a plugin update: the text of the status line and of the export block of the plugin page.
	 *
	 * @return string
	 */
	public static function get_migrating_text() {
		return __( 'The plugin data is being updated after the plugin update. The data export starts when it is done.', 'yespo-cdp' );
	}

	/**
	 * The lines of the status panel of the plugin page that follow the sending: the connection of the site or why it sends
	 * nothing, then the account pause and the pending data update. The page is printed with them and its script repeats
	 * them from the answers about the export progress.
	 *
	 * @param array $state reason, pause_until and migrating, as get() reports them.
	 * @return array[] Each: type and text; the lines after the first one have a class as well.
	 */
	public static function get_sending_lines( $state ) {
		if ( '' !== $state['reason'] ) {
			return array(
				array(
					'type' => Yespo_Site_State::REASON_NO_KEY === $state['reason'] ? 'info' : 'warning',
					'text' => self::get_idle_text( $state['reason'] ),
				),
			);
		}

		$lines = array(
			array(
				'type' => 'success',
				'text' => self::get_connected_text(),
			),
		);

		if ( $state['pause_until'] > 0 ) {
			$lines[] = array(
				'type'  => 'warning',
				'text'  => self::get_pause_text( $state['pause_until'] ),
				'class' => 'yespoStatusPause',
			);
		}

		if ( $state['migrating'] ) {
			$lines[] = array(
				'type'  => 'info',
				'text'  => self::get_migrating_text(),
				'class' => 'yespoStatusMigrating',
			);
		}

		return $lines;
	}

	/**
	 * The error of a key that Yespo does not accept: under the field of the key form, after the key check and after a key save.
	 *
	 * @return string
	 */
	public static function get_invalid_key_text() {
		return __( 'Invalid API key. Please enter a valid API key with Full access permissions. No data will be lost.', 'yespo-cdp' );
	}
}
