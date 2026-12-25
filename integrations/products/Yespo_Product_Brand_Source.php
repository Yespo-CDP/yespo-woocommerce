<?php

namespace Yespo\Integrations\Products;

/**
 * Where the brand of a product comes from: a setting of the site, kept in the state of the product sync (the keys
 * brand_source and brand_attribute), so a key save does not lose it. It can be changed until it is locked (see
 * Yespo_Product_Sync_State::is_brand_locked()). The source of a global attribute follows a new slug of the attribute, locked
 * or not (Yespo_Product_Sync_State::rename_brand_attribute()).
 *
 * A source is one of: a taxonomy of brands (the Brands of WooCommerce, Perfect Brands, YITH Brands), the taxonomy of a global
 * attribute ("pa_…"), an attribute of the products themselves found by its name (SOURCE_ATTRIBUTE_NAME), or none. A source
 * that is not stored is the default: the Brands of WooCommerce where they exist, else none.
 */
class Yespo_Product_Brand_Source
{
	const SOURCE_WOOCOMMERCE    = 'product_brand';
	const SOURCE_PERFECT_BRANDS = 'pwb-brand';
	const SOURCE_YITH_BRANDS    = 'yith_product_brand';
	const SOURCE_ATTRIBUTE_NAME = 'attribute_name';
	const SOURCE_NONE           = 'none';

	// Characters a name of an attribute may have.
	const ATTRIBUTE_NAME_LIMIT = 200;

	/**
	 * @return string Source of a site that chose nothing.
	 */
	public static function get_default() {
		return taxonomy_exists( self::SOURCE_WOOCOMMERCE ) ? self::SOURCE_WOOCOMMERCE : self::SOURCE_NONE;
	}

	/**
	 * The source in force: the stored one, else the default.
	 *
	 * @return array{source: string, attribute: string} "attribute" is the name for SOURCE_ATTRIBUTE_NAME, else empty.
	 */
	public static function get_setting() {
		$state  = Yespo_Product_Sync_State::get();
		$source = '' !== $state['brand_source'] ? $state['brand_source'] : self::get_default();

		return array(
			'source'    => $source,
			'attribute' => self::SOURCE_ATTRIBUTE_NAME === $source ? $state['brand_attribute'] : '',
		);
	}

	/**
	 * Is there something to take a brand from: not for "none", nor for a taxonomy that is gone (the brand plugin was turned
	 * off, the global attribute was deleted).
	 *
	 * @param array $setting As get_setting() answers.
	 * @return bool
	 */
	public static function is_usable( array $setting ) {
		if ( self::SOURCE_NONE === $setting['source'] ) {
			return false;
		}

		if ( self::SOURCE_ATTRIBUTE_NAME === $setting['source'] ) {
			return '' !== $setting['attribute'];
		}

		return taxonomy_exists( $setting['source'] );
	}

	/**
	 * The sources that can be chosen on this site now.
	 *
	 * @return array<int, array{value: string, label: string}>
	 */
	public static function get_available() {
		$sources = array();

		foreach ( self::get_plugin_labels() as $taxonomy => $label ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				$sources[] = array(
					'value' => $taxonomy,
					'label' => $label,
				);
			}
		}

		$attributes = function_exists( 'wc_get_attribute_taxonomies' ) ? wc_get_attribute_taxonomies() : array();

		foreach ( $attributes as $attribute ) {
			$taxonomy = wc_attribute_taxonomy_name( $attribute->attribute_name );

			if ( taxonomy_exists( $taxonomy ) ) {
				$sources[] = array(
					'value' => $taxonomy,
					'label' => (string) ( '' !== (string) $attribute->attribute_label ? $attribute->attribute_label : $attribute->attribute_name ),
				);
			}
		}

		$sources[] = array(
			'value' => self::SOURCE_ATTRIBUTE_NAME,
			'label' => __( 'Product attribute by name', 'yespo-cdp' ),
		);
		$sources[] = array(
			'value' => self::SOURCE_NONE,
			'label' => __( 'Do not send', 'yespo-cdp' ),
		);

