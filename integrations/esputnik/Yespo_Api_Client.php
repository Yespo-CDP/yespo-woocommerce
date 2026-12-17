<?php
/*** Yespo HTTP client: one place for requests to https://yespo.io/api ***/

namespace Yespo\Integrations\Esputnik;

use Exception;
use Yespo\Integrations\Webtracking\Yespo_Logging_Remote;

/**
 * The class has no constructor arguments and no side effects in the constructor, and no method named
 * initialize(): the optimized classmap build instantiates every class of the namespace on every request.
 * The API key is read on every call (never cached), so the client works inside switch_to_blog().
 */
class Yespo_Api_Client
{
	const BASE_URL = 'https://yespo.io/api';
	const DEFAULT_TIMEOUT = 60;
	// Explicit trim() characters (the default set differs between PHP versions).
	const TRIM_CHARS = " \t\n\r\0\x0B";

	/**
	 * Send a request to Yespo.
	 *
	 * @param string            $method HTTP method.
	 * @param string            $path   Path below BASE_URL ("/v1/contact") or a full URL.
	 * @param array|string|null $body   Array (sent as JSON), ready string, or empty for no body.
	 * @param array             $args   Optional:
	 *                                  options (array)    - plugin options with "yespo_api_key" instead of get_option( 'yespo_options' );
	 *                                  timeout (int|float) - seconds, default 60;
	 *                                  headers (array)    - header overrides merged over the defaults (Accept, Authorization,
	 *                                                       Content-Type); a null value removes a default header;
	 *                                  json_log (bool)    - write the sent body to yespo_curl_json (1.2.2 behavior, never for WP_Error);
	 *                                  remote_log (bool)  - call Yespo_Logging_Remote::export_data_dealing() (1.2.2 behavior,
	 *                                                       never for WP_Error); uses log_type ('users' / 'orders', default empty) and offset (int, default 0).
	 * @return array {
	 *     @type int         $code        HTTP status, 0 when there is no response (WP_Error).
	 *     @type array|string $body       Decoded JSON (array) or the raw body string.
	 *     @type string      $raw_body    Response body as received (for callers that pass it on as 1.2.2 did).
	 *     @type array       $headers     Response headers, lower-case names.
	 *     @type string      $error       WP_Error message, empty otherwise.
	 *     @type int|null    $retry_after Seconds from the Retry-After header, null if absent or unreadable.
	 * }
	 */
	public function request( $method, $path, $body = null, $args = array() ) {
		$result = array(
			'code'        => 0,
			'body'        => '',
			'raw_body'    => '',
			'headers'     => array(),
			'error'       => '',
			'retry_after' => null,
		);

		try {
			$options = ( isset( $args['options'] ) && is_array( $args['options'] ) ) ? $args['options'] : get_option( 'yespo_options' );
			$api_key = ( is_array( $options ) && isset( $options['yespo_api_key'] ) ) ? (string) $options['yespo_api_key'] : '';

			$request_headers = array(
				'Accept'        => 'application/json; charset=UTF-8',
				'Authorization' => 'Basic ' . base64_encode( ':' . $api_key ),
				'Content-Type'  => 'application/json',
			);
			if ( isset( $args['headers'] ) && is_array( $args['headers'] ) ) {
				foreach ( $args['headers'] as $name => $value ) {
					if ( null === $value ) {
						unset( $request_headers[ $name ] );
					} else {
						$request_headers[ $name ] = $value;
					}
				}
			}

			$request_args = array(
				'method'  => strtoupper( (string) $method ),
				'timeout' => isset( $args['timeout'] ) ? $args['timeout'] : self::DEFAULT_TIMEOUT,
				'headers' => $request_headers,
				'body'    => empty( $body ) ? '' : ( is_string( $body ) ? $body : wp_json_encode( $body ) ),
			);

			$response = wp_remote_request( self::build_url( $path ), $request_args );

			if ( is_wp_error( $response ) ) {
				$result['error'] = $response->get_error_message();
				return $result;
			}

			$raw_body = (string) wp_remote_retrieve_body( $response );
			$code     = (int) wp_remote_retrieve_response_code( $response );
			$headers  = self::normalize_headers( wp_remote_retrieve_headers( $response ) );

			$result['code']        = $code;
			$result['body']        = self::decode_body( $raw_body );
			$result['raw_body']    = $raw_body;
			$result['headers']     = $headers;
			$result['retry_after'] = isset( $headers['retry-after'] ) ? self::parse_retry_after( $headers['retry-after'] ) : null;
		} catch ( Exception $e ) {
			$result['code']  = 0;
			$result['error'] = $e->getMessage();
			return $result;
		}

		// Logging must not change the result: the response is already received.
		try {
			if ( ! empty( $args['remote_log'] ) ) {
				Yespo_Logging_Remote::export_data_dealing(
					$raw_body,
					$code,
					isset( $args['log_type'] ) ? $args['log_type'] : '',
					isset( $args['offset'] ) ? $args['offset'] : 0
				);
			}

			if ( ! empty( $args['json_log'] ) && ! empty( $body ) ) {
				self::add_json_log_entry( $body );
			}
		} catch ( \Throwable $e ) {
			// Ignored on purpose.
			unset( $e );
		}

		return $result;
	}

