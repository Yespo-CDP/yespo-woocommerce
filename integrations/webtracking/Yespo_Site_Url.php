<?php

namespace Yespo\Integrations\Webtracking;

use Yespo\Integrations\Esputnik\Yespo_Site_State;
use Yespo\Integrations\Webpush\Yespo_Web_Push;

/**
 * The address of the site as Yespo gets it (tracking domain, web push) and the hourly check whether it has changed.
 */
class Yespo_Site_Url
{
	// Stored value (yespo_options) that makes the hourly check register again: the setup got no definitive answer.
	const PENDING = 'pending';
	const TRACKING_HOST = 'yespo_tracking_host';
	const WEBPUSH_ORIGIN = 'yespo_webpush_origin';
	const ADDRESS_CHANGED = 'yespo_address_changed';

	/**
	 * The home address as stored. The raw option is used, not home_url(): home_url() takes the scheme of the current request
	 * (is_ssl()), so the same site would give different origins in an HTTPS admin request and in a plain cron request.
	 *
	 * @return string
	 */
	public static function address() {
		return (string) get_option( 'home' );
	}

	/**
	 * Host of the site (the home address): lower case, no trailing dot, IDN in punycode when the intl extension exists; "www" is
	 * kept, the port is not part of it.
	 *
	 * @return string Empty when the address has no host.
	 */
	public static function host() {
		$parts = wp_parse_url( self::address() );

		return is_array( $parts ) ? self::normalize_host( $parts ) : '';
	}

	/**
	 * Origin of the site (the home address): scheme, host (as host()) and port, without a path.
	 *
	 * @return string Empty when the address has no host.
	 */
	public static function origin() {
		$parts = wp_parse_url( self::address() );
		$host  = is_array( $parts ) ? self::normalize_host( $parts ) : '';

		if ( '' === $host ) {
			return '';
		}

		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : 'http';
		$port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';

		return $scheme . '://' . $host . $port;
	}

	/**
	 * The hourly check of the site address against the one the tracking domain and web push were registered for.
	 * Origin change (scheme, host, port): web push is registered again. Host change: the tracking domain is registered again
	 * and the change is stored for the admin notice. A value that was never stored (a site set up by 1.2.2) is only stored.
	 *
	 * @return void
	 */
	public static function watch() {
		if ( ! Yespo_Site_State::gate( 'script cron' ) ) {
			return;
		}

		$options = get_option( 'yespo_options' );

		if ( ! is_array( $options ) || empty( $options['yespo_api_key'] ) ) {
			return;
		}

		$origin = self::origin();
		$host   = self::host();
		$key    = (string) $options['yespo_api_key'];

		if ( '' !== $origin ) {
			if ( ! isset( $options[ self::WEBPUSH_ORIGIN ] ) ) {
				yespo_update_options_key( self::WEBPUSH_ORIGIN, $origin, $key );
			} elseif ( $options[ self::WEBPUSH_ORIGIN ] !== $origin ) {
				( new Yespo_Web_Push() )->start( true );
			}
		}

		if ( '' !== $host ) {
			if ( ! isset( $options[ self::TRACKING_HOST ] ) ) {
				yespo_update_options_key( self::TRACKING_HOST, $host, $key );
			} elseif ( $options[ self::TRACKING_HOST ] !== $host ) {
				self::remember_address_change( $options, $host, $key );
				( new Yespo_Web_Tracking_Script() )->register_domain( true );
			}
		}
	}

	/**
	 * Normalized host of a parsed URL.
	 *
	 * @param array $parts Result of wp_parse_url().
	 * @return string
	 */
	private static function normalize_host( $parts ) {
		if ( empty( $parts['host'] ) ) {
			return '';
		}

		$host = rtrim( strtolower( (string) $parts['host'] ), '.' );

		if ( '' !== $host && function_exists( 'idn_to_ascii' ) && defined( 'INTL_IDNA_VARIANT_UTS46' ) ) {
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			if ( is_string( $ascii ) && '' !== $ascii ) {
				$host = $ascii;
			}
		}

		return $host;
	}

	/**
	 * Store {old, new, time} of an address change once per new host (the admin notice shows it).
	 *
	 * @param array  $options Current yespo_options.
	 * @param string $host    The new host.
	 * @param string $key     API key the options were read with.
	 * @return void
	 */
	private static function remember_address_change( $options, $host, $key ) {
		$old = (string) $options[ self::TRACKING_HOST ];

		// "pending": the old host is not known, there is nothing to report.
		if ( self::PENDING === $old ) {
			return;
		}

		if ( isset( $options[ self::ADDRESS_CHANGED ]['new'] ) && $options[ self::ADDRESS_CHANGED ]['new'] === $host ) {
			return;
		}

		yespo_update_options_key( self::ADDRESS_CHANGED, array(
			'old'  => $old,
			'new'  => $host,
			'time' => time(),
		), $key );
	}
}
