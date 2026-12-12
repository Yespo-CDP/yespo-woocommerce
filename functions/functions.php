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

	wp_send_json_error( array( 'reason' => \Yespo\Integrations\Esputnik\Yespo_Site_State::get_idle_reason() ) );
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
 * show error api key notice
 */
function yespo_error_api_key_admin_notice_function() {
	// An idle site or a site without a key makes no Yespo call on admin pages.
	if ( ! \Yespo\Integrations\Esputnik\Yespo_Site_State::can_send() ) {
		return;
	}

	if ( get_option( 'yespo_options' ) !== false ) {
		$options = get_option('yespo_options', array());
		if (isset($options['yespo_api_key'])) $yespo_api_key = sanitize_text_field($options['yespo_api_key']);
		else $yespo_api_key = '';
	}
	if(!empty($yespo_api_key)){
		$result = json_decode( (new \Yespo\Integrations\Esputnik\Yespo_Account())->send_keys($yespo_api_key));
		(new \Yespo\Integrations\Esputnik\Yespo_Account())->add_entry_auth_log($yespo_api_key, $result);
	}
	if (isset($result) && strpos($result->code, 'Connection refused') !== false) $result->code = 0;
	if(!empty($yespo_api_key) && $result->code === 401){
		?>
		<div class="notice notice-error is-dismissible">
			<p><?php echo esc_html__("Invalid API key. Please delete the plugin and start the configuration from scratch using a valid API key. No data will be lost.", 'yespo-cdp'); ?></p>
		</div>
		<?php
	}
	if(isset($result) && $result->code === 0){
		?>
		<div class="notice notice-error is-dismissible">
			<p><?php echo esc_html__('Outgoing activity on the server is blocked. Please contact your provider to resolve this issue. Data synchronization will automatically be resumed without any data loss once the issue is resolved.', 'yespo-cdp')?></p>
		</div>
		<?php
	}
}
add_action( 'admin_notices', 'yespo_error_api_key_admin_notice_function' );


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

		// The account of the site is held by another site of the network: the form with the reason, no call to Yespo. The
		// registry is read directly because a stored "unauthorized" state is reported first by the state of the site.
		if ( is_multisite() && \Yespo\Integrations\Esputnik\Yespo_Account_Registry::is_taken_by_other() ) {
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
		if ($can_send && !\Yespo\Integrations\Esputnik\Yespo_Migration::is_pending()) (new \Yespo\Integrations\Esputnik\Yespo_Export_Orders())->start_unexported_orders_because_errors(); // the export waits while the site is migrated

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
		$display_wepush_form = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->get_form_500();
		$webpush_label_400 = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->get_label_400();
		$webpush_label_500 = (new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->get_label_500();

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

		wp_send_json_success(['auth' => 'success', 'tracker' => $is_webtracking, 'webpush' => $is_webpush]);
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
				'message' => wp_kses_post('<div class="errorAPiKey"><p>' . __("Invalid API key", 'yespo-cdp') . '</p></div>'),
				'total' => esc_html__("Completed unsuccessfully!", 'yespo-cdp'),
			));
		}

		$account = is_array($result['body']) ? $result['body'] : array();
		$organisationName = (isset($account['organisationName']) && is_scalar($account['organisationName'])) ? sanitize_text_field((string) $account['organisationName']) : '';
		// An answer without an orgId stores none: the export cron asks again until it gets one.
		$orgId = (isset($account['orgId']) && is_scalar($account['orgId'])) ? sanitize_text_field((string) $account['orgId']) : '';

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
			));
		}

		// Another account: its marks are not valid here, the runs of the old one are closed and its registry row is released.
		// An answer without an orgId changes none of this: the site does not know its new account yet, so nothing is released
		// or closed; the export cron saves the orgId later and registers the site then. The tracking script and web push are
		// set up below in any case (they need the key only and nothing else sets them up later).
		if ($orgId !== '' && $old_orgId !== $orgId) {
			if ($old_orgId !== '') \Yespo\Integrations\Esputnik\Yespo_Account_Registry::release_account($old_orgId, get_current_blog_id());
			\Yespo\Integrations\Esputnik\Yespo_Account::reset_run_state();
		}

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
		if($get_push_response && ($get_push_response === 400 || $get_push_response === 404) && !$is_webpush){
			$is_webpush = false;
			(new Yespo\Integrations\Webpush\Yespo_Web_Push())->add_label_400();
		}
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
			'webpush' => $is_webpush //webpush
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
	return __( 'This Yespo account is already connected to another site of the network.', 'yespo-cdp' );
}

