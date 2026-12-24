<?php

namespace Yespo\Integrations\Products;

use Yespo\Integrations\Esputnik\Yespo_Api_Client;
use Yespo\Integrations\Esputnik\Yespo_Send_Queue;
use Yespo\Integrations\Esputnik\Yespo_Site_State;

/**
 * Client of the Products API of Yespo (POST and DELETE /api/v1/products) for the account of the current site.
 *
 * One call is at most one request. It never sleeps and never repeats: the result says what happened and the caller decides
 * what to do. A call is refused without a request when the list is empty or the site is idle, and answers WAIT when the
 * limit of requests per minute is used up (Yespo_Products_Limiter). A temporary error starts the send pause of the account
 * and a 401 makes the site idle, as for contacts and orders (Yespo_Send_Queue::after_request()); the pause is not checked
 * here, the caller does not call while it lasts. The request bodies are written to no log.
 *
 * The products are sent as they are given: the caller builds the payload (action, updatedDate and so on) and splits the
 * list (Yespo_Products_Batcher).
 *
 * The class has no constructor: Initialize and the class loader may touch it on every request.
 */
class Yespo_Products_Api
{
	const PATH = '/v1/products';

	// Seconds one request may take; a caller with a time budget has to leave at least this much for a call.
	const TIMEOUT = 20;

	// Own codes of a product result: the answer does not name a sent product; a single product is too large for a request.
	const CODE_MISSING   = 'missing_in_response';
	const CODE_TOO_LARGE = 'too_large';

	/**
	 * Create or update products.
	 *
	 * @param array      $products Products, each with "productId".
	 * @param string     $language Language of the catalog ("languageCode").
	 * @param array|null $options  Plugin options with the key to use, null for the stored ones (Yespo_Api_Client::request()).
	 * @return Yespo_Products_Result
	 */
	public function send( array $products, string $language, $options = null ): Yespo_Products_Result {
		return $this->call( 'POST', array( 'languageCode' => $language ), array_values( $products ), $options );
	}

	/**
	 * Delete products. Yespo accepts the id of a product it does not have.
	 *
	 * @param array      $items   Items with "productId" and "updatedDate" (RFC 3339, UTC).
	 * @param array|null $options As in send().
	 * @return Yespo_Products_Result
	 */
	public function delete( array $items, $options = null ): Yespo_Products_Result {
		return $this->call( 'DELETE', array(), array_values( $items ), $options );
	}

	/**
	 * @param string     $method   HTTP method.
	 * @param array      $envelope Fields of the request body besides the products.
	 * @param array      $products List of products.
	 * @param array|null $options  As in send().
	 * @return Yespo_Products_Result
	 */
	private function call( $method, array $envelope, array $products, $options = null ) {
		if ( empty( $products ) ) {
			return $this->refused( Yespo_Products_Result::REASON_EMPTY );
		}

		if ( ! Yespo_Site_State::gate( 'products' ) ) {
			return $this->refused( Yespo_Site_State::get_idle_reason() );
		}

		$envelope['products'] = $products;

		$body = wp_json_encode( $envelope );

		if ( false === $body ) {
			return new Yespo_Products_Result( Yespo_Products_Result::BAD_REQUEST );
		}

		$wait = Yespo_Products_Limiter::claim();

		if ( $wait > 0 ) {
			$result       = new Yespo_Products_Result( Yespo_Products_Result::WAIT );
			$result->wait = $wait;

			return $result;
		}

		$response = ( new Yespo_Api_Client() )->request(
			$method,
			self::PATH,
			$body,
			array(
				'timeout' => self::TIMEOUT,
				'options' => $options,
			)
		);

		// The send pause and the 401 state of the account; the remote log entry of the request is written by the callers.
		( new Yespo_Send_Queue() )->after_request( $response, '', 0, false, false, false );

		return $this->read_response( $response, $this->get_ids( $products ) );
	}

	/**
	 * @param string $reason Reason of the refusal.
	 * @return Yespo_Products_Result
	 */
	private function refused( $reason ) {
		$result         = new Yespo_Products_Result( Yespo_Products_Result::REFUSED );
		$result->reason = (string) $reason;

		return $result;
	}