	/**
	 * Result of request() in the form of the 1.2.2 Yespo_Curl_Request::curl_request() (callers keep their 1.2.2 branches):
	 * "Error: ..." string when there was no response, the status code for DELETE, for orders and for 400 / 429 / 500,
	 * the raw body otherwise. Temporary adapter, kept until every caller reads the result of request() directly.
	 *
	 * @param array       $result Result of request().
	 * @param string      $method HTTP method of the request.
	 * @param string|null $type   Former $type_response ("orders", "users" or empty).
	 * @return int|string
	 */
	public static function to_legacy_response( $result, $method, $type = '' ) {
		$code = (int) $result['code'];
		if ( 0 === $code ) {
			return 'Error: ' . $result['error'];
		}
		if ( 'DELETE' === strtoupper( (string) $method ) || 'orders' === $type || in_array( $code, array( 400, 429, 500 ), true ) ) {
			return $code;
		}
		return $result['raw_body'];
	}

	/**
	 * Result of request() as the JSON string the 1.2.2 account / tracking / web push code returned: message,
	 * response_body (decoded body, or the raw string when it is empty or not JSON) and code, after the optional $prefix keys.
	 * Without a response: "Error: ..." string, or with $error_as_string = false the same JSON with an empty code (1.2.2
	 * read the code of a WP_Error that way). Temporary adapter, kept until every caller reads the result of request() directly.
	 *
	 * @param array $result          Result of request().
	 * @param array $prefix          Keys put before "message" (e.g. request_data); "message" is skipped when $with_message is false.
	 * @param bool  $error_as_string Return "Error: ..." when there was no response.
	 * @param bool  $with_message    Add the "message" key.
	 * @return string
	 */
	public static function to_legacy_json( $result, $prefix = array(), $error_as_string = true, $with_message = true ) {
		$no_response = 0 === (int) $result['code'];
		if ( $no_response && $error_as_string ) {
			return 'Error: ' . $result['error'];
		}

		$code         = $no_response ? '' : (int) $result['code'];
		$raw_body     = $no_response ? '' : (string) $result['raw_body'];
		$decoded_body = json_decode( $raw_body, true );

		$data = $prefix;
		if ( $with_message ) {
			$message = '';
			if ( isset( $decoded_body['errors']['message'] ) ) {
				$message = $decoded_body['errors']['message'];
			} elseif ( $no_response || $code < 200 || $code >= 300 ) {
				$message = $code . ' ERROR';
			}
			$data['message'] = $message;
		}
		$data['response_body'] = $decoded_body ?: $raw_body;
		$data['code']          = $code;

		return wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
	}

	/**
	 * 401: the API key is not accepted.
	 *
	 * @param array $result Result of request().
	 * @return bool
	 */
	public static function is_unauthorized( $result ) {
		return is_array( $result ) && isset( $result['code'] ) && 401 === (int) $result['code'];
	}

	/**
	 * Yespo is unavailable: no response (network error, timeout) or a 5xx status.
	 *
	 * @param array $result Result of request().
	 * @return bool
	 */
	public static function is_unavailable( $result ) {
		if ( ! is_array( $result ) || ! isset( $result['code'] ) ) {
			return false;
		}
		$code = (int) $result['code'];
		return 0 === $code || ( $code >= 500 && $code <= 599 );
	}

	/**
	 * 429: the rate limit is hit.
	 *
	 * @param array $result Result of request().
	 * @return bool
	 */
	public static function is_rate_limited( $result ) {
		return is_array( $result ) && isset( $result['code'] ) && 429 === (int) $result['code'];
	}

