<?php

namespace Yespo\Integrations\Products;

/**
 * Batches of a Products API request: at most 500 products (filter "yespo_products_batch_size") and 10 MB of JSON.
 *
 * A batch Yespo cannot take is halved, down to one product: at once after a 413, and after the third temporary failure in a
 * row (timeout, 5xx, network error) of the same batch. After a success the size goes back to the default. The current size
 * and the count of failures are kept by the caller; get_next_size() gives the size of the next batch.
 *
 * The class has no constructor: Initialize and the class loader may touch it on every request.
 */
class Yespo_Products_Batcher
{
	const DEFAULT_SIZE = 500;
	// Limit of the API, the filter cannot go above it.
	const MAX_SIZE = 1000;
	// Largest request body, bytes (limit of the API: 10 MB).
	const MAX_BYTES = 10000000;
	// Kept of MAX_BYTES for the fields of the request around the list of products.
	const ENVELOPE_BYTES = 100;
	// Temporary failures in a row of the same batch after which it is halved.
	const FAILURES_TO_HALVE = 3;

	/**
	 * Size of a batch that is not halved.
	 *
	 * @return int
	 */
	public static function get_default_size() {
		/**
		 * Number of products in one Products API request, 1 to 1000.
		 *
		 * @param int $size Default 500.
		 */
		$size = (int) apply_filters( 'yespo_products_batch_size', self::DEFAULT_SIZE );

		if ( $size < 1 ) {
			return self::DEFAULT_SIZE;
		}

		return min( $size, self::MAX_SIZE );
	}

	/**
	 * Split the products (or the items of a delete) into batches, keeping their order. A product that is larger than a whole
	 * request is put into a batch of its own, the others are not held back by it.
	 *
	 * @param array $products Products as they are sent.
	 * @param int   $size     Products per batch (a halved size), 0 for the default; never above the default.
	 * @return array[] Lists of products.
	 */
	public static function split( array $products, $size = 0 ) {
		$default = self::get_default_size();
		$size    = (int) $size > 0 ? min( (int) $size, $default ) : $default;
		$limit   = self::MAX_BYTES - self::ENVELOPE_BYTES;
		$batches = array();
		$batch   = array();
		$bytes   = 0;

		foreach ( $products as $product ) {
			$json = wp_json_encode( $product );
			// What cannot be encoded goes alone, so it does not spoil a batch.
			$length = false === $json ? $limit : strlen( $json );

			// The comma between two products.
			if ( ! empty( $batch ) && ( count( $batch ) >= $size || $bytes + 1 + $length > $limit ) ) {
				$batches[] = $batch;
				$batch     = array();
				$bytes     = 0;
			}

			$bytes  += ( empty( $batch ) ? 0 : 1 ) + $length;
			$batch[] = $product;
		}

		if ( ! empty( $batch ) ) {
			$batches[] = $batch;
		}

		return $batches;
	}

	/**
	 * @param int $size Number of products.
	 * @return int Half of it, at least 1.
	 */
	public static function halve( $size ) {
		return max( 1, intdiv( (int) $size, 2 ) );
	}

	/**
	 * Size of the next batch after a request.
	 *
	 * @param Yespo_Products_Result $result   Result of the request.
	 * @param int                   $size     Size the batch was built with, 0 for the default.
	 * @param int                   $sent     Number of products of the batch.
	 * @param int                   $failures Temporary failures other than 429 of this batch in a row, this one included. The
	 *                                        caller starts the count again when the size changes.
	 * @return int
	 */
	public static function get_next_size( Yespo_Products_Result $result, $size, $sent, $failures = 0 ) {
		$default = self::get_default_size();
		$size    = (int) $size > 0 ? min( (int) $size, $default ) : $default;

		if ( $result->is_success() ) {
			return $default;
		}

		$failed = in_array( $result->status, array( Yespo_Products_Result::SERVER_ERROR, Yespo_Products_Result::NETWORK ), true )
			&& (int) $failures >= self::FAILURES_TO_HALVE;

		if ( $result->wants_smaller_batch() || $failed ) {
			// Half of what was sent: a batch smaller than the size would otherwise be built again as it was.
			return self::halve( min( $size, max( 1, (int) $sent ) ) );
		}

		return $size;
	}
}
