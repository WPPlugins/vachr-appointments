<?php
/**
 * Small helpers of the appointments module (languages, currencies, time arithmetic).
 *
 * Kept separate from the time-slot module on purpose so each can become its own plugin.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Util {
	const DOMAIN = 'vachr-appointments';

	/** Positive record IDs from a block array or a comma-separated shortcode/REST value. */
	public static function record_ids($value) {
		$values = is_array($value) ? $value : (is_scalar($value) ? explode(',', (string) $value) : []);
		$ids = [];
		foreach ($values as $id) {
			if (!is_scalar($id) || !preg_match('/^\d+$/', trim((string) $id))) continue;
			$id = (int) $id;
			if ($id > 0) $ids[$id] = $id;
		}
		return array_values($ids);
	}

	public static function lang_code($value) {
		$value = strtolower(str_replace('-', '_', trim((string) $value)));
		return preg_match('/^([a-z]{2})/', $value, $m) ? $m[1] : '';
	}

	/** Content languages configured for the site (2-letter codes). */
	public static function languages() {
		$out = [];
		foreach (explode(',', (string) get_option('vachr_appointment_available_languages', 'cs,en,sk,de,pl,fr,es,it,nl,pt,ru,uk,ja,zh')) as $part) {
			$code = self::lang_code($part);
			if ($code !== '') $out[$code] = $code;
		}
		return $out ?: ['cs' => 'cs', 'en' => 'en', 'de' => 'de'];
	}

	public static function available_currencies() {
		$out = [];
		foreach (explode(',', strtoupper((string) get_option('vachr_appointment_available_currencies', 'EUR'))) as $c) {
			$c = preg_replace('/[^A-Z]/', '', $c);
			if (strlen($c) === 3) $out[$c] = $c;
		}
		return array_values($out ?: ['EUR']);
	}

	public static function base_currency() {
		$base = strtoupper(trim((string) get_option('vachr_appointment_base_currency', 'EUR')));
		$all = self::available_currencies();
		return in_array($base, $all, true) ? $base : $all[0];
	}

	public static function to_minutes($time) {
		$p = explode(':', (string) $time);
		return ((int) ($p[0] ?? 0)) * 60 + (int) ($p[1] ?? 0);
	}

	public static function minutes_to_time($m, $seconds = true) {
		$m = max(0, (int) $m);
		return sprintf($seconds ? '%02d:%02d:00' : '%02d:%02d', intdiv($m, 60), $m % 60);
	}

	/** "HH:MM" from a form value, or null. */
	public static function time_input($value) {
		return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value) ? (string) $value : null;
	}

	public static function valid_date($value) {
		$d = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
		return ($d && $d->format('Y-m-d') === $value) ? $d : null;
	}

	public static function csv_ints($csv, $min, $max) {
		$out = [];
		foreach (explode(',', (string) $csv) as $v) {
			if (trim($v) === '') continue;
			$v = (int) trim($v);
			if ($v >= $min && $v <= $max) $out[$v] = $v;
		}
		return array_values($out);
	}

	public static function money_input($value) {
		return max(0, round((float) str_replace(',', '.', (string) $value), 2));
	}

	/** Text of a translated record (name, bio, description...) in a language, falling back to the default text. */
	public static function text(array $row, $lang, $field = 'name') {
		$lang = self::lang_code($lang);
		$value = $lang !== '' ? (string) ($row['i18n'][$lang][$field] ?? '') : '';
		return trim($value) !== '' ? $value : (string) ($row[$field] ?? '');
	}

	/** Compact JSON of the non-empty translations submitted as tr[lang][field]. */
	public static function i18n_from_input($input, array $fields) {
		$out = [];
		foreach ((array) $input as $lang => $values) {
			$lang = self::lang_code($lang);
			if ($lang === '' || !is_array($values)) continue;
			foreach ($fields as $field) {
				$text = $field === 'name' ? sanitize_text_field($values[$field] ?? '') : wp_kses_post($values[$field] ?? '');
				if (trim(wp_strip_all_tags($text)) !== '') $out[$lang][$field] = $text;
			}
		}
		return $out ? wp_json_encode($out, JSON_UNESCAPED_UNICODE) : null;
	}

	public static function decode_i18n($json) {
		$data = json_decode((string) $json, true);
		return is_array($data) ? $data : [];
	}

	public static function online_provider() {
		if (trim((string) get_option('vachr_appointment_payment_stripe_secret_key', '')) !== '') return 'stripe';
		if (trim((string) get_option('vachr_appointment_payment_mollie_api_key', '')) !== '') return 'mollie';
		return '';
	}

	private static function mofile($locale) {
		$locale = str_replace('-', '_', trim((string) $locale));
		$code = self::lang_code($locale);
		if ($code === '') return '';
		$exact = VACHR_APPOINTMENTS_PLUGIN_DIR . 'languages/' . self::DOMAIN . '-' . $locale . '.mo';
		if (strlen($locale) > 2 && is_readable($exact)) return $exact;
		$matches = glob(VACHR_APPOINTMENTS_PLUGIN_DIR . 'languages/' . self::DOMAIN . '-' . $code . '*.mo');
		return $matches ? $matches[0] : '';
	}

	/** Mo file of the language currently loaded by in_language(), so that nested calls restore it instead of the site language. */
	private static $active_mo = null;

	/** Run a callback with the plugin strings translated to a language, then restore the previous language. */
	public static function in_language($lang, callable $fn) {
		$mo = self::mofile($lang);
		$current = self::$active_mo !== null ? self::$active_mo : self::mofile(determine_locale());
		if ($mo === '' || $mo === $current) return $fn();
		$previous = self::$active_mo;
		unload_textdomain(self::DOMAIN, true);
		load_textdomain(self::DOMAIN, $mo);
		self::$active_mo = $mo;
		try {
			return $fn();
		} finally {
			self::$active_mo = $previous;
			unload_textdomain(self::DOMAIN, true);
			if ($current !== '') load_textdomain(self::DOMAIN, $current);
		}
	}
}
