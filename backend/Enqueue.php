<?php

/**
 * Yespo
 *
 * @package   Yespo
 * @author    Yespo Omnichannel CDP <yespoplugin@yespo.io>
 * @copyright 2022 Yespo
 * @license   GPL 3.0+
 * @link      https://yespo.io/
 */

namespace Yespo\Backend;

use Inpsyde\Assets\Asset;
use Inpsyde\Assets\AssetManager;
use Inpsyde\Assets\Style;
use Yespo\Engine\Base;

/**
 * This class contain the Enqueue stuff for the backend
 */
class Enqueue extends Base {

	/**
	 * Initialize the class.
	 *
	 * @return void|bool
	 */
	public function initialize() {
		if ( !parent::initialize() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification
		if (isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'])) === 'yespo-cdp') {
			\add_action(AssetManager::ACTION_SETUP, array($this, 'enqueue_assets'));
		}

	}

	/**
	 * Enqueue assets with Inpyside library https://inpsyde.github.io/assets
	 *
	 * @param \Inpsyde\Assets\AssetManager $asset_manager The class.
	 * @return void
	 */
	public function enqueue_assets( AssetManager $asset_manager ) {
		// Load the admin style sheet (the script of the page is enqueued with its localization by the plugin's functions).
		$assets = $this->enqueue_admin_styles();

		if ( !empty( $assets ) ) {
			foreach ( $assets as $asset ) {
				$asset_manager->register( $asset );
			}
		}

	}

	/**
	 * Register and enqueue admin-specific style sheet.
	 *
	 * @since 1.0.0
	 * @return array
	 */
	public function enqueue_admin_styles() {
		$styles = array();

		$styles[0] = new Style( YESPO_TEXTDOMAIN . '-admin-style', \plugins_url( 'assets/build/plugin-admin.css', YESPO_PLUGIN_ABSOLUTE ) );
		$styles[0]->forLocation( Asset::BACKEND )->withVersion( YESPO_VERSION );
		$styles[0]->withDependencies( 'dashicons' );

		return $styles;
	}

}
