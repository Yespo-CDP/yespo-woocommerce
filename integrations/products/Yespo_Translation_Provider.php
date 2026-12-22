<?php

namespace Yespo\Integrations\Products;

/**
 * Source of the translations of a site (a multilingual plugin).
 *
 * The active provider is given by Yespo_Translations::get_provider().
 */
interface Yespo_Translation_Provider
{
	/**
	 * Main language of the site.
	 *
	 * @return string Locale or language code ("uk_UA", "uk-UA", "uk"), not a custom URL slug; empty when the provider does
	 *                not know it (the locale of the site is used then).
	 */
	public function get_default_language(): string;

	/**
	 * Translations of a product or a variation into the other languages.
	 *
	 * @param \WC_Product $product Product or variation of the main language.
	 * @return array Language => array with the keys name, url, description and categories (the categories as in the product
	 *               payload); empty when there are none. A field without a value is left out, never null.
	 */
	public function get_translations( \WC_Product $product ): array;
}