	/**
	 * @param array    $response Result of Yespo_Api_Client::request().
	 * @param string[] $ids      Ids of the sent products.
	 * @return Yespo_Products_Result
	 */
	private function read_response( array $response, array $ids ) {
		$code = (int) $response['code'];

		if ( $code >= 200 && $code < 300 ) {
			return $this->read_answer( $response, $ids );
		}

		$result = new Yespo_Products_Result( $this->get_error_status( $code ), $response );

		// One product that is too large cannot be split: it is rejected, the others are not held back by it.
		if ( Yespo_Products_Result::TOO_LARGE === $result->status && 1 === count( $ids ) ) {
			$result->items[ $ids[0] ] = $this->item(
				Yespo_Products_Result::ITEM_REJECTED,
				self::CODE_TOO_LARGE,
				__( 'The product is too large to be sent to Yespo.', 'yespo-cdp' )
			);
		}

		return $result;
	}

	/**
	 * A 2xx answer: the results are matched to the sent products by "productId", in any order. Without readable items
	 * nothing is known about the products and the request counts as a bad one.
	 *
	 * @param array    $response Result of Yespo_Api_Client::request().
	 * @param string[] $ids      Ids of the sent products.
	 * @return Yespo_Products_Result
	 */
	private function read_answer( array $response, array $ids ) {
		$items = $this->get_items( $response['body'] );

		if ( null === $items ) {
			return new Yespo_Products_Result( Yespo_Products_Result::BAD_REQUEST, $response );
		}

		$answered = array();

		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item['productId'] ) && is_scalar( $item['productId'] ) ) {
				$answered[ (string) $item['productId'] ] = $item;
			}
		}

		$result = new Yespo_Products_Result( Yespo_Products_Result::OK, $response );

		foreach ( $ids as $id ) {
			if ( ! isset( $answered[ $id ] ) ) {
				$result->items[ $id ] = $this->item(
					Yespo_Products_Result::ITEM_REJECTED,
					self::CODE_MISSING,
					__( 'The answer of Yespo has no result for this product.', 'yespo-cdp' )
				);
			} elseif ( isset( $answered[ $id ]['status'] ) && Yespo_Products_Result::ITEM_ACCEPTED === $answered[ $id ]['status'] ) {
				$result->items[ $id ] = $this->item( Yespo_Products_Result::ITEM_ACCEPTED );

				continue;
			} else {
				$result->items[ $id ] = $this->item(
					Yespo_Products_Result::ITEM_REJECTED,
					isset( $answered[ $id ]['code'] ) ? $answered[ $id ]['code'] : '',
					isset( $answered[ $id ]['message'] ) ? $answered[ $id ]['message'] : ''
				);
			}

			$result->status = Yespo_Products_Result::PARTIAL;
		}

		return $result;
	}

	/**
	 * The "items" of an answer: Yespo sends an object for one product and a list for several.
	 *
	 * @param mixed $body Decoded response body.
	 * @return array|null List of items, null when there is none to read.
	 */
	private function get_items( $body ) {
		if ( ! is_array( $body ) || ! isset( $body['items'] ) || ! is_array( $body['items'] ) ) {
			return null;
		}

		$items = $body['items'];

		// A list has sequential integer keys; a single item is an associative array.
		if ( ! empty( $items ) && array_keys( $items ) !== range( 0, count( $items ) - 1 ) ) {
			return array( $items );
		}

		return $items;
	}

	/**
	 * @param int $code HTTP status that is not 2xx, 0 without an answer.
	 * @return string Status of the result.
	 */
	private function get_error_status( $code ) {
		if ( 0 === $code ) {
			return Yespo_Products_Result::NETWORK;
		}

		if ( $code >= 500 && $code <= 599 ) {
			return Yespo_Products_Result::SERVER_ERROR;
		}

		switch ( $code ) {
			case 401:
				return Yespo_Products_Result::UNAUTHORIZED;
			case 403:
				return Yespo_Products_Result::FORBIDDEN;
			case 413:
				return Yespo_Products_Result::TOO_LARGE;
			case 429:
				return Yespo_Products_Result::RATE_LIMITED;
			default:
				return Yespo_Products_Result::BAD_REQUEST;
		}
	}

	/**
	 * @param string $status  ITEM_ACCEPTED or ITEM_REJECTED.
	 * @param mixed  $code    Code of a rejection.
	 * @param mixed  $message Message of a rejection.
	 * @return array Result of one product.
	 */
	private function item( $status, $code = '', $message = '' ) {
		return array(
			'status'  => $status,
			'code'    => is_scalar( $code ) ? (string) $code : '',
			'message' => is_scalar( $message ) ? (string) $message : '',
		);
	}

	/**
	 * @param array $products Sent products.
	 * @return string[] Their ids.
	 */
	private function get_ids( array $products ) {
		$ids = array();

		foreach ( $products as $product ) {
			$ids[] = isset( $product['productId'] ) ? (string) $product['productId'] : '';
		}

		return $ids;
	}
}
