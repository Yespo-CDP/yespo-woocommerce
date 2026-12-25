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

/**
 * Get the settings of the plugin in a filterable way
 *
 * @since 1.0.0
 * @return array
 */

if ( ! defined( 'ABSPATH' ) ) exit;

function yespo_get_settings() {
	return apply_filters( 'yespo_get_settings', get_option( YESPO_TEXTDOMAIN . '-settings' ) );
}

/**
 * Answer an admin AJAX action that would send data with the reason and stop, when the site is idle.
 *
 * @param string $where Name of the action (goes to the local log).
 */
function yespo_refuse_when_idle( $where ) {
	if ( \Yespo\Integrations\Esputnik\Yespo_Site_State::gate( $where ) ) {
		return;
	}

	$reason = \Yespo\Integrations\Esputnik\Yespo_Site_State::get_idle_reason();

	wp_send_json_error(
		array(
			'reason'  => $reason,
			'message' => \Yespo\Integrations\Esputnik\Yespo_Admin_State::get_idle_text( $reason ),
		)
	);
}

/**
 * Answer an admin AJAX action that would start or continue the export with the reason and stop, while the data of the site is
 * being migrated after an update (the export waits for it).
 *
 * @param string $where Name of the action (goes to the local log).
 */
function yespo_refuse_when_migrating( $where ) {
	if ( ! \Yespo\Integrations\Esputnik\Yespo_Migration::is_pending() ) {
		return;
	}

	\Yespo\Integrations\Esputnik\Yespo_Site_State::log_not_sent( $where, 'the data of the site is being updated' );

	wp_send_json_error(
		array(
			'reason'  => 'migrating',
			'message' => __( 'The plugin data is being updated after the plugin update. Please try again in a few minutes.', 'yespo-cdp' ),
		)
	);
}

/**
 * Notices of the Yespo connection of the current site, built from the stored state only (no call to Yespo).
 *
 * @return array[] Each: type (error, warning or info), text, and optionally link_url and link_text (a link after the text) and
 *                 dismiss_action (the admin AJAX action that stores that the user closed the notice).
 */
function yespo_get_admin_notices() {
	$state    = \Yespo\Integrations\Esputnik\Yespo_Admin_State::get();
	$reason   = $state['reason'];
	$notices  = array();
	$settings = admin_url( 'admin.php?page=yespo-cdp' );

	// An idle site: the reason is the notice; a site without a key has the form on the plugin page, as before.
	if ( '' !== $reason ) {
		if ( \Yespo\Integrations\Esputnik\Yespo_Site_State::REASON_UNAUTHORIZED === $reason ) {
			$notices[] = array(
				'type'      => 'error',
				'text'      => \Yespo\Integrations\Esputnik\Yespo_Admin_State::get_idle_text( $reason ),
				'link_url'  => $settings,
				'link_text' => __( 'Open the Yespo settings', 'yespo-cdp' ),
			);
		} elseif ( \Yespo\Integrations\Esputnik\Yespo_Site_State::REASON_ACCOUNT_TAKEN === $reason ) {
			$notices[] = array(
				'type'      => 'warning',
				'text'      => \Yespo\Integrations\Esputnik\Yespo_Admin_State::get_idle_text( $reason ),
				'link_url'  => $settings,
				'link_text' => __( 'Open the Yespo settings', 'yespo-cdp' ),
			);
		}

		return $notices;
	}

	if ( $state['pause_until'] > 0 ) {
		$notices[] = array(
			'type' => 'warning',
			'text' => \Yespo\Integrations\Esputnik\Yespo_Admin_State::get_pause_text( $state['pause_until'] ),
		);
	}

	if ( '' !== $state['webpush_message'] ) {
		$notices[] = array(
			'type' => 'warning',
			/* translators: %s: message of Yespo. */
			'text' => sprintf( __( 'Web push is unavailable: %s', 'yespo-cdp' ), $state['webpush_message'] ),
		);
	}

	if ( '' !== $state['tracking_error'] ) {
		$notices[] = array(
			'type' => 'warning',
			/* translators: %s: message of Yespo. */
			'text' => sprintf( __( 'The tracking domain of this site is not registered in Yespo: %s', 'yespo-cdp' ), $state['tracking_error'] ),
		);
	}

	if ( ! empty( $state['address_changed'] ) ) {
		$notices[] = array_merge( array( 'type' => 'warning' ), \Yespo\Integrations\Esputnik\Yespo_Admin_State::get_address_changed_item( $state['address_changed'] ) );
	}

	if ( yespo_is_product_sync_notice_due() ) {
		$notices[] = array(
			'type'           => 'info',
			'text'           => __( 'Product sync with Yespo is off. Choose the brand source and enable it to send your products.', 'yespo-cdp' ),
			'link_url'       => $settings,
			'link_text'      => __( 'Open the Yespo settings', 'yespo-cdp' ),
			'dismiss_action' => 'yespo_dismiss_product_sync_notice',
		);
	}

	return $notices;
}

/**
 * Show the notices of the Yespo connection: site administrators only, every admin page of the site except the plugin page
 * (it shows the same on its own).
 */
function yespo_admin_notices_function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

	if ( $screen && 'toplevel_page_yespo-cdp' === $screen->id ) {
		return;
	}

	foreach ( yespo_get_admin_notices() as $notice ) {
		$links = '';

		if ( ! empty( $notice['link_url'] ) ) {
			$links .= ' <a href="' . esc_url( $notice['link_url'] ) . '">' . esc_html( $notice['link_text'] ) . '</a>';
		}

		if ( ! empty( $notice['dismiss_url'] ) ) {
			$links .= ' <a href="' . esc_url( $notice['dismiss_url'] ) . '">' . esc_html( $notice['dismiss_text'] ) . '</a>';
		}

		// A notice with the close button of WordPress: the script stores that the user closed it.
		if ( ! empty( $notice['dismiss_action'] ) ) {
			wp_enqueue_script( YESPO_TEXTDOMAIN . '-admin-notices', plugins_url( 'assets/build/plugin-notices.js', YESPO_PLUGIN_ABSOLUTE ), array(), (string) filemtime( YESPO_PLUGIN_ROOT . 'assets/build/plugin-notices.js' ), true );

			printf(
				'<div class="notice notice-%1$s is-dismissible yespoDismissibleNotice" data-action="%2$s" data-nonce="%3$s"><p>%4$s</p></div>',
				esc_attr( $notice['type'] ),
				esc_attr( $notice['dismiss_action'] ),
				esc_attr( wp_create_nonce( $notice['dismiss_action'] ) ),
				esc_html( $notice['text'] ) . wp_kses_post( $links )
			);
			continue;
		}

		echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . '"><p>' . esc_html( $notice['text'] ) . wp_kses_post( $links ) . '</p></div>';
	}
}
add_action( 'admin_notices', 'yespo_admin_notices_function' );

/**
 * Dismiss the "site address changed" notice (the link of the notice with its nonce). The change stays recorded as dismissed, so
 * the hourly address check does not store it again; a key save clears it.
 */
function yespo_dismiss_address_changed_function() {
	if ( ! isset( $_GET['yespo_dismiss_address_changed'], $_GET['_wpnonce'] ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'yespo_dismiss_address_changed' ) ) {
		return;
	}

	$options = get_option( 'yespo_options', array() );
	$key     = \Yespo\Integrations\Webtracking\Yespo_Site_Url::ADDRESS_CHANGED;

	if ( is_array( $options ) && ! empty( $options['yespo_api_key'] ) && isset( $options[ $key ] ) && is_array( $options[ $key ] ) ) {
		yespo_update_options_key( $key, array_merge( $options[ $key ], array( 'dismissed' => true ) ), (string) $options['yespo_api_key'] );
	}

	wp_safe_redirect( remove_query_arg( array( 'yespo_dismiss_address_changed', '_wpnonce' ) ) );
	exit;
}
add_action( 'admin_init', 'yespo_dismiss_address_changed_function' );

