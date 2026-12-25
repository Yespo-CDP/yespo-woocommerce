<?php

namespace Yespo\Integrations\Products;

/**
 * Brand of a product, from the source the administrator chose (Yespo_Product_Brand_Source). One brand per product: of several
 * brands of a taxonomy the first by name, of several values of an attribute of the product itself the first one; of a
 * hierarchy the term the product is assigned to, not its parent.
 *
 * A taxonomy of brands is read from the product, for a variation from its parent. An attribute (global or by name) is read
 * from the value of the variation, else from the parent.
 */
class Yespo_Product_Brand_Resolver
{
	/**
	 * Is a brand source in use: only then a product without a brand has its brand removed in Yespo. Not for "Do not send",
	 * nor while the source is gone, so that turning a brand plugin off does not remove the brands of the whole catalog.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return Yespo_Product_Brand_Source::is_usable( Yespo_Product_Brand_Source::get_setting() );
	}

	/**
	 * @param \WC_Product $product Product or variation.
	 * @return string|null Null when the product has no brand or no source is in use.
	 */
	public static function get( \WC_Product $product ) {
		$setting = Yespo_Product_Brand_Source::get_setting();

		if ( ! Yespo_Product_Brand_Source::is_usable( $setting ) ) {
			return null;
		}

		$source = $setting['source'];

		if ( Yespo_Product_Brand_Source::SOURCE_ATTRIBUTE_NAME === $source ) {
			$brand = self::get_from_attribute( $product, $setting['attribute'], false );
		} elseif ( 0 === strpos( $source, 'pa_' ) ) {
			$brand = self::get_from_attribute( $product, $source, true );
		} else {
			$brand = self::get_from_taxonomy( $product, $source );
		}

		/**
		 * Brand of a product sent to Yespo. Called only while a brand source is in use.
		 *
		 * @param string|null $brand   Brand from the source, null when the product has none.
		 * @param \WC_Product $product Product or variation.
		 * @param string      $source  Source: a taxonomy name or "attribute_name".
		 */
		$brand = apply_filters( 'yespo_product_brand', $brand, $product, $source );

		return is_string( $brand ) && '' !== $brand ? $brand : null;
	}

	/**
	 * @param \WC_Product $product  Product or variation.
	 * @param string      $taxonomy Taxonomy of brands.
	 * @return string|null
	 */
	private static function get_from_taxonomy( \WC_Product $product, $taxonomy ) {
		$product_id = $product instanceof \WC_Product_Variation ? $product->get_parent_id() : $product->get_id();
		$terms      = get_the_terms( $product_id, $taxonomy );

		return is_array( $terms ) ? self::get_first_name( $terms ) : null;
	}

	/**
	 * @param \WC_Product $product Product or variation.
	 * @param string      $name    Taxonomy of a global attribute, or the name of an attribute of the product itself.
	 * @param bool        $global  Is it a global attribute.
	 * @return string|null
	 */
	private static function get_from_attribute( \WC_Product $product, $name, $global ) {
		$holder = $product;

		if ( $product instanceof \WC_Product_Variation ) {
			$holder = wc_get_product( $product->get_parent_id() );

			if ( ! $holder ) {
				return null;
			}
		}

		$wanted = self::normalize( $name );

		foreach ( $holder->get_attributes() as $key => $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || $global !== $attribute->is_taxonomy() ) {
				continue;
			}

			if ( $global ? $attribute->get_name() !== $name : self::normalize( $attribute->get_name() ) !== $wanted ) {
				continue;
			}

			// The value of the variation: the slug of a term for a global attribute, the value itself otherwise. Empty for
			// "Any …" and for an attribute that is not used for variations.
			if ( $holder !== $product && $attribute->get_variation() ) {
				$values = $product->get_attributes();
				$value  = isset( $values[ $key ] ) ? (string) $values[ $key ] : '';

				if ( '' !== $value && $global ) {
					$term  = get_term_by( 'slug', $value, $name );
					$value = $term ? $term->name : '';
				}

				if ( '' !== $value ) {
					return $value;
				}
			}

			if ( $global ) {
				return self::get_first_name( (array) $attribute->get_terms() );
			}

			foreach ( $attribute->get_options() as $option ) {
				if ( '' !== (string) $option ) {
					return (string) $option;
				}
			}

			return null;
		}

		return null;
	}

	/**
	 * The first name in alphabetical order: the order WordPress answers terms in depends on their cache and on the context.
	 *
	 * @param array $terms Terms of one product.
	 * @return string|null
	 */
	private static function get_first_name( array $terms ) {
		$names = array();

		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term && '' !== $term->name ) {
				$names[] = $term->name;
			}
		}

		natcasesort( $names );

		return empty( $names ) ? null : reset( $names );
	}

	/**
	 * The name of an attribute as two names are compared: WooCommerce stores it with HTML entities, and the letter case does
	 * not matter.
	 *
	 * @param string $name Name of an attribute.
	 * @return string
	 */
	private static function normalize( $name ) {
		$name = html_entity_decode( (string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		$name = trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $name ), ' ' );

		// WordPress has no substitute for mb_strtolower(): without mbstring only the Latin letters are compared without case.
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
	}
}