	/**
	 * Sent contacts that Yespo rejected (200 with "failedContacts": an object for one contact, an array for several).
	 * The failed entry echoes the contact's channels and no ID, so a contact is matched by the echoed email, then by phone.
	 *
	 * @param array $result Result of request().
	 * @param array $sent   Request body of the bulk call ("contacts" key) or the list of contacts.
	 * @return array Sent contacts (as they were sent, in the sent order), empty if none failed.
	 */
	public static function failed_contacts( $result, $sent ) {
		$failed = self::failed_entries( $result, 'failedContacts' );
		$sent   = self::sent_items( $sent, 'contacts' );
		if ( empty( $failed ) || empty( $sent ) ) {
			return array();
		}

		$matched = array();
		foreach ( $failed as $entry ) {
			$email = self::channel_value( $entry, 'email' );
			$phone = self::channel_value( $entry, 'sms' );
			$found = array();

			if ( '' !== $email ) {
				foreach ( $sent as $index => $contact ) {
					if ( self::channel_value( $contact, 'email' ) === $email ) {
						$found[] = $index;
					}
				}
			}
			if ( empty( $found ) && '' !== $phone ) {
				foreach ( $sent as $index => $contact ) {
					if ( self::channel_value( $contact, 'sms' ) === $phone ) {
						$found[] = $index;
					}
				}
			}
			foreach ( $found as $index ) {
				$matched[ $index ] = true;
			}
		}

		return self::pick( $sent, $matched );
	}

	/**
	 * Sent orders that Yespo rejected (200 with "failedOrders": an object for one order, an array for several).
	 * A failed entry echoes the whole order, so an order is matched by externalOrderId.
	 *
	 * @param array $result Result of request().
	 * @param array $sent   Request body of the bulk call ("orders" key) or the list of orders.
	 * @return array Sent orders (as they were sent, in the sent order), empty if none failed.
	 */
	public static function failed_orders( $result, $sent ) {
		$failed = self::failed_entries( $result, 'failedOrders' );
		$sent   = self::sent_items( $sent, 'orders' );
		if ( empty( $failed ) || empty( $sent ) ) {
			return array();
		}

		$failed_ids = array();
		foreach ( $failed as $entry ) {
			if ( isset( $entry['order']['externalOrderId'] ) ) {
				$failed_ids[] = trim( (string) $entry['order']['externalOrderId'], self::TRIM_CHARS );
			} elseif ( isset( $entry['externalOrderId'] ) ) {
				$failed_ids[] = trim( (string) $entry['externalOrderId'], self::TRIM_CHARS );
			}
		}

		$matched = array();
		foreach ( $sent as $index => $order ) {
			if ( is_array( $order ) && isset( $order['externalOrderId'] ) && in_array( trim( (string) $order['externalOrderId'], self::TRIM_CHARS ), $failed_ids, true ) ) {
				$matched[ $index ] = true;
			}
		}

		return self::pick( $sent, $matched );
	}