/**
 * Is the "product sync is off" notice due for the current user: the sync was never on, the account of the site is known,
 * WooCommerce is active and the user has not closed the notice of this account. Read from the site itself. The caller has
 * checked that the site can send and that the user is an administrator.
 *
 * @return bool
 */
function yespo_is_product_sync_notice_due() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return false;
	}

	$org_id = \Yespo\Integrations\Esputnik\Yespo_Marks::get_org_id();

	if ( '' === $org_id || \Yespo\Integrations\Products\Yespo_Product_Sync_State::has_ever_enabled() ) {
		return false;
	}

	return get_user_meta( get_current_user_id(), yespo_get_product_sync_notice_meta_key(), true ) !== $org_id;
}

/**
 * The user meta that keeps the account the user closed the "product sync is off" notice for, one per site.
 *
 * @param int|null $blog_id Site of the key, null for the current one.
 * @return string
 */
function yespo_get_product_sync_notice_meta_key( $blog_id = null ) {
	global $wpdb;

	return $wpdb->get_blog_prefix( $blog_id ) . 'yespo_product_sync_notice';
}

/***
 * Close the "product sync is off" notice for the current user on the current site, for the account the site has now.
 */
function yespo_dismiss_product_sync_notice_function() {

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'status' => 'forbidden', 'message' => yespo_get_security_check_message() ), 403 );
	}

	if ( ! isset( $_POST['yespo_dismiss_product_sync_notice_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['yespo_dismiss_product_sync_notice_nonce'] ) ), 'yespo_dismiss_product_sync_notice' ) ) {
		wp_send_json_error( array( 'status' => 'invalid_nonce', 'message' => yespo_get_security_check_message() ), 403 );
	}

	$org_id = \Yespo\Integrations\Esputnik\Yespo_Marks::get_org_id();

	if ( '' !== $org_id ) {
		update_user_meta( get_current_user_id(), yespo_get_product_sync_notice_meta_key(), $org_id );
	}

	wp_send_json_success();
}
add_action( 'wp_ajax_yespo_dismiss_product_sync_notice', 'yespo_dismiss_product_sync_notice_function' );


/*** Get profile username on Yespo ***/
function yespo_get_account_profile_name_function(){

	if ( ! isset( $_GET['yespo_get_account_yespo_name_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_get_account_yespo_name_nonce'])), 'yespo_get_account_yespo_name' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	if (isset($_GET['action']) && sanitize_text_field(wp_unslash($_GET['action'])) === 'yespo_get_account_yespo_name') {
		$organisationName = '';
		if ( get_option( 'yespo_options' ) !== false ) {
			$options = get_option('yespo_options', array());
			if (isset($options['yespo_username'])) $organisationName = sanitize_text_field($options['yespo_username']);
		}
		if($organisationName){
			wp_send_json_success(['username' => $organisationName]);
		} else wp_send_json_error(0);
	}
	wp_die();
}
add_action('wp_ajax_yespo_get_account_yespo_name', 'yespo_get_account_profile_name_function');

/** check authorization **/
function yespo_check_api_authorization_function(){

	if ( ! isset( $_GET['yespo_check_api_authorization_yespo_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_check_api_authorization_yespo_nonce'])), 'yespo_check_api_authorization_yespo' ) ) {
		wp_send_json_error( array( 'auth' => 'forbidden', 'message' => yespo_get_security_check_message() ), 403 );
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	if(isset($_GET['action']) && sanitize_text_field(wp_unslash($_GET['action'])) === 'yespo_check_api_authorization_yespo' ) {
		if ( ! \Yespo\Integrations\Esputnik\Yespo_Site_State::has_key() ) {
			wp_send_json_error(['auth' => 'no_key']);
		}

		// The account of the site is held by another site of the network: the form with the reason, no call to Yespo. A stored
		// "unauthorized" state does not stop the check (a working key clears it), the account being taken does.
		if ( \Yespo\Integrations\Esputnik\Yespo_Site_State::REASON_ACCOUNT_TAKEN === \Yespo\Integrations\Esputnik\Yespo_Site_State::get_idle_reason() ) {
			wp_send_json_error(['auth' => 'account_taken', 'message' => yespo_get_account_taken_message()]);
		}

		$result = (new \Yespo\Integrations\Esputnik\Yespo_Account())->get_account_info(); // a 401 puts the site idle
		$code = (int) $result['code'];

		if (\Yespo\Integrations\Esputnik\Yespo_Api_Client::is_unavailable($result) || \Yespo\Integrations\Esputnik\Yespo_Api_Client::is_rate_limited($result)) {
			wp_send_json_error(['auth' => 'unavailable', 'message' => yespo_get_unavailable_message()]);
		}

		if (\Yespo\Integrations\Esputnik\Yespo_Api_Client::is_unauthorized($result)) {
			wp_send_json_error(['auth' => 'incorrect', 'code' => $code]);
		}

		// Any other answer that is not a 200 says nothing about the key: no form, nothing is stored.
		if ($code !== 200) {
			wp_send_json_error(['auth' => 'unavailable', 'message' => yespo_get_unavailable_message()]);
		}

		// The key works again.
		\Yespo\Integrations\Esputnik\Yespo_Site_State::clear_state(array(\Yespo\Integrations\Esputnik\Yespo_Site_State::REASON_UNAUTHORIZED));

		$can_send = \Yespo\Integrations\Esputnik\Yespo_Site_State::gate('key check');

		/* webtracking */
		$is_webtracking = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->is_script_in_options();
		$display_webtracking_form = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->get_form_500();
		$webtracking_label_400 = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->get_label_400();
		$webtracking_label_500 = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->get_label_500();

		$get_webtracking_response = 200;
		if((!$is_webtracking && $display_webtracking_form) || (!$is_webtracking && $webtracking_label_400) ) $get_webtracking_response = 400;
		else if(!$is_webtracking && $webtracking_label_500) $get_webtracking_response = 500;

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('api', $is_webtracking, 'pered umovou 500 api webtracking');
		if($get_webtracking_response && ($get_webtracking_response === 400 || $get_webtracking_response === 404) && !$is_webtracking) $is_webtracking = false;
		if($get_webtracking_response && $get_webtracking_response === 500 && !$is_webtracking){

			(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('500', $get_webtracking_response, 'umova inside 500 api');
			if ($can_send) $is_webtracking = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->check_exist_label_500();
		}
		if($get_webtracking_response > 199 && $get_webtracking_response < 300){
			(new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->remove_label_500();
			(new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->remove_form_500();
		}

		/* webpush */
		$is_webpush = (new Yespo\Integrations\Webpush\Yespo_Web_Push())->check_webpush_installation(); // webpush
		$display_wepush_form = (new Yespo\Integrations\Webpush\Yespo_Web_Push())->get_form_500();
		$webpush_label_400 = (new Yespo\Integrations\Webpush\Yespo_Web_Push())->get_label_400();
		$webpush_label_500 = (new Yespo\Integrations\Webpush\Yespo_Web_Push())->get_label_500();

		$get_push_response = 200;
		if((!$is_webpush && $display_wepush_form) || (!$is_webpush && $webpush_label_400) ) $get_push_response = 400;
		else if(!$is_webpush && $webpush_label_500) $get_push_response = 500;

		//(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('api', $is_webpush, 'pered umovou 500 api');
		if($get_push_response && ($get_push_response === 400 || $get_push_response === 404) && !$is_webpush) $is_webpush = false;
		if($get_push_response && $get_push_response === 500 && !$is_webpush){

			(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('500', $get_push_response, 'umova inside 500 api');

			if ($can_send) $is_webpush = (new Yespo\Integrations\Webpush\Yespo_Web_Push())->check_exist_label_500();
		}
		if($get_push_response > 199 && $get_push_response < 300){
			(new Yespo\Integrations\Webpush\Yespo_Web_Push())->remove_label_500();
			(new Yespo\Integrations\Webpush\Yespo_Web_Push())->remove_form_500();
		}

		if ($can_send) (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->add_tenant_id_to_options(); // tenant

		wp_send_json_success(['auth' => 'success', 'tracker' => $is_webtracking, 'webpush' => $is_webpush, 'webpush_line' => yespo_get_webpush_status_line()]);
	}
	wp_die();
}
add_action('wp_ajax_yespo_check_api_authorization_yespo', 'yespo_check_api_authorization_function');

/** check authorization via form **/
function yespo_save_settings_via_form_function() {

	if ( ! isset( $_POST['yespo_plugin_settings_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_POST['yespo_plugin_settings_nonce'])), 'yespo_plugin_settings_save' ) ) {
		wp_send_json_error( array( 'status' => 'forbidden', 'message' => yespo_get_security_check_message() ), 403 );
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
	}

	if(isset($_POST['action']) && sanitize_text_field(wp_unslash($_POST['action'])) === 'yespo_check_api_key_esputnik' ) {
		$api_key = isset($_POST['yespo_api_key']) ? sanitize_text_field(wp_unslash($_POST['yespo_api_key'])) : '';

		// One call to Yespo: the answer decides, and the account is read from the same answer.
		$accountClass = new \Yespo\Integrations\Esputnik\Yespo_Account();
		$result = $api_key === '' ? array('code' => 401, 'body' => '') : $accountClass->get_account_info($api_key);
		$code = (int) $result['code'];

		// No answer, 429 or 5xx: nothing is known about the key, so the stored key stays.
		if ($api_key !== '' && (\Yespo\Integrations\Esputnik\Yespo_Api_Client::is_unavailable($result) || \Yespo\Integrations\Esputnik\Yespo_Api_Client::is_rate_limited($result))) {
			wp_send_json(array(
				'status' => 'unavailable',
				'message' => wp_kses_post('<div class="errorAPiKey"><p>' . esc_html(yespo_get_unavailable_message()) . '</p></div>'),
				'total' => esc_html__("Completed unsuccessfully!", 'yespo-cdp'),
			));
		}

		if ($code !== 200) {
			if (\Yespo\Integrations\Esputnik\Yespo_Site_State::has_key()) {
				$error_message = (is_array($result['body']) && isset($result['body']['errors']['message']) && is_string($result['body']['errors']['message'])) ? $result['body']['errors']['message'] : $code . ' ERROR';
				Yespo\Integrations\Webtracking\Yespo_Logging_Remote::add_api_key_error($error_message);
			}
			wp_send_json(array(
				'status' => 'error',
				'message' => wp_kses_post('<div class="errorAPiKey"><p>' . esc_html(\Yespo\Integrations\Esputnik\Yespo_Admin_State::get_invalid_key_text()) . '</p></div>'),
				'total' => esc_html__("Completed unsuccessfully!", 'yespo-cdp'),
			));
		}

		$account = is_array($result['body']) ? $result['body'] : array();
		$organisationName = (isset($account['organisationName']) && is_scalar($account['organisationName'])) ? sanitize_text_field((string) $account['organisationName']) : '';
		// An answer without an orgId stores none: the export cron asks again until it gets one.
		$orgId = (isset($account['orgId']) && is_scalar($account['orgId'])) ? sanitize_text_field((string) $account['orgId']) : '';

		// The site that holds the account before this save: a takeover of the row of another site starts a clean run state.
		$holder_before = \Yespo\Integrations\Esputnik\Yespo_Account_Registry::get_holder($orgId);

		// The account is taken by the site first (nothing is stored yet): an account that another site of the network holds is
		// refused, and nothing changes.
		if (!\Yespo\Integrations\Esputnik\Yespo_Account_Registry::register(0, $orgId)) {
			wp_send_json(array(
				'status' => 'account_taken',
				'message' => wp_kses_post('<div class="errorAPiKey"><p>' . esc_html(yespo_get_account_taken_message()) . '</p></div>'),
				'total' => esc_html__("Completed unsuccessfully!", 'yespo-cdp'),
			));
		}

		$old_options = get_option('yespo_options', array());
		$old_orgId = \Yespo\Integrations\Esputnik\Yespo_Marks::get_org_id();

		// The options are replaced completely (as before): what belonged to the old key is not carried over.
		$options = array('yespo_api_key' => $api_key, 'yespo_username' => $organisationName);
		if ($orgId !== '') $options['yespo_orgId'] = $orgId;

		// The same account keeps the time the plugin was deactivated at: the changes made since are flagged by the export cron.
		if ($old_orgId !== '' && $old_orgId === $orgId && is_array($old_options) && isset($old_options['yespo_plugin_deactivated_unix'], $old_options['yespo_plugin_deactivated_datetime'])) {
			$options['yespo_plugin_deactivated_unix'] = $old_options['yespo_plugin_deactivated_unix'];
			$options['yespo_plugin_deactivated_datetime'] = $old_options['yespo_plugin_deactivated_datetime'];
		}

		update_option('yespo_options', $options);

		// The registry is read again now that the key is stored: until this moment the site was no valid holder of the new
		// account (its stored orgId was the old one), so another site may have taken the row in between. The key stays saved,
		// the site is idle as "account taken" (the registry says so) and nothing more is changed.
		if (!\Yespo\Integrations\Esputnik\Yespo_Account_Registry::register(0, $orgId)) {
			wp_send_json(array(
				'status' => 'account_taken',
				'message' => wp_kses_post('<div class="errorAPiKey"><p>' . esc_html(yespo_get_account_taken_message()) . '</p></div>'),
				'total' => esc_html__("Completed unsuccessfully!", 'yespo-cdp'),
				// the key is saved and the site is idle now: the status line of the page shows this text (plain)
				'idle_text' => yespo_get_account_taken_message(),
			));
		}

		// Another account, or the account of a row that another site held (this site takes it over): what the site knew of the
		// old state (the runs, the pending deletes, the window of orders, the send pause, the retry jobs) is not valid here. The
		// registry row of the old account is released only when the account changes. An answer without an orgId changes none of
		// this: the site does not know its new account yet, so nothing is released or closed; the export cron saves the orgId
		// later and registers the site then. The same account entered again by its own site (also on a single site) keeps all
		// of it. The tracking script and web push are set up below in any case (they need the key only and nothing else sets them
		// up later).
		if ($orgId !== '') {
			$took_over = is_multisite() && $holder_before > 0 && $holder_before !== (int) get_current_blog_id();

			if ($old_orgId !== $orgId) {
				if ($old_orgId !== '') \Yespo\Integrations\Esputnik\Yespo_Account_Registry::release_account($old_orgId, get_current_blog_id());
			}

			if ($old_orgId !== $orgId || $took_over) \Yespo\Integrations\Esputnik\Yespo_Account::reset_run_state();
		}

		// The time of the last run is not valid for the account that was just entered (a copy of a site carries the one of its
		// source): the next daily check does not wait for it.
		delete_option(\Yespo\Integrations\Esputnik\Yespo_Export_Run::LAST_RUN_OPTION);

		\Yespo\Integrations\Esputnik\Yespo_Site_State::clear_after_key_save();
		\Yespo\Integrations\Esputnik\Yespo_Act_Deact_Export::reconcile_cron();
		// The initial export of the site starts again (it sends what has no valid mark).
		update_option(\Yespo\Integrations\Esputnik\Yespo_Migration::REEXPORT_OPTION, array('since' => time()), false);

		Yespo\Integrations\Webtracking\Yespo_Logging_Remote::add_api_key_success();

		$get_webtracking_response = null;
		$get_push_response = null;
		if (\Yespo\Integrations\Esputnik\Yespo_Site_State::can_send()) {
			$get_webtracking_response = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->make_tracking_script(); //comment when button for tracking
			$get_push_response = (new Yespo\Integrations\Webpush\Yespo_Web_Push())->start(); //webpush
		}
		$is_webtracking = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->is_script_in_options();
		$is_webpush = (new Yespo\Integrations\Webpush\Yespo_Web_Push())->check_webpush_installation(); // webpush

		/* webtraking */
		(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('500', $get_webtracking_response, 'response via form webtracking');

		if($get_webtracking_response && ($get_webtracking_response === 400 || $get_webtracking_response === 404) && !$is_webtracking) {
			$is_webtracking = false;
			(new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->add_label_400();
		}
		if($get_webtracking_response && $get_webtracking_response== 500 && !$is_webtracking){
			$is_webtracking = 500;
			(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('500', 'inside 500 auth form', 'if 500 works webtracking');
			(new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->add_label_500();
		}

		/* webpush */
		(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('500', $get_push_response, 'response via form webpush');
		// A 400 and a 200 with errors ("web push unavailable") are stored by start() itself; no other answer sets the label.
		if($get_push_response && $get_push_response === 500 && !$is_webpush){
			$is_webpush = 500;
			(new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('500', 'inside 500 auth form', 'if 500 works');
			(new Yespo\Integrations\Webpush\Yespo_Web_Push())->add_label_500();
		}

		wp_send_json(array(
			'status' => 'success',
			'message' => wp_kses_post('<div class="notice notice-success is-dismissible"><p>' . __("Authorization is successful", 'yespo-cdp') . '</p></div>'),
			'total' => esc_html__("Completed successfully!", 'yespo-cdp'),
			'username' => $organisationName,
			'tracker' => $is_webtracking, // webtracking
			'webpush' => $is_webpush, //webpush
			'webpush_line' => yespo_get_webpush_status_line()
		));
	}
}
add_action('wp_ajax_yespo_check_api_key_esputnik', 'yespo_save_settings_via_form_function');

/**
 * Texts of the key save and the key check answers (plain text: the page inserts them as text; the key save answers that the
 * page renders as HTML escape them).
 */
function yespo_get_unavailable_message() {
	return __( 'Yespo is unavailable. Please try again later.', 'yespo-cdp' );
}

function yespo_get_account_taken_message() {
	return \Yespo\Integrations\Esputnik\Yespo_Admin_State::get_idle_text( \Yespo\Integrations\Esputnik\Yespo_Site_State::REASON_ACCOUNT_TAKEN );
}

function yespo_get_security_check_message() {
	return __( 'The security check failed. Reload the page and try again.', 'yespo-cdp' );
}

/**
 * The web push line of the status panel for the answers of the page requests: read from the stored state, so the page shows
 * what its status line shows.
 *
 * @return array type and text, empty when there is nothing to tell.
 */
function yespo_get_webpush_status_line() {
	return \Yespo\Integrations\Esputnik\Yespo_Admin_State::get_webpush_line( \Yespo\Integrations\Esputnik\Yespo_Admin_State::get( true ) );
}


/** get yespo tracking code **/
function yespo_get_yespo_tracking_code_function() {

	if ( ! isset( $_GET['yespo_get_tracking_script_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_get_tracking_script_nonce'])), 'yespo_get_tracking_script' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	yespo_refuse_when_idle('install tracking script');

	if (get_option('yespo_options') !== false) {
		$options = get_option('yespo_options', array());
		if (isset($options['yespo_api_key'])) $yespo_api_key = sanitize_text_field($options['yespo_api_key']);

		if(isset($yespo_api_key)) {
			$accountClass = new \Yespo\Integrations\Esputnik\Yespo_Account();
			$result = json_decode($accountClass->send_keys($options['yespo_api_key']));
			if (isset($result) && strpos($result->code, 'Connection refused') !== false) $result->code = 0;
			if ($result && $result->code === 401) \Yespo\Integrations\Esputnik\Yespo_Site_State::set_state(\Yespo\Integrations\Esputnik\Yespo_Site_State::REASON_UNAUTHORIZED);
			if ($result && $result->code === 200) {

				$get_webtracker_response = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->make_tracking_script();

				$is_tracking = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->is_script_in_options();

				$webtracking500 = false;
				if($get_webtracker_response === 500 && !$is_tracking){
					(new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->remove_form_500();
					(new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->add_label_500();
					$webtracking500 = true;
				}
				$webtracking400 = false;
				if(($get_webtracker_response === 400 || $get_webtracker_response === 404) && !$is_tracking) $webtracking400 = true;

				if ($is_tracking) {
					$response_data = array(
						'status' => 'success',
						'message' => wp_kses_post('<div class="notice notice-success is-dismissible"><p>' . __("Web script installed successfully", 'yespo-cdp') . '</p></div>'),
						'tracker' => $is_tracking
					);


				} else {
					$response_data = array(
						'status' => 'error',
						'message' => wp_kses_post('<div class="errorAPiKey"><p>' . __("Problem with installation web tracking script", 'yespo-cdp') . '</p></div>'),
						'total' => esc_html__("Completed unsuccessfully!", 'yespo-cdp'),
						'webtracking400' => $webtracking400,
						'webtracking500' => $webtracking500,
					);
				}
				wp_send_json($response_data);
				exit;

			}
		}
	}
}
add_action('wp_ajax_yespo_get_webtracking_script_action', 'yespo_get_yespo_tracking_code_function');


function yespo_get_yespo_webpush_code_function() {

	if ( ! isset( $_GET['yespo_get_webpush_script_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_get_webpush_script_nonce'])), 'yespo_get_webpush_script' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	yespo_refuse_when_idle('install web push script');

	if (get_option('yespo_options') !== false) {
		$options = get_option('yespo_options', array());
		if (isset($options['yespo_api_key'])) $yespo_api_key = sanitize_text_field($options['yespo_api_key']);

		if(isset($yespo_api_key)) {
			$accountClass = new \Yespo\Integrations\Esputnik\Yespo_Account();
			$result = json_decode($accountClass->send_keys($options['yespo_api_key']));
			if (isset($result) && strpos($result->code, 'Connection refused') !== false) $result->code = 0;
			if ($result && $result->code === 401) \Yespo\Integrations\Esputnik\Yespo_Site_State::set_state(\Yespo\Integrations\Esputnik\Yespo_Site_State::REASON_UNAUTHORIZED);
			if ($result && $result->code === 200) {

				$get_push_response = (new Yespo\Integrations\Webpush\Yespo_Web_Push())->start(); //webpush

				$is_webpush = (new Yespo\Integrations\Webpush\Yespo_Web_Push())->check_webpush_installation(); // webpush

				$webpush500 = false;
				if($get_push_response === 500 && !$is_webpush){
					(new Yespo\Integrations\Webpush\Yespo_Web_Push())->remove_form_500();
					(new Yespo\Integrations\Webpush\Yespo_Web_Push())->add_label_500();
					$webpush500 = true;
				}

				$webpush400 = false;
				// "Web push unavailable" is decided and stored by start().
				if(!$is_webpush && (new Yespo\Integrations\Webpush\Yespo_Web_Push())->get_label_400() !== false) $webpush400 = true;

				if ($is_webpush) {
					$response_data = array(
						'status' => 'success',
						'message' => wp_kses_post('<div class="notice notice-success is-dismissible"><p>' . __("Web script installed successfully", 'yespo-cdp') . '</p></div>'),
						'webpush' => $is_webpush,
						'webpush_line' => yespo_get_webpush_status_line()
					);


				} else {
					$response_data = array(
						'status' => 'error',
						'message' => wp_kses_post('<div class="errorAPiKey"><p>' . __("Problem with installation web tracking script", 'yespo-cdp') . '</p></div>'),
						'total' => esc_html__("Completed unsuccessfully!", 'yespo-cdp'),
						'webpush400' => $webpush400,
						'webpush500' => $webpush500,
						'webpush_line' => yespo_get_webpush_status_line()
					);
				}
				wp_send_json($response_data);
				exit;

			}
		}
	}
}
add_action('wp_ajax_yespo_get_webpush_script_action', 'yespo_get_yespo_webpush_code_function');

/*** Get profile username on Yespo ***/
function yespo_get_current_status_500_function(){

	if ( ! isset( $_GET['yespo_get_current_status_500_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_get_current_status_500_nonce'])), 'yespo_get_current_status_500' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	if (isset($_GET['action']) && sanitize_text_field(wp_unslash($_GET['action'])) === 'yespo_get_current_status_500') {

		$get_webtracking_label_400 =  (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->get_label_400();
		$get_webtracking_label_500 =  (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->get_label_500();
		$get_webpush_label_400 =  (new \Yespo\Integrations\Webpush\Yespo_Web_Push())->get_label_400();
		$get_webpush_label_500 =  (new \Yespo\Integrations\Webpush\Yespo_Web_Push())->get_label_500();
		$webtracking_code = 200;
		$webpush_code = 200;
		if ($get_webtracking_label_400 !== false) $webtracking_code = 400;
		else if ($get_webtracking_label_500 !== false) $webtracking_code = 500;

		if ($get_webpush_label_400 !== false) $webpush_code = 400;
		else if ($get_webpush_label_500 !== false) $webpush_code = 500;


		$get_webtracking_500 = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->get_form_500();
		$get_webpush_500 = (new \Yespo\Integrations\Webpush\Yespo_Web_Push())->get_form_500();

		$response_data = array(
			'status' => 'success',
			'webtracking_code' => $webtracking_code,
			'webpush_code' => $webpush_code,
			'tracker' => $get_webtracking_500, // webtracking
			'webpush' => $get_webpush_500, //webpush
			'webpush_installed' => (new \Yespo\Integrations\Webpush\Yespo_Web_Push())->check_webpush_installation(),
			'webpush_line' => yespo_get_webpush_status_line()
		);

		wp_send_json($response_data);
		exit;

	}
	wp_die();
}
add_action('wp_ajax_yespo_get_current_status_500', 'yespo_get_current_status_500_function');

/*** Runtime contact events: registration, first activity and profile change are sent once per account at the end of the request ***/
\Yespo\Integrations\Esputnik\Yespo_Contact_Events::register();

/**
 * Retry of a send that failed for a temporary reason (Action Scheduler job of the send queue). Runs on the site that
 * owns the job store; the target site's state is checked inside.
 *
 * @param int    $blog_id Blog id of the account the item belongs to.
 * @param string $type    Item type: contact or order.
 * @param int    $item_id User id or order id.
 */
function yespo_send_retry_function( $blog_id, $type, $item_id ) {
	( new \Yespo\Integrations\Esputnik\Yespo_Send_Queue() )->run_job( $blog_id, $type, $item_id );
}
add_action( 'yespo_send_retry', 'yespo_send_retry_function', 10, 3 );

/***
 * EXPORT USERS
 */
/*** The initial export as the page shows it: a run is started when one is due (the page counts nothing), then the current or the last run ***/
function yespo_get_all_users_total_export_function() {

	if ( ! isset( $_GET['yespo_get_users_total_export_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_get_users_total_export_nonce'])), 'yespo_get_users_total_export' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	Yespo\Integrations\Esputnik\Yespo_Export_Run::try_start( 'page' );
	wp_send_json( Yespo\Integrations\Esputnik\Yespo_Export_Run::get_progress() );

	wp_die();

}
add_action('wp_ajax_yespo_get_users_total_export', 'yespo_get_all_users_total_export_function');

/*** Get progress of the initial export (the run that is open, or the last one) ***/
function yespo_get_process_export_users_function(){
	if ( ! isset( $_GET['yespo_get_process_export_users_data_to_esputnik_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_get_process_export_users_data_to_esputnik_nonce'])), 'yespo_get_process_export_users_data_to_esputnik' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	if(isset($_GET['action']) && sanitize_text_field(wp_unslash($_GET['action'])) === 'yespo_get_process_export_users_data_to_esputnik' ) {
		wp_send_json(Yespo\Integrations\Esputnik\Yespo_Export_Run::get_progress());
	}
	wp_die();
}
add_action('wp_ajax_yespo_get_process_export_users_data_to_esputnik', 'yespo_get_process_export_users_function');

/*** Remove a user (single site): the orders of the user are flagged (never sent again), and a restorable delete is recorded for the
 * site and sent by the sender of the pending deletes ***/
function yespo_delete_woocommerce_user_function( $user_id ) {
	// In a network this hook only removes the user from one site (Remove, or wp_delete_user()): nothing is flagged or sent. The
	// deletion of the user from the network is handled by yespo_network_delete_user_function().
	if ( is_multisite() ) {
		return;
	}
	// Before WooCommerce zeroes the customer id of the orders (deleted_user); a failure only goes to the log.
	\Yespo\Integrations\Esputnik\Yespo_Order_Guard::on_user_deleted( $user_id );

	// A user that was sent to the account of the site: the delete is recorded as a pending row of the site (also while the site is
	// idle or Yespo is unavailable).
	\Yespo\Integrations\Esputnik\Yespo_Pending_Deletes::record_contact_delete( $user_id );
}
add_action( 'delete_user', 'yespo_delete_woocommerce_user_function');

/*** A user is deleted from the network (fires before anything is removed): the orders of the user are flagged on every site of the
 * user, and a restorable delete is recorded for every site where the customer has a valid contact mark and sent by the sender
 * of the pending deletes of that site ***/
function yespo_network_delete_user_function( $user_id, $user = null ) {
	\Yespo\Integrations\Esputnik\Yespo_Order_Guard::on_network_user_deleted( $user_id, $user );

	foreach ( \Yespo\Integrations\Esputnik\Yespo_Marks::get_valid_mark_sites( $user_id ) as $blog_id ) {
		\Yespo\Integrations\Esputnik\Yespo_Pending_Deletes::record_contact_delete( $user_id, $blog_id );
	}
}
add_action( 'wpmu_delete_user', 'yespo_network_delete_user_function', 10, 2 );

/*** Remove personal data from Yespo after erase personal data: the orders of the user are flagged, the erase is recorded for the
 * account of the current site (also when the site cannot send now) and sent by the sender of the pending deletes ***/
function yespo_clean_user_data_after_data_erased_function( $erased ){
	if ( ! is_numeric( $erased ) || $erased <= 0 ) {
		return;
	}
	$order = get_post( $erased );
	if ( ! $order || ! $order instanceof WP_Post ) {
		return;
	}

	if ( filter_var( $order->post_title, FILTER_VALIDATE_EMAIL ) ) {
		$user = get_user_by( 'email', $order->post_title );
	} else {
		$user = get_user_by( 'login', $order->post_title );
	}

	if ( $user && $user->ID ) {
		// The orders of the erased user (the account still exists) are never sent again; a failure only goes to the log.
		\Yespo\Integrations\Esputnik\Yespo_Order_Guard::on_user_erased( $user );

		\Yespo\Integrations\Esputnik\Yespo_Pending_Deletes::record_contact_erase( $user->ID );
	}
}
add_action( 'wp_privacy_personal_data_erased', 'yespo_clean_user_data_after_data_erased_function', 10, 1 );

/***
 * ORDER DELETION
 */
/*** An order is deleted for good (WooCommerce deletes it, also in the orders table, a trash cleanup or the REST API): when it was
 * sent to the account of the site, the deletion is recorded and sent by an Action Scheduler action and the export cron ***/
function yespo_order_before_delete_function( $order_id ) {
	\Yespo\Integrations\Esputnik\Yespo_Pending_Deletes::on_before_delete_order( $order_id );
}
add_action( 'woocommerce_before_delete_order', 'yespo_order_before_delete_function', 10, 1 );

/*** An order post is deleted by WordPress, bypassing WooCommerce (wp_delete_post(), wp post delete, the legacy trash cleanup) ***/
function yespo_order_post_before_delete_function( $post_id, $post = null ) {
	\Yespo\Integrations\Esputnik\Yespo_Pending_Deletes::on_before_delete_post( $post_id, $post );
}
add_action( 'before_delete_post', 'yespo_order_post_before_delete_function', 10, 2 );

/*** Action Scheduler action: send the pending deletes of the site ***/
function yespo_send_pending_deletes_function() {
	\Yespo\Integrations\Esputnik\Yespo_Pending_Deletes::run_action();
}
add_action( \Yespo\Integrations\Esputnik\Yespo_Pending_Deletes::HOOK, 'yespo_send_pending_deletes_function' );


/***
 * EXPORT ORDERS
 */
/*** set label of creation time to order ***/
function yespo_add_order_time($order_id) {
	if (!$order_id || !class_exists('WooCommerce')) {
		return;
	}

	(new Yespo\Integrations\Esputnik\Yespo_Order())->add_time_label($order_id);
}

add_action('woocommerce_thankyou', 'yespo_add_order_time', 10, 1);

/***
 * STOP EXPORT DATA
 */
function yespo_stop_export_function(){

	if ( ! isset( $_GET['yespo_stop_export_data_to_yespo_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_stop_export_data_to_yespo_nonce'])), 'yespo_stop_export_data_to_yespo' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	if(isset($_GET['action']) && sanitize_text_field(wp_unslash($_GET['action'])) === 'yespo_stop_export_data_to_yespo' ) {
		// The page shows what the run is now, as its progress poll does (a pause that did not stop anything is not a paused run).
		wp_send_json(Yespo\Integrations\Esputnik\Yespo_Export_Run::stop());
	}
	wp_die();
}
add_action('wp_ajax_yespo_stop_export_data_to_yespo', 'yespo_stop_export_function');

/***
 * RESUME EXPORT DATA
 */
function yespo_resume_export_function(){

	if ( ! isset( $_GET['yespo_resume_export_data_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_resume_export_data_nonce'])), 'yespo_resume_export_data' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	yespo_refuse_when_migrating('resume export');
	yespo_refuse_when_idle('resume export');

	if(isset($_GET['action']) && sanitize_text_field(wp_unslash($_GET['action'])) === 'yespo_resume_export_data' ) {
		$progress = Yespo\Integrations\Esputnik\Yespo_Export_Run::resume();
		wp_send_json($progress['percent']);
	}
	wp_die();
}
add_action('wp_ajax_yespo_resume_export_data', 'yespo_resume_export_function');

/***
 * Save the settings of the product sync (the source of the brand).
 */
function yespo_save_product_sync_settings_function() {

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'status' => 'forbidden', 'message' => yespo_get_security_check_message() ), 403 );
	}

	if ( ! isset( $_POST['yespo_save_product_sync_settings_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['yespo_save_product_sync_settings_nonce'] ) ), 'yespo_save_product_sync_settings' ) ) {
		wp_send_json_error( array( 'status' => 'invalid_nonce', 'message' => yespo_get_security_check_message() ), 403 );
	}

	$source    = isset( $_POST['brand_source'] ) ? sanitize_text_field( wp_unslash( $_POST['brand_source'] ) ) : '';
	$attribute = isset( $_POST['brand_attribute'] ) ? sanitize_text_field( wp_unslash( $_POST['brand_attribute'] ) ) : '';

	$result = \Yespo\Integrations\Products\Yespo_Product_Brand_Source::save( $source, $attribute );

	if ( is_wp_error( $result ) ) {
		$codes = array( 'locked' => 403, 'not_saved' => 500 );
		$code  = isset( $codes[ $result->get_error_code() ] ) ? $codes[ $result->get_error_code() ] : 400;

		wp_send_json_error( array( 'status' => $result->get_error_code(), 'message' => $result->get_error_message() ), $code );
	}

	wp_send_json_success( \Yespo\Integrations\Products\Yespo_Product_Brand_Source::get_settings_data() );
}
add_action('wp_ajax_yespo_save_product_sync_settings', 'yespo_save_product_sync_settings_function');

/**
 * Answer an AJAX action of the product sync and stop unless the request may go on: an administrator with the nonce of the
 * action and, for an action that leads to sends, WooCommerce active and the site able to send.
 *
 * @param string $action Name of the action; its nonce comes in the field "{$action}_nonce".
 * @param bool   $sends  The action leads to sends. Turning the sync off and reading its status do not: an administrator can do
 *                       both on a site that is idle (a rejected key, a taken account, no key) or has WooCommerce off.
 */
function yespo_check_product_sync_request( $action, $sends = true ) {

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'status' => 'forbidden', 'message' => yespo_get_security_check_message() ), 403 );
	}

	if ( ! isset( $_POST[ $action . '_nonce' ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $action . '_nonce' ] ) ), $action ) ) {
		wp_send_json_error( array( 'status' => 'invalid_nonce', 'message' => yespo_get_security_check_message() ), 403 );
	}

	if ( ! $sends ) {
		return;
	}

	if ( ! class_exists( 'WooCommerce' ) ) {
		wp_send_json_error( array( 'status' => 'no_woocommerce', 'message' => __( 'WooCommerce is not active.', 'yespo-cdp' ) ), 400 );
	}

	yespo_refuse_when_idle( $action );
}

/**
 * Answer an AJAX action of the product sync with its status, or with the error of what it did.
 *
 * @param true|WP_Error $result Outcome of the action.
 */
function yespo_send_product_sync_status( $result = true ) {
	if ( is_wp_error( $result ) ) {
		$code = 'no_account' === $result->get_error_code() ? 409 : 500;

		wp_send_json_error( array( 'status' => $result->get_error_code(), 'message' => $result->get_error_message() ), $code );
	}

	wp_send_json_success( \Yespo\Integrations\Products\Yespo_Products_Pass::get_status() );
}

/***
 * Product sync: turn it on and start the pass over the catalog.
 */
function yespo_product_sync_enable_function() {
	yespo_check_product_sync_request( 'yespo_product_sync_enable' );
	yespo_send_product_sync_status( \Yespo\Integrations\Products\Yespo_Products_Pass::enable() );
}
add_action('wp_ajax_yespo_product_sync_enable', 'yespo_product_sync_enable_function');

/***
 * Product sync: turn it off.
 */
function yespo_product_sync_disable_function() {
	yespo_check_product_sync_request( 'yespo_product_sync_disable', false );
	yespo_send_product_sync_status( \Yespo\Integrations\Products\Yespo_Products_Pass::disable() );
}
add_action('wp_ajax_yespo_product_sync_disable', 'yespo_product_sync_disable_function');

/***
 * Product sync: try again after an error of the pass.
 */
function yespo_product_sync_retry_function() {
	yespo_check_product_sync_request( 'yespo_product_sync_retry' );
	yespo_send_product_sync_status( \Yespo\Integrations\Products\Yespo_Products_Pass::retry() );
}
add_action('wp_ajax_yespo_product_sync_retry', 'yespo_product_sync_retry_function');

/***
 * Product sync: the status and the counters.
 */
function yespo_product_sync_status_function() {
	yespo_check_product_sync_request( 'yespo_product_sync_status', false );
	yespo_send_product_sync_status();
}
add_action('wp_ajax_yespo_product_sync_status', 'yespo_product_sync_status_function');

/***
 * CRON
 */
/*** CHANGE PERIOD UPDATING CRON TASKS ***/
function yespo_establish_custom_cron_interval_function( $schedules ) {
	$schedules['every_minute'] = array(
		'interval' => 60,
		'display'  => esc_html__('Start every minute', 'yespo-cdp' ),
	);
	return $schedules;
}
add_filter( 'cron_schedules', 'yespo_establish_custom_cron_interval_function' );

/*** START CRON JOB ***/
function yespo_export_data_cron_function(){
	// Nothing is sent by an idle site or a site without a key; the hourly and daily tasks below only clean local data.
	if (!\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('export cron')) {
		return;
	}
	// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- the cron run keeps a time budget of its own
	set_time_limit(60);
	// The moment the time limit of this run ends at: the sends that follow stop before it (set_time_limit() counts from now).
	$limit_ends = microtime(true) + 60;
	// A site that has just got its orgId may find its account held by another site of the network: it is idle from now on.
	if ((new \Yespo\Integrations\Esputnik\Yespo_Account())->set_orgId() && !\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('export cron')) { //set orgId value
		\Yespo\Integrations\Esputnik\Yespo_Act_Deact_Export::drop_deactivation_time_if_taken();
		return;
	}
	\Yespo\Integrations\Esputnik\Yespo_Act_Deact_Export::catch_up(); //flag the changes made while the plugin was off, once the orgId is known
	\Yespo\Integrations\Esputnik\Yespo_Change_Flags::hand_over(); //send the due "change not sent" flags in bulk
	// While the data of the site is migrated after an update only the export waits; the runtime sends below go on.
	if (!\Yespo\Integrations\Esputnik\Yespo_Migration::is_pending()) {
		\Yespo\Integrations\Esputnik\Yespo_Export_Run::tick(); //the initial export: continue the run or start one
	}
	// Orders first (the common, time-sensitive send): the window ends at least 20 s before the end of the run, which is the time the
	// pending deletes that follow are given (they are rare and wait in the table until a run has time).
	(new \Yespo\Integrations\Esputnik\Yespo_Export_Orders())->schedule_export_orders($limit_ends);
	\Yespo\Integrations\Esputnik\Yespo_Pending_Deletes::send_in_cron($limit_ends); //deletions recorded for the account: contacts, orders, products
	(new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->check_exist_label_500();
	(new \Yespo\Integrations\Webpush\Yespo_Web_Push())->check_exist_label_500();
}
add_action('yespo_export_data_cron', 'yespo_export_data_cron_function');

function yespo_script_cron_event_function(){
	(new \Yespo\Integrations\Esputnik\Yespo_Export_Orders())->remove_old_json_log_entries();
	// The site address against the one the tracking domain and web push were registered for (gated: an idle site does nothing).
	\Yespo\Integrations\Webtracking\Yespo_Site_Url::watch();
}
add_action('yespo_script_cron_event', 'yespo_script_cron_event_function');

function yespo_remove_old_logs_function(){
	(new \Yespo\Integrations\Webtracking\Yespo_Logger())->remove_old_logs(); //ones per day
}
add_action('yespo_remove_old_logs', 'yespo_remove_old_logs_function');

/*** One batch of the migration of the order marks after an update (Action Scheduler) ***/
add_action( 'yespo_migration_batch', array( '\Yespo\Integrations\Esputnik\Yespo_Migration', 'run_batch' ) );

/*** Action Scheduler action: send the queued product changes of the site ***/
function yespo_products_process_queue_function() {
	\Yespo\Integrations\Products\Yespo_Products_Queue_Runner::run();
}
add_action( \Yespo\Integrations\Products\Yespo_Products_Queue::HOOK, 'yespo_products_process_queue_function' );

/*** Queued products without a waiting action (the site was idle, a run died) get one from the minute cron ***/
function yespo_products_queue_watch_function() {
	\Yespo\Integrations\Products\Yespo_Products_Queue::watch();
}
add_action( 'yespo_export_data_cron', 'yespo_products_queue_watch_function', 20 );

/*** The nightly pass over the catalog of the product sync of the current site ***/
function yespo_products_nightly_pass_function() {
	\Yespo\Integrations\Products\Yespo_Products_Night_Pass::start();
}
add_action( \Yespo\Integrations\Products\Yespo_Products_Night_Pass::HOOK, 'yespo_products_nightly_pass_function' );

/*** Changes of products, variations and their terms are put into the queue of the product sync ***/
\Yespo\Integrations\Products\Yespo_Product_Hooks::register();

/***
 * SITE DELETION (Multisite)
 */
/*** The tables of the plugin are dropped with the tables of the deleted site ***/
function yespo_drop_site_tables_function( $tables, $site_id ) {
	global $wpdb;

	foreach ( array_merge( \Yespo\Integrations\Esputnik\Yespo_Act_Deact_Export::TABLES, \Yespo\Integrations\Esputnik\Yespo_Act_Deact_Export::LEGACY_TABLES ) as $table ) {
		$tables[] = $wpdb->get_blog_prefix( (int) $site_id ) . $table;
	}

	return $tables;
}
add_filter( 'wpmu_drop_tables', 'yespo_drop_site_tables_function', 10, 2 );

/*** The marks, flags and closed notices of the deleted site are deleted from the shared user meta, and its Yespo account is released ***/
function yespo_delete_site_data_function( $old_site ) {
	global $wpdb;

	$blog_id = (int) $old_site->blog_id;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->usermeta} WHERE meta_key IN (%s, %s, %s)",
			\Yespo\Integrations\Esputnik\Yespo_Marks::get_contact_key( $blog_id ),
			\Yespo\Integrations\Esputnik\Yespo_Change_Flags::get_key( \Yespo\Integrations\Esputnik\Yespo_Send_Queue::TYPE_CONTACT, $blog_id ),
			yespo_get_product_sync_notice_meta_key( $blog_id )
		)
	);

	if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
		wp_cache_flush_group( 'user_meta' );
	}

	\Yespo\Integrations\Esputnik\Yespo_Account_Registry::release_rows( $blog_id, (int) $old_site->network_id );
}
add_action( 'wp_delete_site', 'yespo_delete_site_data_function' );

/***
 * JAVASCRIPT ADMIN LOCALIZATION
 */
function yespo_enqueue_scripts_localization( $hook_suffix = '' ) {
	// The script runs the page of the plugin only: on any other admin page it would ask Yespo about the key.
	if ( 'toplevel_page_yespo-cdp' !== $hook_suffix ) {
		return;
	}

	if (!wp_script_is(YESPO_TEXTDOMAIN . '-settings-admin', 'enqueued')) {
		wp_enqueue_script( YESPO_TEXTDOMAIN . '-settings-admin', plugins_url( 'assets/build/plugin-admin.js', YESPO_PLUGIN_ABSOLUTE ), array(), (string) filemtime( YESPO_PLUGIN_ROOT . 'assets/build/plugin-admin.js' ), true );
	}

	return \Yespo\Integrations\Esputnik\Yespo_Localization::localize_template();
}
add_action( 'admin_enqueue_scripts', 'yespo_enqueue_scripts_localization' );


/**
 * WEB TRACKING
 **/
//add tracking code and send tracking data to yespo
function yespo_add_tracking_codes() {
	if (!\Yespo\Integrations\Esputnik\Yespo_Site_State::can_send()) {
		return;
	}
	$script = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->get_script_from_options();
	if ( $script ) {
		$script_content = (string) $script;
		$inner = preg_replace( '/<script[^>]*>(.*?)<\/script>/is', '$1', $script_content );
		wp_register_script( 'yespo-tracking', '', [], YESPO_VERSION, [ 'in_footer' => true ] );
		wp_enqueue_script( 'yespo-tracking' );
		wp_add_inline_script( 'yespo-tracking', $inner );
		do_action( 'yespo_after_scripts' );
	}
}
add_action('wp_footer', 'yespo_add_tracking_codes');

//generate code for sending to yespo
function yespo_enqueue_tracking_scripts() {
	if (!wp_script_is(YESPO_TEXTDOMAIN . '-plugin-script', 'enqueued')) {
		wp_enqueue_script( YESPO_TEXTDOMAIN . '-plugin-script', plugins_url( 'assets/build/plugin-public.js', YESPO_PLUGIN_ABSOLUTE ), array(), (string) filemtime( YESPO_PLUGIN_ROOT . 'assets/build/plugin-public.js' ), true );
	}

	(new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Aggregator())->localize_scripts();
}
add_action('yespo_after_scripts', 'yespo_enqueue_tracking_scripts');


// get cart data due ajax request
function yespo_get_cart_contents_function(){
	if (!\Yespo\Integrations\Esputnik\Yespo_Site_State::can_send()) {
		wp_send_json_error(0);
	}
	if ( ! isset( $_POST['yespo_get_cart_nonce_name'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_POST['yespo_get_cart_nonce_name'])), 'yespo_get_cart_content_nonce' ) ) {
		return;
	}

	if(isset($_POST['action']) && sanitize_text_field(wp_unslash($_POST['action'])) === 'yespo_get_cart_contents' ) {
		$cart = (new Yespo\Integrations\Webtracking\Yespo_Cart_Event())->get_data();
		if ($cart) {
			wp_send_json_success(['cart' => $cart]);
		} else wp_send_json_error(0);
	}
}
add_action('wp_ajax_yespo_get_cart_contents', 'yespo_get_cart_contents_function');
add_action('wp_ajax_nopriv_yespo_get_cart_contents', 'yespo_get_cart_contents_function');

// UPDATE ORDER LAST MODIFIED TIME
add_action('woocommerce_update_order', function($order_id) {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return false;
	}
	// An idle site sends nothing: the order is flagged and sent when the site can send again.
	if ( is_numeric( $order_id ) && $order_id > 0 ) {
		\Yespo\Integrations\Esputnik\Yespo_Site_State::gate( 'order update', array( 'type' => \Yespo\Integrations\Esputnik\Yespo_Send_Queue::TYPE_ORDER, 'id' => (int) $order_id ) );
	}
	// The modification date in the posts table is kept only while posts are the authoritative order storage; the orders
	// table keeps its own date.
	$orders_table_in_use = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	if ( ! $orders_table_in_use ) {
		if ( ! is_numeric( $order_id ) || $order_id <= 0 ) {
			return false;
		}
		(new Yespo\Integrations\Esputnik\Yespo_Order())->update_last_modified_time($order_id);
	}
});


/**** BACKEND TRACKING CODE ****/

//cart events
function yespo_add_to_cart_event_function($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data) {
	if (!class_exists('WooCommerce') || !\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('add to cart event')) return;
	(new Yespo\Integrations\Webtracking\Yespo_Cart_Event())->add_to_cart_event();
}
add_action('woocommerce_add_to_cart', 'yespo_add_to_cart_event_function', 10, 6);

function yespo_update_cart_event_function($cart_item_key, $quantity, $old_quantity, $cart ) {
	if (!class_exists('WooCommerce') || !\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('update cart event')) return;
	(new Yespo\Integrations\Webtracking\Yespo_Cart_Event())->after_cart_item_quantity_update();
}
add_action('woocommerce_after_cart_item_quantity_update', 'yespo_update_cart_event_function', 10, 4);

function yespo_remove_cart_items_event_function($cart_item_key, $quantity ) {
	if (!class_exists('WooCommerce') || !\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('remove from cart event')) return;
	(new Yespo\Integrations\Webtracking\Yespo_Cart_Event())->cart_item_removed();
}
add_action('woocommerce_cart_item_removed', 'yespo_remove_cart_items_event_function', 10, 2);

//purchased items
function yespo_send_purchased_data_function($order_id) {
	if (!class_exists('WooCommerce') || !\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('purchase event')) return;
	(new Yespo\Integrations\Webtracking\Yespo_Purchased_Event())->send_order_to_yespo($order_id);
}
add_action('woocommerce_thankyou', 'yespo_send_purchased_data_function', 10, 1);


/**
 * WEB PUSH
 **/
function yespo_add_webpush_codes() {
	if (!\Yespo\Integrations\Esputnik\Yespo_Site_State::can_send()) {
		return;
	}
	$script = (new Yespo\Integrations\Webpush\Yespo_Web_Push())->get_script_from_options();
	if ( $script ) {
		$script_content = (string) $script;
		$inner = preg_replace( '/<script[^>]*>(.*?)<\/script>/is', '$1', $script_content );
		wp_register_script( 'yespo-webpush', '', [], YESPO_VERSION, false );
		wp_enqueue_script( 'yespo-webpush' );
		wp_add_inline_script( 'yespo-webpush', $inner );
	}
}
add_action( 'wp_enqueue_scripts', 'yespo_add_webpush_codes' );



/*** Change configuration status ***/
function yespo_change_configuration_status() {

	if (
		! isset($_POST['yespo_set_configuring_webtracking_script_name']) ||
		! wp_verify_nonce(
			sanitize_text_field(
				wp_unslash($_POST['yespo_set_configuring_webtracking_script_name'])
			),
			'yespo_set_configuring_webtracking_script_action'
		)
	) {
		wp_send_json_error([
			'message' => 'Invalid nonce'
		]);
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => 'Forbidden' ], 403 );
	}

	$script_configuration = new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script_Configuration();

	if($script_configuration->toggle_app_inbox()) {
		wp_send_json_success([
			'message' => true,
			'status' => $script_configuration->get_app_inbox_status()
		]);
	} else {
		wp_send_json_error([
			'message' => false
		]);
	}
}
add_action('wp_ajax_change_configuration_status', 'yespo_change_configuration_status');


function yespo_get_app_inbox_auth_token_function() {
	if (!\Yespo\Integrations\Esputnik\Yespo_Site_State::can_send()) {
		wp_send_json(['success' => false, 'token' => '']);
	}
	if (
		! isset($_POST['yespo_get_app_inbox_auth_token_nonce']) ||
		! wp_verify_nonce(
			sanitize_text_field(wp_unslash($_POST['yespo_get_app_inbox_auth_token_nonce'])),
			'yespo_get_app_inbox_auth_token_action'
		)
	) {
		wp_send_json(['success' => false, 'token' => '', 'error' => 'Invalid nonce']);
	}

	if ( ! is_user_logged_in() ) {
		wp_send_json(['success' => false, 'token' => '']);
	}

	$token = (new \Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script_Configuration())->get_auth_token();

	wp_send_json(['success' => true, 'token' => $token]);
}
add_action('wp_ajax_yespo_get_app_inbox_auth_token_action', 'yespo_get_app_inbox_auth_token_function');
add_action('wp_ajax_nopriv_yespo_get_app_inbox_auth_token_action', 'yespo_get_app_inbox_auth_token_function');



/**
 * Change keys of "yespo_options" without writing back what an earlier read of a long request held: the options are read
 * again from the database (not from the cache of the request), only the given keys are changed and the new value replaces
 * the one that was read only if nobody wrote in between. Nothing is written
 * when the site has no key, or, with $started_with_key, when the stored key is not the one the caller started with (a key
 * was saved meanwhile, so what the caller has is meant for the old account).
 *
 * @param array       $set              Key => new value.
 * @param string[]    $remove           Keys to delete.
 * @param string|null $started_with_key API key the caller read its data with, null to skip the check.
 * @return bool True when the option was written.
 */
function yespo_change_options( $set, $remove = array(), $started_with_key = null ) {
	global $wpdb;

	// The stored value is read from the table, not from the cache of the request, and replaced only while it is still the
	// value that was read (compare-and-set): a write of another request in between makes the update change nothing and the
	// change is made again on the new value, once.
	for ( $attempt = 0; $attempt < 2; $attempt++ ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$raw     = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'yespo_options' ) );
		$options = null === $raw ? false : maybe_unserialize( $raw );

		if ( ! is_array( $options ) || empty( $options['yespo_api_key'] ) ) {
			return false;
		}

		if ( null !== $started_with_key && (string) $options['yespo_api_key'] !== (string) $started_with_key ) {
			return false;
		}

		$changed = $options;

		foreach ( $set as $key => $value ) {
			$changed[ $key ] = $value;
		}

		foreach ( $remove as $key ) {
			unset( $changed[ $key ] );
		}

		if ( $changed === $options ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", maybe_serialize( $changed ), 'yespo_options', $raw ) );

		// The cached copies of the option are dropped: they hold the old value.
		wp_cache_delete( 'yespo_options', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		if ( $written > 0 ) {
			return true;
		}
	}

	return false;
}

/**
 * Set one key of "yespo_options" (see yespo_change_options()).
 *
 * @param string      $key              Key.
 * @param mixed       $value            Value.
 * @param string|null $started_with_key API key the caller started with, null to skip the check.
 * @return bool True when the option was written.
 */
function yespo_update_options_key( $key, $value, $started_with_key = null ) {
	return yespo_change_options( array( $key => $value ), array(), $started_with_key );
}

/**
 * Delete keys of "yespo_options" (see yespo_change_options()).
 *
 * @param string|string[] $keys             Key or keys.
 * @param string|null     $started_with_key API key the caller started with, null to skip the check.
 * @return bool True when the option was written.
 */
function yespo_remove_options_keys( $keys, $started_with_key = null ) {
	return yespo_change_options( array(), (array) $keys, $started_with_key );
}
