<?php

namespace Yespo\Integrations\Products;

/**
 * A site without translations: the main language is the locale of the site, no product has translations.
 */
class Yespo_Null_Translation_Provider implements Yespo_Translation_Provider
{
	/**
	 * @return string
	 */
	public function get_default_language(): string {
		return '';
	}

	/**
	 * @param \WC_Product $product Product or variation.
	 * @return array
	 */
	public function get_translations( \WC_Product $product ): array {
		return array();
	}
}
