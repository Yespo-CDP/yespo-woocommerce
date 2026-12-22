<?php

namespace Yespo\Integrations\Products;

/**
 * Does a product or a variation belong to the Yespo catalog now.
 *
 * In the catalog: published, without a password, not hidden from the catalog, with a price. A variation: enabled
 * (published), with a price, of a published variable product without a password that is not hidden. A variable product
 * itself is never sent (its variations are), a grouped product neither (its children are products of their own). Stock and
 * the visibilities "shop only" and "search only" do not matter. A product type added by another plugin follows the same rules
 * and has to be purchasable as well (is_purchasable() is not asked of simple products, variations and external products: an
 * external product is never purchasable).
 *
 * check() answers the reason, not only yes or no: what happens to a product that was sent and left the catalog depends on
 * the reason. The filter "yespo_product_is_eligible" (bool, WC_Product) has the last word.
 *
 * The class has no constructor and keeps no state: every call reads the product as it is.
 */
class Yespo_Product_Eligibility
{
	const ELIGIBLE = 'eligible';

	const REASON_TRASH              = 'trash';
	const REASON_DRAFT              = 'draft';
	const REASON_PENDING            = 'pending';
	const REASON_PRIVATE            = 'private';
	const REASON_FUTURE             = 'future';
	const REASON_PASSWORD           = 'password';
	const REASON_HIDDEN             = 'hidden';
	const REASON_NO_PRICE           = 'no_price';
	const REASON_VARIATION_DISABLED = 'variation_disabled';
	const REASON_PARENT_UNAVAILABLE = 'parent_unavailable';
	// A variable or a grouped product: it has no place of its own in the catalog.
	const REASON_PRODUCT_TYPE = 'product_type';
	// A product of another plugin's type that cannot be bought.
	const REASON_NOT_PURCHASABLE = 'not_purchasable';
	// Left out by the filter.
	const REASON_FILTERED = 'filtered';

	/**
	 * @param \WC_Product      $product Product or variation.
	 * @param \WC_Product|null $parent  Parent of a variation, when the caller has loaded it already.
	 * @return string ELIGIBLE or one of the REASON_* constants.
	 */
	public static function check( \WC_Product $product, $parent = null ) {
		$reason   = self::get_reason( $product, $parent );
		$eligible = self::ELIGIBLE === $reason;

		/**
		 * Is the product or variation sent to the Yespo catalog.
		 *
		 * @param bool        $eligible Result of the catalog rules.
		 * @param \WC_Product $product  Product or variation.
		 */
		$filtered = (bool) apply_filters( 'yespo_product_is_eligible', $eligible, $product );

		if ( $filtered === $eligible ) {
			return $reason;
		}

		return $filtered ? self::ELIGIBLE : self::REASON_FILTERED;
	}

	/**
	 * @param \WC_Product      $product Product or variation.
	 * @param \WC_Product|null $parent  Parent of a variation or null.
	 * @return string Result of the catalog rules without the filter.
	 */
	private static function get_reason( \WC_Product $product, $parent ) {
		if ( $product instanceof \WC_Product_Variable || $product instanceof \WC_Product_Grouped ) {
			return self::REASON_PRODUCT_TYPE;
		}

		if ( $product instanceof \WC_Product_Variation ) {
			return self::get_variation_reason( $product, $parent );
		}

		$reason = self::get_publication_reason( $product );

		if ( '' !== $reason ) {
			return $reason;
		}

		return self::get_sale_reason( $product, array( 'simple', 'external' ) );
	}

	/**
	 * Visibility and publication of a variation come from its parent.
	 *
	 * @param \WC_Product_Variation $variation Variation.
	 * @param \WC_Product|null      $parent    Its parent or null.
	 * @return string
	 */
	private static function get_variation_reason( \WC_Product_Variation $variation, $parent ) {
		$status = $variation->get_status();

		if ( 'trash' === $status ) {
			return self::REASON_TRASH;
		}

		if ( 'publish' !== $status ) {
			return self::REASON_VARIATION_DISABLED;
		}

		if ( null === $parent ) {
			$parent = wc_get_product( $variation->get_parent_id() );
		}

		if ( ! $parent instanceof \WC_Product_Variable || '' !== self::get_publication_reason( $parent ) ) {
			return self::REASON_PARENT_UNAVAILABLE;
		}

		return self::get_sale_reason( $variation, array( 'variation' ) );
	}

	/**
	 * @param \WC_Product $product Product that is not a variation.
	 * @return string Why the product is not public; empty when it is.
	 */
	private static function get_publication_reason( \WC_Product $product ) {
		$status = $product->get_status();

		if ( 'publish' !== $status ) {
			$reasons = array( self::REASON_TRASH, self::REASON_DRAFT, self::REASON_PENDING, self::REASON_PRIVATE, self::REASON_FUTURE );

			// The reasons of the WordPress statuses are named as the statuses; any other status is not published yet.
			return in_array( $status, $reasons, true ) ? $status : self::REASON_DRAFT;
		}

		if ( '' !== (string) get_post_field( 'post_password', $product->get_id() ) ) {
			return self::REASON_PASSWORD;
		}

		if ( 'hidden' === $product->get_catalog_visibility() ) {
			return self::REASON_HIDDEN;
		}

		return '';
	}

	/**
	 * @param \WC_Product $product     Public product or variation.
	 * @param string[]    $known_types Types that are not asked is_purchasable().
	 * @return string
	 */
	private static function get_sale_reason( \WC_Product $product, array $known_types ) {
		if ( '' === (string) $product->get_price() ) {
			return self::REASON_NO_PRICE;
		}

		if ( ! in_array( $product->get_type(), $known_types, true ) && ! $product->is_purchasable() ) {
			return self::REASON_NOT_PURCHASABLE;
		}

		return self::ELIGIBLE;
	}
}