function yespo_get_security_check_message() {
	return __( 'The security check failed. Reload the page and try again.', 'yespo-cdp' );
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
				if(($get_push_response === 400 || $get_push_response === 404) && !$is_webpush) $webpush400 = true;

				if ($is_webpush) {
					$response_data = array(
						'status' => 'success',
						'message' => wp_kses_post('<div class="notice notice-success is-dismissible"><p>' . __("Web script installed successfully", 'yespo-cdp') . '</p></div>'),
						'webpush' => $is_webpush
					);


				} else {
					$response_data = array(
						'status' => 'error',
						'message' => wp_kses_post('<div class="errorAPiKey"><p>' . __("Problem with installation web tracking script", 'yespo-cdp') . '</p></div>'),
						'total' => esc_html__("Completed unsuccessfully!", 'yespo-cdp'),
						'webpush400' => $webpush400,
						'webpush500' => $webpush500,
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
			'webpush' => $get_webpush_500 //webpush
		);

		wp_send_json($response_data);
		exit;

	}
	wp_die();
}
add_action('wp_ajax_yespo_get_current_status_500', 'yespo_get_current_status_500_function');

/** update user profile on Yespo service **/
function yespo_update_user_profile_function($user_id, $old_user_data) {
	if (isset($_POST['wc-ajax']) && sanitize_text_field(wp_unslash($_POST['wc-ajax'])) === 'checkout') {
		return;
	}

	if (isset($_POST['action']) && sanitize_text_field(wp_unslash($_POST['action'])) === 'wp-privacy-erase-personal-data') {
		return;
	}

	// An idle site sends nothing: the customer is flagged and sent when the site can send again.
	if (!\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('profile update', array('type' => \Yespo\Integrations\Esputnik\Yespo_Send_Queue::TYPE_CONTACT, 'id' => $user_id))) {
		return;
	}

	if (isset($_POST['woocommerce-edit-address-nonce'])) {
		if (!check_admin_referer('woocommerce-edit-address', 'woocommerce-edit-address-nonce')) {
			return;
		}
		if (!empty($user_id)) {
			$user = get_user_by('id', $user_id);
			$request = [
				'first_name'        => isset($_POST['first_name']) ? sanitize_text_field(wp_unslash($_POST['first_name'])) : '',
				'last_name'         => isset($_POST['last_name']) ? sanitize_text_field(wp_unslash($_POST['last_name'])) : '',
				'email'             => isset($_POST['email']) && is_email(wp_unslash($_POST['email'])) ? sanitize_email(wp_unslash($_POST['email'])) : '',
				'billing_address_1' => isset($_POST['billing_address_1']) ? sanitize_text_field(wp_unslash($_POST['billing_address_1'])) : '',
				'billing_address_2' => isset($_POST['billing_address_2']) ? sanitize_text_field(wp_unslash($_POST['billing_address_2'])) : '',
				'billing_city'      => isset($_POST['billing_city']) ? sanitize_text_field(wp_unslash($_POST['billing_city'])) : '',
				'billing_postcode'  => isset($_POST['billing_postcode']) ? sanitize_text_field(wp_unslash($_POST['billing_postcode'])) : '',
				'billing_country'   => isset($_POST['billing_country']) ? sanitize_text_field(wp_unslash($_POST['billing_country'])) : '',
				'billing_state'     => isset($_POST['billing_state']) ? sanitize_text_field(wp_unslash($_POST['billing_state'])) : '',
				'billing_phone'     => isset($_POST['billing_phone']) ? sanitize_text_field(wp_unslash($_POST['billing_phone'])) : ''
			];

			return (new \Yespo\Integrations\Esputnik\Yespo_Contact())->update_woo_profile_yespo($request, $user);
		}
	} else {
		if (!empty($user_id)) {
			$user = get_user_by('id', $user_id);

			if (empty($user->billing_phone) && empty($user->shipping_phone)) {
				(new \Yespo\Integrations\Esputnik\Yespo_Contact())->remove_user_phone_on_yespo(sanitize_email($user->data->user_email));
			}

			if (isset($user->data->user_email)) {
				return (new \Yespo\Integrations\Esputnik\Yespo_Contact())->update_on_yespo($user);
			}
		}
	}
}

