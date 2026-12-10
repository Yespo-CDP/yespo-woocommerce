<?php

namespace Yespo\Integrations\Esputnik;

class Yespo_Errors
{
	const BAD_REQUEST = 'yespo_bad_request';

	public static function get_mark_br(){
		return self::BAD_REQUEST;
	}
	public static function error_400($data, $type){
		if($type == 'users') Yespo_Marks::upsert_user_meta($data, self::BAD_REQUEST, 'true');
		if($type =='orders') Yespo_Marks::upsert_order_meta($data, self::BAD_REQUEST, 'true');
	}
}