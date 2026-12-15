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

use Yespo\Engine\Base;
use Yespo\Integrations\Esputnik\Yespo_Admin_State;
use Yespo\Integrations\Esputnik\Yespo_Site_State;

/**
 * Create the settings page in the backend
 */
class Settings_Page extends Base {

	/**
	 * Initialize the class.
	 *
	 * @return void|bool
	 */
	public function initialize() {
		if ( !parent::initialize() ) {
			return;
		}

		// Add the options page and menu item.
		\add_action( 'admin_menu', array( $this, 'add_plugin_admin_menu' ) );

		$realpath        = (string) \realpath( __DIR__ );
		$plugin_basename = \plugin_basename( \plugin_dir_path( $realpath ) . 'yespo' . '.php' );
		\add_filter( 'plugin_action_links_' . $plugin_basename, array( $this, 'add_action_links' ) );
	}

	/**
	 * Register the administration menu for this plugin into the WordPress Dashboard menu.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function add_plugin_admin_menu() {
		/*
		 * Add a settings page for this plugin to the Settings menu
		 *
		 * @TODO:
		 *
		 * - Change 'manage_options' to the capability you see fit
		 *   For reference: http://codex.wordpress.org/Roles_and_Capabilities

		add_options_page( __( 'Page Title', YESPO_TEXTDOMAIN ), YESPO_NAME, 'manage_options', YESPO_TEXTDOMAIN, array( $this, 'display_plugin_admin_page' ) );
		 *
		 */
		/*
		 * Add a settings page for this plugin to the main menu
		 *
		 */
		//\add_menu_page( \__( 'Yespo Settings', 'yespo-cdp' ), 'Yespo', 'manage_options', 'yespo-cdp', array( $this, 'display_plugin_admin_page' ), 'dashicons-rest-api', 90 );

		add_menu_page(
			__( 'Yespo Settings', 'yespo-cdp' ),
			'Yespo',
			'manage_options',
			'yespo-cdp',
			array( $this, 'display_plugin_admin_page' ),
			YESPO_PLUGIN_URL . 'assets/images/yespo-menu-icon.svg',
			90
		);

	}

	/**
	 * Render the settings page for this plugin.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function display_plugin_admin_page() {
		include_once YESPO_PLUGIN_ROOT . 'backend/views/settings.php';
	}

	public function display_plugin_settings_page() {
		include_once YESPO_PLUGIN_ROOT . 'backend/views/settings.php';
	}

	/**
	 * Add settings action link to the plugins page.
	 *
	 * @since 1.0.0
	 * @param array $links Array of links.
	 * @return array
	 */
	public function add_action_links( array $links ) {
		return \array_merge(
			array(
				'settings' => '<a href="' . \admin_url( 'admin.php?page=' . 'yespo-cdp' ) . '">' . \__( 'Settings', 'yespo-cdp' ) . '</a>',
			),
			$links
		);
	}

	/**
	 * Lines of the status panel of the plugin page: the connection of the site and what limits it. Read from the site itself,
	 * nothing is asked of Yespo.
	 *
	 * @return array[] Each: type (success, info, warning or error) and text (plain, to be escaped by the view); the first line is
	 *                 the state of the connection (the page script replaces it after its key check); the address change has a
	 *                 support link and a dismiss link as well.
	 */
	public function get_status_lines() {
		$state = Yespo_Admin_State::get( true );
		$lines = array();

		if ( '' !== $state['reason'] ) {
			$lines[] = array(
				'type' => Yespo_Site_State::REASON_NO_KEY === $state['reason'] ? 'info' : 'warning',
				'text' => Yespo_Admin_State::get_idle_text( $state['reason'] ),
			);

			return $lines;
		}

		$lines[] = array(
			'type' => 'success',
			'text' => Yespo_Admin_State::get_connected_text(),
		);

		if ( $state['pause_until'] > 0 ) {
			$lines[] = array(
				'type' => 'warning',
				/* translators: %s: date and time the sending resumes at. */
				'text' => \sprintf( \__( 'Yespo is unavailable. Sending data to Yespo is paused until %s and resumes by itself.', 'yespo-cdp' ), \wp_date( \get_option( 'date_format' ) . ' ' . \get_option( 'time_format' ), $state['pause_until'] ) ),
			);
		}

		if ( $state['migrating'] ) {
			$lines[] = array(
				'type' => 'info',
				'text' => \__( 'The plugin data is being updated after the plugin update. The data export starts when it is done.', 'yespo-cdp' ),
			);
		}

		if ( $state['catch_up'] ) {
			$lines[] = array(
				'type' => 'info',
				'text' => \__( 'Changes that could not be sent earlier are waiting to be sent to Yespo.', 'yespo-cdp' ),
			);
		}

		if ( '' !== $state['tracking_error'] ) {
			$lines[] = array(
				'type' => 'warning',
				/* translators: %s: message of Yespo. */
				'text' => \sprintf( \__( 'The tracking domain of this site is not registered in Yespo: %s', 'yespo-cdp' ), $state['tracking_error'] ),
			);
		} elseif ( '' !== $state['held_domain'] ) {
			$lines[] = array(
				'type' => 'info',
				/* translators: %s: domain. */
				'text' => \sprintf( \__( 'Tracking domain held by Yespo: %s', 'yespo-cdp' ), $state['held_domain'] ),
			);
		}

		if ( '' !== $state['webpush_message'] ) {
			$lines[] = array(
				'type' => 'warning',
				/* translators: %s: message of Yespo. */
				'text' => \sprintf( \__( 'Web push is unavailable: %s', 'yespo-cdp' ), $state['webpush_message'] ),
			);
		} elseif ( $state['webpush_registered'] ) {
			$lines[] = array(
				'type' => 'info',
				'text' => \__( 'Web push is registered.', 'yespo-cdp' ),
			);
		}

		if ( ! empty( $state['address_changed'] ) ) {
			$lines[] = array_merge( array( 'type' => 'warning' ), Yespo_Admin_State::get_address_changed_item( $state['address_changed'] ) );
		}

		return $lines;
	}

}
