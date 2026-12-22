<?php

namespace Yespo\Integrations\Products;

/**
 * Access to the translation provider of the current request.
 *
 * The class has no constructor and keeps nothing: the provider is asked for on every call.
 */
class Yespo_Translations
{
	/**
	 * @return Yespo_Translation_Provider The provider set by the filter "yespo_translation_provider", otherwise the null one.
	 */
	public static function get_provider() {
		$default = new Yespo_Null_Translation_Provider();

		/**
		 * The source of the translations of the site.
		 *
		 * @param Yespo_Translation_Provider $provider Default: no translations.
		 */
		$provider = apply_filters( 'yespo_translation_provider', $default );

		return $provider instanceof Yespo_Translation_Provider ? $provider : $default;
	}
}
