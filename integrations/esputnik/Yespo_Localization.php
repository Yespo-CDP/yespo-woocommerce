<?php

namespace Yespo\Integrations\Esputnik;

class Yespo_Localization
{
	public static function localize_template(){
		return wp_localize_script( YESPO_TEXTDOMAIN . '-settings-admin', 'yespoVars', array(
			'error' => esc_html__( 'Some error have occurred. Try to resume synchronization. If it doesn’t help, contact Support', 'yespo-cdp' ),
			'error401' => esc_html__( 'Invalid API key. Please enter a valid API key. No data will be lost.', 'yespo-cdp' ),
			'invalidAPIKey' => esc_html__( 'Invalid API key.', 'yespo-cdp' ),
			'statusConnected' => esc_html( Yespo_Admin_State::get_connected_text() ),
			'statusUnauthorized' => esc_html( Yespo_Admin_State::get_idle_text( Yespo_Site_State::REASON_UNAUTHORIZED ) ),
			'statusNoKey' => esc_html( Yespo_Admin_State::get_idle_text( Yespo_Site_State::REASON_NO_KEY ) ),
			'trackerAdded' => esc_html__( 'Web tracking is successfully configured', 'yespo-cdp' ),
			'webPushAdded' => esc_html__( 'Web push is successfully configured. Manage notifications in your Yespo account.', 'yespo-cdp' ),
			'pluginUrl' => esc_url( YESPO_PLUGIN_URL ),
			'ajaxUrl' => esc_url( admin_url( 'admin-ajax.php' ) ),
			'nonceApiKeyForm' => wp_nonce_field('yespo_plugin_settings_save', 'yespo_plugin_settings_nonce', true, false),
			'apiKeyValue' => isset( $yespo_api_key ) ? esc_js( $yespo_api_key ) : '',
			'apiKeyText' => esc_html__( 'The API key to connect the account can be received by the', 'yespo-cdp' ),
			'yespoLink' => 'https://my.yespo.io/settings-ui/#/api-keys-list',
			'yespoLinkText' => esc_html__( 'link', 'yespo-cdp' ),
			'yespoApiKey' => esc_js(__( 'API Key', 'yespo-cdp' )),
			'synchronize' =>  esc_js(__('Synchronize', 'yespo-cdp')),

			'getScriptButtonText' => esc_html__( 'Configure Web Tracking', 'yespo-cdp' ),
			'getScriptSpanText' => esc_html__( 'General script will be added to the website and web tracking events will be configured', 'yespo-cdp' ),
			'getTrackingScriptNonce' => wp_nonce_field('yespo_get_tracking_script', 'yespo_get_tracking_script_nonce', true, false),
			'getWebpushScriptNonce' => wp_nonce_field('yespo_get_webpush_script', 'yespo_get_webpush_script_nonce', true, false),

			//'getCurrentStatus500Nonce' => wp_nonce_field('yespo_get_current_status_500', 'yespo_get_current_status_500_nonce', true, false),
			'getCurrentStatus500Nonce' => wp_create_nonce('yespo_get_current_status_500'),

			'getTryAgainText' => esc_html__( 'Try again', 'yespo-cdp' ),
			'getTryAgainWebtrackingSpanText' => esc_html__( 'Unable to install Site script.', 'yespo-cdp' ),
			'getTryAgainWebpushSpanText' => esc_html__( 'Unable to install Web Push script.', 'yespo-cdp' ),
			'getTryAgainSpanLinkText' => esc_html__( 'Please contact support', 'yespo-cdp' ),
			'yespoLinkSupport' => 'https://yespo.io/support',

			'setConfiguringWebtrackingTitle' => esc_html__( 'App Inbox', 'yespo-cdp' ),
			'setConfiguringTrackingScriptNonce' => wp_nonce_field('yespo_set_configuring_webtracking_script_action', 'yespo_set_configuring_webtracking_script_name', true, false),
			'setConfiguringWebtrackingSpanText' => esc_html__( 'App Inbox is a communication channel that allows you to deliver rich, personalized content to users directly on your mobile app or website.', 'yespo-cdp' ),
			'setConfiguringWebtrackingButtonTextEnable' => esc_html__( 'Enable', 'yespo-cdp' ),
			'setConfiguringWebtrackingButtonTextDisable' => esc_html__( 'Disable', 'yespo-cdp' ),
			'getWebtrackingStatus' => (new \Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script_Configuration())->get_app_inbox_status(),

			'yespoGetAccountYespoNameNonce' => wp_create_nonce('yespo_get_account_yespo_name'),
			'yespoCheckApiAuthorizationYespoNonce' => wp_create_nonce('yespo_check_api_authorization_yespo'),
			'yespoGetUsersTotalExportNonce' => wp_create_nonce('yespo_get_users_total_export'),
			'yespoGetProcessExportUsersDataToEsputnikNonce' => wp_create_nonce('yespo_get_process_export_users_data_to_esputnik'),

			'yespoStopExportDataToYespoNonce' => wp_create_nonce('yespo_stop_export_data_to_yespo'),
			'yespoResumeExportDataNonce' => wp_create_nonce('yespo_resume_export_data'),

			'yespoSaveProductSyncSettingsNonce' => wp_create_nonce('yespo_save_product_sync_settings'),
			'yespoProductSyncEnableNonce' => wp_create_nonce('yespo_product_sync_enable'),
			'yespoProductSyncDisableNonce' => wp_create_nonce('yespo_product_sync_disable'),
			'yespoProductSyncRetryNonce' => wp_create_nonce('yespo_product_sync_retry'),
			'yespoProductSyncStatusNonce' => wp_create_nonce('yespo_product_sync_status'),

			'productSync' => self::get_product_sync_data(),
			'exportSync' => self::get_export_sync_data(),

		));
	}

