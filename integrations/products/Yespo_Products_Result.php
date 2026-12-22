<?php

namespace Yespo\Integrations\Products;

/**
 * Result of one call of the Products API client (Yespo_Products_Api): the status of the whole request and, when Yespo
 * answered about the products, the result of every sent product.
 *
 * The class has a constructor with arguments: it is built by the client only.
 */
class Yespo_Products_Result
{
	// Every sent product is accepted.
	const OK = 'ok';
	// Yespo answered about the products and at least one of them is rejected.
	const PARTIAL = 'partial';
	// 400, a 2xx answer without readable items, any other answer that is not listed here: not to be sent again as it is.
	const BAD_REQUEST = 'bad_request';
	// 413: the request is too large.
	const TOO_LARGE = 'too_large';
	// 403.
	const FORBIDDEN = 'forbidden';
	// 401: the key is rejected, the site is idle now.
	const UNAUTHORIZED = 'unauthorized';
	// 429.
	const RATE_LIMITED = 'rate_limited';
	// 5xx.
	const SERVER_ERROR = 'server_error';
	// No answer (network error, timeout).
	const NETWORK = 'network';
	// Nothing was sent: the limit of requests per minute is used up, see $wait.
	const WAIT = 'wait';
	// Nothing was sent: there is nothing to send, or the site is idle, see $reason.
	const REFUSED = 'refused';

	// $reason of an empty list; the other reasons are the idle reasons of Yespo_Site_State.
	const REASON_EMPTY = 'empty';

	const ITEM_ACCEPTED = 'accepted';
	const ITEM_REJECTED = 'rejected';

	/**
	 * One of the status constants.
	 *
	 * @var string
	 */
	public $status;

	/**
	 * Why the call was refused (status REFUSED).
	 *
	 * @var string
	 */
	public $reason = '';

	/**
	 * HTTP status, 0 without an answer or without a request.
	 *
	 * @var int
	 */
	public $code = 0;

	/**
	 * Response headers, lower-case names.
	 *
	 * @var array
	 */
	public $headers = array();

	/**
	 * Decoded response body (array) or the raw body string.
	 *
	 * @var array|string
	 */
	public $body = '';

	/**
	 * Error message of a request without an answer.
	 *
	 * @var string
	 */
	public $error = '';

	/**
	 * Seconds from the Retry-After header of the answer, null without one. How long the account really waits is kept by
	 * the send pause (Yespo_Send_Queue::get_pause_until()).
	 *
	 * @var int|null
	 */
	public $retry_after = null;

	/**
	 * Seconds until a request may be sent (status WAIT).
	 *
	 * @var int
	 */
	public $wait = 0;

	/**
	 * Result per product id: status (ITEM_ACCEPTED or ITEM_REJECTED), code and message (empty for an accepted one).
	 * Empty when the answer says nothing about the single products.
	 *
	 * @var array
	 */
	public $items = array();

	/**
	 * @param string $status   One of the status constants.
	 * @param array  $response Result of Yespo_Api_Client::request(), empty when nothing was sent.
	 */
	public function __construct( $status, array $response = array() ) {
		$this->status = (string) $status;

		if ( empty( $response ) ) {
			return;
		}

		$this->code        = (int) $response['code'];
		$this->headers     = $response['headers'];
		$this->body        = $response['body'];
		$this->error       = (string) $response['error'];
		$this->retry_after = $response['retry_after'];
	}

	/**
	 * Yespo answered about the products: see $items.
	 *
	 * @return bool
	 */
	public function is_success() {
		return self::OK === $this->status || self::PARTIAL === $this->status;
	}

	/**
	 * A temporary error: the same products are to be sent again after the send pause.
	 *
	 * @return bool
	 */
	public function is_temporary() {
		return in_array( $this->status, array( self::RATE_LIMITED, self::SERVER_ERROR, self::NETWORK ), true );
	}

	/**
	 * The request was too large: the products are to be sent again in smaller batches.
	 *
	 * @return bool
	 */
	public function wants_smaller_batch() {
		return self::TOO_LARGE === $this->status;
	}
}