add_action('profile_update', 'yespo_update_user_profile_function', 10, 2);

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
/*** Get total users number ***/
function yespo_get_all_users_total_function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}
	$users = (new Yespo\Integrations\Esputnik\Yespo_Export_Users)->get_users_total_count();
	if($users > 0) wp_send_json(intval($users));
	else wp_send_json( 0 );
	wp_die();
}
add_action('wp_ajax_get_users_total', 'yespo_get_all_users_total_function');

/*** Get total users number for export ***/
function yespo_get_all_users_total_export_function() {

	if ( ! isset( $_GET['yespo_get_users_total_export_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_get_users_total_export_nonce'])), 'yespo_get_users_total_export' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	$user = new Yespo\Integrations\Esputnik\Yespo_Export_Users();
	$users = $user->get_users_export_count();
	if($users > 0){
		$percent = floor( ( Yespo\Integrations\Esputnik\Yespo_Export_Service::get_exported_number() / Yespo\Integrations\Esputnik\Yespo_Export_Service::get_export_total() ) * 100 );
		$status = $user->check_user_for_stopped();

		wp_send_json([
			'percent' => intval( $percent ),
			'export' => intval( $users ),
			'status' => $status
		]);
	} else wp_send_json(['export' => 0]);

	wp_die();

}
add_action('wp_ajax_yespo_get_users_total_export', 'yespo_get_all_users_total_export_function');