	/**
	 * State and changing texts of the product sync section of the plugin page. The values of a nested array are not decoded by
	 * wp_localize_script() and the page inserts them as text, so they are not escaped here.
	 *
	 * @return array|null Null without WooCommerce: the page has no section then.
	 */
	private static function get_product_sync_data() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return null;
		}

		return array(
			'state' => \Yespo\Integrations\Products\Yespo_Products_Pass::get_status(),
			'texts' => array(
				'enabled'       => __( 'Enabled', 'yespo-cdp' ),
				'disabled'      => __( 'Disabled', 'yespo-cdp' ),
				'enable'        => __( 'Enable', 'yespo-cdp' ),
				'disable'       => __( 'Disable', 'yespo-cdp' ),
				'inProgress'    => __( 'In progress', 'yespo-cdp' ),
				'complete'      => __( 'Complete', 'yespo-cdp' ),
				'invalidKey'    => __( 'Invalid API key.', 'yespo-cdp' ),
				'chooseSource'  => __( 'Choose a brand source', 'yespo-cdp' ),
				'brandSaved'    => __( 'The brand source was saved.', 'yespo-cdp' ),
				'requestFailed' => __( 'The request failed. Reload the page and try again.', 'yespo-cdp' ),
			),
		);
	}

	/**
	 * State and changing texts of the Contacts and Orders sections of the plugin page. Reading the state starts nothing: a
	 * run is started by the request of the page script. Not escaped, as in get_product_sync_data().
	 *
	 * @return array
	 */
	private static function get_export_sync_data() {
		return array(
			'state' => Yespo_Export_Run::get_progress(),
			'texts' => array(
				'notStarted'    => __( 'Not started', 'yespo-cdp' ),
				'inProgress'    => __( 'In progress', 'yespo-cdp' ),
				'paused'        => __( 'Paused', 'yespo-cdp' ),
				'complete'      => __( 'Complete', 'yespo-cdp' ),
				'invalidKey'    => __( 'Invalid API key.', 'yespo-cdp' ),
				'error'         => __( 'Some error have occurred. Try to resume synchronization. If it doesn’t help, contact Support', 'yespo-cdp' ),
				'blocked'       => __( 'Outgoing activity on the server is blocked. Please contact your provider to resolve this issue. Data synchronization will automatically be resumed without any data loss once the issue is resolved.', 'yespo-cdp' ),
				'requestFailed' => __( 'The request failed. Reload the page and try again.', 'yespo-cdp' ),
			),
		);
	}
}