		return $sources;
	}

	/**
	 * What the section of the product sync shows about the brand.
	 *
	 * @return array{sources: array, source: string, attribute: string, locked: bool, unavailable: bool} "unavailable": the
	 *               source in force is gone, no brand is sent (the warning of the section).
	 */
	public static function get_settings_data() {
		$setting = self::get_setting();

		return array(
			'sources'     => self::get_available(),
			'source'      => $setting['source'],
			'attribute'   => $setting['attribute'],
			'locked'      => Yespo_Product_Sync_State::is_brand_locked(),
			'unavailable' => self::SOURCE_NONE !== $setting['source'] && ! self::is_usable( $setting ),
		);
	}

	/**
	 * Store the source the administrator chose. Nothing is sent and no product is queued.
	 *
	 * @param string $source    Value of one of get_available().
	 * @param string $attribute Name of the attribute, for SOURCE_ATTRIBUTE_NAME only.
	 * @return true|\WP_Error Error "locked", "invalid_source", "invalid_attribute" or "not_saved"; nothing is stored then.
	 */
	public static function save( $source, $attribute = '' ) {
		if ( Yespo_Product_Sync_State::is_brand_locked() ) {
			return self::get_locked_error();
		}

		if ( ! in_array( $source, wp_list_pluck( self::get_available(), 'value' ), true ) ) {
			return new \WP_Error( 'invalid_source', __( 'Unknown brand source.', 'yespo-cdp' ) );
		}

		$attribute = self::SOURCE_ATTRIBUTE_NAME === $source ? sanitize_text_field( $attribute ) : '';

		if ( self::SOURCE_ATTRIBUTE_NAME === $source && ( '' === $attribute || mb_strlen( $attribute, 'UTF-8' ) > self::ATTRIBUTE_NAME_LIMIT ) ) {
			return new \WP_Error(
				'invalid_attribute',
				/* translators: %d: the largest number of characters of the name. */
				sprintf( __( 'Enter the name of the product attribute, %d characters at most.', 'yespo-cdp' ), self::ATTRIBUTE_NAME_LIMIT )
			);
		}

		if ( ! Yespo_Product_Sync_State::set_brand_source( $source, $attribute ) ) {
			return Yespo_Product_Sync_State::is_brand_locked()
				? self::get_locked_error()
				: new \WP_Error( 'not_saved', __( 'The brand source was not saved. Try again.', 'yespo-cdp' ) );
		}

		return true;
	}

	/**
	 * The name of a source, also of one that is not offered any more: a brand plugin that was turned off keeps its name, a
	 * global attribute that was deleted is named by its slug.
	 *
	 * @param string $source Value of a source.
	 * @return string
	 */
	public static function get_label( $source ) {
		foreach ( self::get_available() as $available ) {
			if ( $available['value'] === $source ) {
				return $available['label'];
			}
		}

		$plugins = self::get_plugin_labels();

		if ( isset( $plugins[ $source ] ) ) {
			return $plugins[ $source ];
		}

		return 0 === strpos( $source, 'pa_' ) ? substr( $source, 3 ) : $source;
	}

	/**
	 * @return \WP_Error
	 */
	private static function get_locked_error() {
		return new \WP_Error( 'locked', __( 'The brand source cannot be changed after the product sync was enabled.', 'yespo-cdp' ) );
	}

	/**
	 * @return array<string, string> Taxonomy of brands => its name.
	 */
	private static function get_plugin_labels() {
		return array(
			self::SOURCE_WOOCOMMERCE    => __( 'WooCommerce Brands', 'yespo-cdp' ),
			self::SOURCE_PERFECT_BRANDS => __( 'Perfect Brands', 'yespo-cdp' ),
			self::SOURCE_YITH_BRANDS    => __( 'YITH Brands', 'yespo-cdp' ),
		);
	}
}