/*** Export users to Yespo ***/
function yespo_export_user_data_to_esputnik_function(){
	if ( ! isset( $_POST['yespo_start_export_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_POST['yespo_start_export_nonce'])), 'yespo_export_user_data_to_esputnik' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	yespo_refuse_when_migrating('start users export');
	yespo_refuse_when_idle('start users export');

	if(isset($_POST['action']) && sanitize_text_field(wp_unslash($_POST['action'])) === 'yespo_export_user_data_to_esputnik' ) {
		$service = sanitize_key( wp_unslash( $_POST['service'] ?? '' ) );
		if( $service !== '' ){
			$response = (new Yespo\Integrations\Esputnik\Yespo_Export_Users)->add_users_export_task();
			wp_send_json($response);
		}
	}
	wp_die();
}
add_action('wp_ajax_yespo_export_user_data_to_esputnik', 'yespo_export_user_data_to_esputnik_function');

/*** Get process status of exporting users to Yespo ***/
function yespo_get_process_export_users_function(){
	if ( ! isset( $_GET['yespo_get_process_export_users_data_to_esputnik_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_get_process_export_users_data_to_esputnik_nonce'])), 'yespo_get_process_export_users_data_to_esputnik' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	if(isset($_GET['action']) && sanitize_text_field(wp_unslash($_GET['action'])) === 'yespo_get_process_export_users_data_to_esputnik' ) {
		$response = (new Yespo\Integrations\Esputnik\Yespo_Export_Users())->get_process_users_exported();
		if( !empty($response)) {
			wp_send_json(['total' => Yespo\Integrations\Esputnik\Yespo_Export_Service::get_export_total(), 'exported' => Yespo\Integrations\Esputnik\Yespo_Export_Service::get_exported_number(), 'percent' => floor(($response->exported / $response->total) * 100), 'status' => $response->status, 'code' => $response->code]);
		} else wp_send_json(0);
	}
	wp_die();
}
add_action('wp_ajax_yespo_get_process_export_users_data_to_esputnik', 'yespo_get_process_export_users_function');

/** remove woocommerce user **/
function yespo_delete_woocommerce_user_function( $user_id ) {
	$user = get_userdata($user_id);
	if($user && $user->user_email){
		(new Yespo\Integrations\Esputnik\Yespo_Contact())->add_entry_removed_user($user->user_email);
	}
	if (!\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('delete user')) {
		return;
	}
	(new Yespo\Integrations\Esputnik\Yespo_Contact())->delete_from_yespo($user_id, true);
}
add_action( 'delete_user', 'yespo_delete_woocommerce_user_function');

/*** Remove personal data from Yespo after erase personal data ***/
function yespo_clean_user_data_after_data_erased_function( $erased ){
	if ( ! \Yespo\Integrations\Esputnik\Yespo_Site_State::gate( 'personal data erased' ) ) {
		return;
	}
	if ( is_numeric( $erased ) && $erased > 0 ){
		$order = get_post( $erased );
		if ( $order && $order instanceof WP_Post ){
			if (filter_var($order->post_title, FILTER_VALIDATE_EMAIL)){
				$email = $order->post_title;
				if($email) $user = get_user_by('email', $email);
			}
			else {
				$user = get_user_by( 'login', $order->post_title );
				if($user) $email = $user->user_email;
			}

			if($user && $user->ID){
				(new \Yespo\Integrations\Esputnik\Yespo_Logging_Data())->create(
					$user->ID,
					'delete');
			}

		}
	}
}
add_action( 'wp_privacy_personal_data_erased', 'yespo_clean_user_data_after_data_erased_function', 10, 1 );


/***
 * EXPORT ORDERS
 */
/*** Get total orders number ***/
function yespo_get_all_orders_total_function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}
	$orders = (new Yespo\Integrations\Esputnik\Yespo_Export_Orders)->get_total_orders();
	if($orders > 0) wp_send_json($orders);
	else wp_send_json(0);
	wp_die();
}
add_action('wp_ajax_get_orders_total', 'yespo_get_all_orders_total_function');

/*** Get total orders number for export ***/
function yespo_get_all_orders_total_export_function() {
	if ( ! isset( $_GET['yespo_get_orders_total_export_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_get_orders_total_export_nonce'])), 'yespo_get_orders_total_export' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	$order = new Yespo\Integrations\Esputnik\Yespo_Export_Orders();
	$orders = $order->get_export_orders_count();
	if ( $orders > 0 ) {
		$percent = floor( ( Yespo\Integrations\Esputnik\Yespo_Export_Service::get_exported_number() / Yespo\Integrations\Esputnik\Yespo_Export_Service::get_export_total() ) * 100 );
		$status = $order->check_orders_for_stopped();
		wp_send_json([
			'percent' => $percent,
			'export' => $orders,
			'status' => $status
		]);
	} else wp_send_json(['export' => 0]);
	wp_die();

}
add_action('wp_ajax_yespo_get_orders_total_export', 'yespo_get_all_orders_total_export_function');

/*** Export orders to Yespo ***/
function yespo_export_order_data_function(){

	if ( ! isset( $_POST['yespo_start_export_orders_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_POST['yespo_start_export_orders_nonce'])), 'yespo_export_order_data_to_esputnik' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	yespo_refuse_when_migrating('start orders export');
	yespo_refuse_when_idle('start orders export');

	if(isset($_POST['action']) && sanitize_text_field(wp_unslash($_POST['action'])) === 'yespo_export_order_data_to_esputnik' ) {
		$service = sanitize_key( wp_unslash( $_POST['service'] ?? '' ) );
		if( $service !== '' ){
			$response = (new Yespo\Integrations\Esputnik\Yespo_Export_Orders)->add_orders_export_task();
			wp_send_json($response);
		}
	}
	wp_die();
}
add_action('wp_ajax_yespo_export_order_data_to_esputnik', 'yespo_export_order_data_function');

/*** Get process status of exporting orders to Yespo ***/
function yespo_get_process_export_orders_data_function(){
	if ( ! isset( $_GET['yespo_get_process_export_orders_data_to_esputnik_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_GET['yespo_get_process_export_orders_data_to_esputnik_nonce'])), 'yespo_get_process_export_orders_data_to_esputnik' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Forbidden', 403 );
		wp_die();
	}

	if(isset($_GET['action']) && sanitize_text_field(wp_unslash($_GET['action'])) === 'yespo_get_process_export_orders_data_to_esputnik' ) {
		$response = (new Yespo\Integrations\Esputnik\Yespo_Export_Orders())->get_process_orders_exported();
		if( !empty($response)) {
			wp_send_json( [
				'total' => Yespo\Integrations\Esputnik\Yespo_Export_Service::get_export_total(),
				'exported' => Yespo\Integrations\Esputnik\Yespo_Export_Service::get_exported_number(),
				'percent' => floor( ( $response->exported / $response->total ) * 100 ),
				'status' => $response->status,
				'code' => $response->code,
			] );
		} else wp_send_json(0);
	}
	wp_die();
}
add_action('wp_ajax_yespo_get_process_export_orders_data_to_esputnik', 'yespo_get_process_export_orders_data_function');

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
		$exported = Yespo\Integrations\Esputnik\Yespo_Export_Service::get_exported_number();
		$total = Yespo\Integrations\Esputnik\Yespo_Export_Service::get_export_total();
		$users = (new Yespo\Integrations\Esputnik\Yespo_Export_Users())->stop_export_users();
		$orders = (new Yespo\Integrations\Esputnik\Yespo_Export_Orders())->stop_export_orders();
		if($exported !== $total) {
			wp_send_json( floor( ( $exported / $total ) * 100 ) );
		} else wp_send_json(0);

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
		$exported = Yespo\Integrations\Esputnik\Yespo_Export_Service::get_exported_number();
		$total = Yespo\Integrations\Esputnik\Yespo_Export_Service::get_export_total();
		$users = (new Yespo\Integrations\Esputnik\Yespo_Export_Users())->resume_export_users();
		$orders = (new Yespo\Integrations\Esputnik\Yespo_Export_Orders())->resume_export_orders();
		if($exported !== $total) {
			wp_send_json( floor( ( $exported / $total ) * 100 ) );
		} else wp_send_json(0);
	}
	wp_die();
}
add_action('wp_ajax_yespo_resume_export_data', 'yespo_resume_export_function');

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
	set_time_limit(60);
	// A site that has just got its orgId may find its account held by another site of the network: it is idle from now on.
	if ((new \Yespo\Integrations\Esputnik\Yespo_Account())->set_orgId() && !\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('export cron')) { //set orgId value
		\Yespo\Integrations\Esputnik\Yespo_Act_Deact_Export::drop_deactivation_time_if_taken();
		return;
	}
	\Yespo\Integrations\Esputnik\Yespo_Act_Deact_Export::catch_up(); //flag the changes made while the plugin was off, once the orgId is known
	\Yespo\Integrations\Esputnik\Yespo_Change_Flags::hand_over(); //send the due "change not sent" flags in bulk
	// While the data of the site is migrated after an update only the export waits; the runtime sends below go on.
	if (!\Yespo\Integrations\Esputnik\Yespo_Migration::is_pending()) {
		(new \Yespo\Integrations\Esputnik\Yespo_Export_Orders())->start_unexported_orders_because_errors();
		(new \Yespo\Integrations\Esputnik\Yespo_Export_Users())->start_active_bulk_export_users();
		(new \Yespo\Integrations\Esputnik\Yespo_Export_Orders())->start_bulk_export_orders();
	}
	(new \Yespo\Integrations\Esputnik\Yespo_Export_Orders())->schedule_export_orders();
	(new \Yespo\Integrations\Esputnik\Yespo_Contact())->remove_user_after_erase();
	//(new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->check_script_code_cron();
	(new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->check_exist_label_500();
	(new \Yespo\Integrations\Webpush\Yespo_Web_Push())->check_exist_label_500();
}
add_action('yespo_export_data_cron', 'yespo_export_data_cron_function');

function yespo_script_cron_event_function(){
	//(new Yespo\Integrations\Webtracking\Yespo_Web_Tracking_Script())->check_script_code_cron();
	(new \Yespo\Integrations\Esputnik\Yespo_Export_Orders())->remove_old_json_log_entries();
}
add_action('yespo_script_cron_event', 'yespo_script_cron_event_function');

function yespo_remove_old_logs_function(){
	(new \Yespo\Integrations\Webtracking\Yespo_Logger())->remove_old_logs(); //ones per day
}
add_action('yespo_remove_old_logs', 'yespo_remove_old_logs_function');

/*** One batch of the migration of the order marks after an update (Action Scheduler) ***/
add_action( 'yespo_migration_batch', array( '\Yespo\Integrations\Esputnik\Yespo_Migration', 'run_batch' ) );

/***
 * SITE DELETION (Multisite)
 */
/*** The tables of the plugin are dropped with the tables of the deleted site ***/
function yespo_drop_site_tables_function( $tables, $site_id ) {
	global $wpdb;

	foreach ( \Yespo\Integrations\Esputnik\Yespo_Act_Deact_Export::TABLES as $table ) {
		$tables[] = $wpdb->get_blog_prefix( (int) $site_id ) . $table;
	}

	return $tables;
}
add_filter( 'wpmu_drop_tables', 'yespo_drop_site_tables_function', 10, 2 );

/*** The marks and flags of the deleted site are deleted from the shared user meta, and its Yespo account is released ***/
function yespo_delete_site_data_function( $old_site ) {
	global $wpdb;

	$blog_id = (int) $old_site->blog_id;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->usermeta} WHERE meta_key IN (%s, %s)",
			\Yespo\Integrations\Esputnik\Yespo_Marks::get_contact_key( $blog_id ),
			\Yespo\Integrations\Esputnik\Yespo_Change_Flags::get_key( \Yespo\Integrations\Esputnik\Yespo_Send_Queue::TYPE_CONTACT, $blog_id )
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
function yespo_enqueue_scripts_localization() {
	if (!wp_script_is(YESPO_TEXTDOMAIN . '-settings-admin', 'enqueued')) {
		wp_enqueue_script( YESPO_TEXTDOMAIN . '-settings-admin', plugins_url( 'assets/build/plugin-admin.js', YESPO_PLUGIN_ABSOLUTE ), array(), '1.0', true );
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
		wp_enqueue_script( YESPO_TEXTDOMAIN . '-plugin-script', plugins_url( 'assets/build/plugin-public.js', YESPO_PLUGIN_ABSOLUTE ), array(), '1.0', true );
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
// Getting and saving webid from frontend
function yespo_save_webid_to_session() {
	if (!\Yespo\Integrations\Esputnik\Yespo_Site_State::can_send()) {
		wp_send_json_error(array());
	}
	if ( ! isset( $_POST['yespo_tenant_webid_nonce_name'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash ($_POST['yespo_tenant_webid_nonce_name'])), 'yespo_send_tenant_webid' ) ) {
		return;
	}

	if (session_status() == PHP_SESSION_NONE) {
		session_start();
	}

	$response = [];

	foreach (['webId', 'orgId'] as $key) {

		$userIP = (new \Yespo\Integrations\Webtracking\Yespo_Logger())->get_user_IP();

		if (isset($_POST[$key])) {
			$value = trim(sanitize_text_field(wp_unslash($_POST[$key])), " \t\n\r\0\x0B");

			if ($value !== '' && $value !== 'null' && $value !== 'undefined') {
				if (!isset($_SESSION[$key])) {
					$_SESSION[$key] = $value;
					$response[$key] = [
						'message' => "$key saved in session",
						'saved'   => true,
					];

					//if ($key === 'webId') (new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('sc', $value . ' user-agent: ' . $_POST['userAgent'] . ' esState: ' . $_POST['esState'], 'successfully saved in session ' .  $userIP);
				} else {
					//if ($key === 'webId') (new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('sc', $value . ' user-agent: ' . $_POST['userAgent'] . ' esState: ' . $_POST['esState'], 'sc is already in session ' .  $userIP);
					$response[$key] = [
						'message' => "$key already set in session, not overwritten",
						'saved'   => true,
					];
				}
			} else {
				//if ($key === 'webId') (new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('sc', $value . ' user-agent: ' . $_POST['userAgent'] . ' esState: ' . $_POST['esState'], 'sc is empty, null or underfined ' .  $userIP);
				$response[$key] = [
					'message' => "$key ignored due to invalid value",
					'saved'   => false,
				];
			}
		} else {
			//if ($key === 'webId') (new \Yespo\Integrations\Webtracking\Yespo_Logger())->write_to_file('sc', $value . ' user-agent: ' . $_POST['userAgent'] . ' esState: ' . $_POST['esState'], 'sc is not transfered ' .  $userIP);
			$response[$key] = [
				'message' => "$key not transferred",
				'saved'   => false,
			];
		}
	}

	wp_send_json((isset($_SESSION['webId']) || isset($_SESSION['orgId'])) ? wp_send_json_success($response) : wp_send_json_error($response));
}
add_action('wp_ajax_save_webid', 'yespo_save_webid_to_session');
add_action('wp_ajax_nopriv_save_webid', 'yespo_save_webid_to_session');

// user events
function yespo_handle_user_event_function($user_id_or_login, $user = null) {
	if (!\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('login event')) {
		return;
	}
	(new Yespo\Integrations\Webtracking\Yespo_User_Event())->handle_user_event($user_id_or_login, $user);
}
add_action('wp_login', 'yespo_handle_user_event_function', 10, 2); // user authorization

function yespo_update_user_event_function($user_id_or_login, $user = null) {

	if (!\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('profile update event')) {
		return;
	}

	if (get_transient('yespo_user_event_triggered')) return;

	set_transient('yespo_user_event_triggered', true, 3);

	if (is_numeric($user_id_or_login)) {
		$user_data = get_userdata($user_id_or_login);
		if ($user_data) {
			$user_login = $user_data->user_login;
		} else return;
	} else $user_login = $user_id_or_login;

	(new Yespo\Integrations\Webtracking\Yespo_User_Event())->handle_user_event($user_login, $user);
}
add_action('profile_update', 'yespo_update_user_event_function', 10, 2); // user update profile

//cart events
function yespo_add_to_cart_event_function($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data) {
	if (!class_exists('WooCommerce') || !\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('add to cart event')) return;
	if (get_transient('yespo_add_to_cart_event_triggered')) return;
	set_transient('yespo_add_to_cart_event_triggered', true, 3);
	(new Yespo\Integrations\Webtracking\Yespo_Cart_Event())->add_to_cart_event();
}
add_action('woocommerce_add_to_cart', 'yespo_add_to_cart_event_function', 10, 6);

function yespo_update_cart_event_function($cart_item_key, $quantity, $old_quantity, $cart ) {
	if (!class_exists('WooCommerce') || !\Yespo\Integrations\Esputnik\Yespo_Site_State::gate('update cart event')) return;
	if (get_transient('yespo_update_cart_event_triggered')) return;
	set_transient('yespo_update_cart_event_triggered', true, 3);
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
	(new Yespo\Integrations\Webtracking\Yespo_User_Event())->after_order_complete($order_id);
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