	/**
	 * Customer ids of the sent contacts that Yespo rejected. The one matching of failed contacts to sent ones, used by the
	 * bulk contacts export and by the "change not sent" flag sender.
	 *
	 * @param array $result Result of request().
	 * @param array $sent   Request body of the bulk call ("contacts" key) or the list of contacts.
	 * @return int[] externalCustomerId of the failed contacts, empty if none failed.
	 */
	public static function failed_contact_ids( $result, $sent ) {
		$ids = array();

		foreach ( self::failed_contacts( $result, $sent ) as $contact ) {
			if ( is_array( $contact ) && isset( $contact['externalCustomerId'] ) ) {
				$ids[] = (int) $contact['externalCustomerId'];
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Full request URL.
	 *
	 * @param string $path Path below BASE_URL or a full http(s) URL.
	 * @return string
	 */
	private static function build_url( $path ) {
		$path = (string) $path;
		if ( preg_match( '#^https?://#i', $path ) ) {
			return $path;
		}
		return self::BASE_URL . '/' . ltrim( $path, '/' );
	}

	/**
	 * Headers as a plain array with lower-case names.
	 *
	 * @param mixed $headers Return value of wp_remote_retrieve_headers().
	 * @return array
	 */
	private static function normalize_headers( $headers ) {
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$headers = $headers->getAll();
		} elseif ( is_object( $headers ) && $headers instanceof \Traversable ) {
			$headers = iterator_to_array( $headers );
		}
		return is_array( $headers ) ? array_change_key_case( $headers, CASE_LOWER ) : array();
	}

	/**
	 * JSON object / array becomes an array; anything else (plain text, empty, a bare scalar) stays the raw string.
	 *
	 * @param string $raw_body Response body.
	 * @return array|string
	 */
	private static function decode_body( $raw_body ) {
		if ( '' === $raw_body ) {
			return '';
		}
		$decoded = json_decode( $raw_body, true );
		return ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) ? $decoded : $raw_body;
	}

	/**
	 * Retry-After: whole seconds or an HTTP date (converted to seconds from now, not negative).
	 *
	 * @param mixed $value Header value.
	 * @return int|null Null when the value is not readable.
	 */
	private static function parse_retry_after( $value ) {
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}
		$value = trim( (string) $value, self::TRIM_CHARS );
		if ( '' === $value ) {
			return null;
		}
		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}
		// HTTP date, IMF-fixdate form of RFC 9110 ("Wed, 09 Dec 2026 15:00:00 GMT"); anything else is not readable.
		if ( ! preg_match( '/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun), \d{2} (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) \d{4} \d{2}:\d{2}:\d{2} GMT$/', $value ) ) {
			return null;
		}
		$timestamp = strtotime( $value );
		if ( false === $timestamp ) {
			return null;
		}
		return max( 0, $timestamp - time() );
	}

	/**
	 * Failed entries of a bulk response as a list (Yespo sends an object for one item, an array for several).
	 *
	 * @param array  $result Result of request().
	 * @param string $key    "failedContacts" or "failedOrders".
	 * @return array
	 */
	private static function failed_entries( $result, $key ) {
		if ( ! is_array( $result ) || ! isset( $result['body'] ) || ! is_array( $result['body'] ) || empty( $result['body'][ $key ] ) ) {
			return array();
		}
		$failed = $result['body'][ $key ];
		if ( is_object( $failed ) ) {
			$failed = json_decode( wp_json_encode( $failed ), true );
		}
		if ( ! is_array( $failed ) ) {
			return array();
		}
		// A list has sequential integer keys; a single failed item is an associative array.
		if ( array_keys( $failed ) !== range( 0, count( $failed ) - 1 ) ) {
			$failed = array( $failed );
		}
		return array_values( array_filter( $failed, 'is_array' ) );
	}

	/**
	 * Sent items as a list: the "contacts" / "orders" part of a request body, or the list itself.
	 *
	 * @param mixed  $sent Request body or list of items.
	 * @param string $key  "contacts" or "orders".
	 * @return array
	 */
	private static function sent_items( $sent, $key ) {
		if ( is_array( $sent ) && isset( $sent[ $key ] ) && is_array( $sent[ $key ] ) ) {
			$sent = $sent[ $key ];
		}
		return is_array( $sent ) ? array_values( $sent ) : array();
	}

	/**
	 * Value of the first channel of the given type ("email", "sms"): email lower-cased, phone digits only.
	 *
	 * @param mixed  $contact Contact array with "channels".
	 * @param string $type    Channel type.
	 * @return string Empty string if there is none.
	 */
	private static function channel_value( $contact, $type ) {
		if ( ! is_array( $contact ) || empty( $contact['channels'] ) || ! is_array( $contact['channels'] ) ) {
			return '';
		}
		foreach ( $contact['channels'] as $channel ) {
			if ( is_array( $channel ) && isset( $channel['type'], $channel['value'] ) && $type === $channel['type'] ) {
				$value = trim( (string) $channel['value'], self::TRIM_CHARS );
				return 'email' === $type ? strtolower( $value ) : preg_replace( '/\D/', '', $value );
			}
		}
		return '';
	}

	/**
	 * Items of the sent list whose index is marked in $matched, in the sent order.
	 *
	 * @param array $sent    Sent items (list).
	 * @param array $matched Indexes of matched items as keys.
	 * @return array
	 */
	private static function pick( $sent, $matched ) {
		$picked = array();
		foreach ( $sent as $index => $item ) {
			if ( isset( $matched[ $index ] ) ) {
				$picked[] = $item;
			}
		}
		return $picked;
	}

	/**
	 * Write the sent payload to yespo_curl_json (1.2.2 behavior) by a direct insert of the current site's table.
	 *
	 * @param array|string $body Sent payload.
	 * @return void
	 */
	private static function add_json_log_entry( $body ) {
		global $wpdb;
		$json = is_string( $body ) ? $body : wp_json_encode( $body );
		if ( false === $json ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$wpdb->prefix . 'yespo_curl_json',
			array(
				'text'       => $json,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s' )
		);
	}
}
