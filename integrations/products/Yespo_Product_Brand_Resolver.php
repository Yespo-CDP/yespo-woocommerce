<?php

namespace Yespo\Integrations\Products;

/**
 * Brand of a product. There is no brand source to choose yet: no product has a brand and none is removed.
 */
class Yespo_Product_Brand_Resolver
{
	/**
	 * Is a brand source in use: only then a product without a brand has its brand removed in Yespo.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return false;
	}

	/**
	 * @param \WC_Product $product Product or variation.
	 * @return string|null Null when the product has no brand.
	 */
	public static function get( \WC_Product $product ) {
		return null;
	}
}
