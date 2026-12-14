<?php

namespace Yespo\Integrations\Esputnik;

class Yespo_Contact_Validation
{
	/*** whole value: 1-40 characters (Unicode), no line break at the end ***/
	const STRING_LENGTH = '/^.{1,40}\z/su';
	/*** a word: letters, marks (diacritics), digits, "_", apostrophes, hyphen and the dot (the dot is checked separately) ***/
	const ALLOWED_CHARACTERS = '/^[\p{L}\p{M}\p{Nd}_\'`’ʼ.\-]+\z/u';
	/*** a word must not start or end with an apostrophe or a hyphen ***/
	const APOSTROPHE_HYPHEN_EDGE = '/^(?![\'`’ʼ\-]).*(?<![\'`’ʼ\-])\z/su';
	const DIGIT = '/\p{Nd}/u';
	const LETTER = '/\p{L}/u';
	/*** a word with a dot at the end ("Jr.", "X."): at most 3 characters including the dot ***/
	const MAX_WORD_LENGTH_WITH_DOT = 3;
	const MAX_DIGITS = 3;

	public static function name_validation(string $name){
		return self::validation_process($name, 'name');
	}
	public static function lastname_validation(string $name){
		return self::validation_process($name, 'lastname');
	}

	/*** validation process ***/
	private static function validation_process(string $word, string $type){
		$validator = new self();
		// leading and trailing spaces are accepted by Yespo
		$word = trim($word, ' ');
		if($validator->length_unicode_validation($word) && $validator->limit_numbers_inside_word($word)){
			if($validator->can_split_string($word)) return $validator->check_array_requirements($validator->split_string_to_array($word), $type);
			else return $validator->validation_algorithm($word);
		}
		return false;
	}

	/*** validation algorithm (one word, without spaces) ***/
	private function validation_algorithm(string $word){
		if($word === '') return false;
		if(!$this->check_string_function($word, self::ALLOWED_CHARACTERS)) return false;
		if(!$this->has_point_only_at_the_end($word)) return false;
		if(substr($word, -1) === '.') $word = substr($word, 0, -1);
		if(!$this->has_apostrophe_and_hyphen_inside_word($word)) return false;
		return $this->has_letter($word);
	}

	/*** VALIDATION RULES ***/
	/*** checking unicode length ***/
	private function length_unicode_validation(string $name){
		return $this->check_string_function($name, self::STRING_LENGTH);
	}
	/*** checking for apostrophe and hyphen at the start or the end ***/
	private function has_apostrophe_and_hyphen_inside_word(string $word){
		return $this->check_string_function($word, self::APOSTROPHE_HYPHEN_EDGE);
	}
	/*** checking for point: only at the end of a short word ("Jr.", "X.") ***/
	private function has_point_only_at_the_end(string $word){
		if(strpos($word, '.') === false) return true;
		if(substr($word, -1) !== '.' || strpos(substr($word, 0, -1), '.') !== false) return false;
		$length = mb_strlen($word, 'UTF-8');
		return $length > 1 && $length <= self::MAX_WORD_LENGTH_WITH_DOT;
	}
	/*** checking for limit numbers: up to three digits in the whole value ***/
	private function limit_numbers_inside_word(string $word){
		$digits = preg_match_all(self::DIGIT, $word);
		return $digits !== false && $digits <= self::MAX_DIGITS;
	}
	/*** a word must contain a letter (no digits-only, no "_" only) ***/
	private function has_letter(string $word){
		return $this->check_string_function($word, self::LETTER);
	}

	/*** SERVICES FUNCTIONS ***/
	/*** checking opportunity create array ***/
	private function can_split_string(string $string){
		if (strpos($string, ' ') !== false) return true;
		else return false;
	}
	/*** create array from string ***/
	private function split_string_to_array(string $string){
		return explode(' ', $string);
	}
	/*** check array to requirements ***/
	private function check_array_requirements(array $array, string $type) {
		$longerThanThree = 0;
		$shorterThanOrEqualToThree = 0;

		foreach ($array as $element) {
			if($this->validation_algorithm($element)) {
				if (mb_strlen($element, 'UTF-8') > 3) $longerThanThree++;
				else $shorterThanOrEqualToThree++;
			} else return false;
		}

		if ( ($longerThanThree <= 3 && $shorterThanOrEqualToThree <= 3) || ($type === 'lastname') ) return true;
		else return false;
	}
	/*** checking regular rule ***/
	private function check_string_function(string $string, string $regex){
		if (preg_match($regex, $string)) return true;
		else return false;
	}
}
