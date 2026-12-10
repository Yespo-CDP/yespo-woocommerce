<?php

namespace Yespo\Integrations\Esputnik;

class Yespo_Errors
{
	const BAD_REQUEST = 'yespo_bad_request';

	public static function get_mark_br(){
		return self::BAD_REQUEST;
	}
	public static function error_400($data, $type){
		if($type == 'users') self::add_label_to_users($data, self::BAD_REQUEST);
		if($type =='orders') (new Yespo_Order())->add_labels_to_orders($data, self::BAD_REQUEST, 'true');
	}

	public static function add_label_to_users($users, $meta_key) {
		global $wpdb;

		$meta_table = esc_sql($wpdb->usermeta);
		$values = [];
		$placeholders = [];

		foreach ($users as $user_id) {
			$placeholders[] = "(%d, %s, %s)";
			$values[] = $user_id;
			$values[] = $meta_key;
			$values[] = 'true';
		}

		if (!empty($values)) {
			$placeholders_string = implode(", ", $placeholders);

			$sql = "
                    INSERT INTO {$meta_table} (user_id, meta_key, meta_value) 
                    VALUES {$placeholders_string}
                    ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)
                    ";

			// phpcs:ignore WordPress.DB
			$prepared_sql = $wpdb->prepare($sql, ...$values);

			// phpcs:ignore WordPress.DB
			return $wpdb->query($prepared_sql);

		}

		return false;
	}

}