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

	/**
	 * Card payment gateway for a provider. A provider with their own Stripe or Mollie keys (providers.online_payment)
	 * is paid through those; everyone else uses the site-wide keys. Empty array when no gateway is configured.
	 * Keys: type (stripe|mollie), key (secret key / API key), webhook_secret (Stripe), own (provider's own keys).
	 */
	public static function online_gateway($provider_id = 0) {
		static $own_cache = [];
		$provider_id = (int) $provider_id;
		if ($provider_id > 0) {
			if (!isset($own_cache[$provider_id])) {
				global $wpdb;
				$table = Vachr_Appointment_DB::tables()['providers'];
				$json = $wpdb->get_var($wpdb->prepare("SELECT online_payment FROM {$table} WHERE id = %d", $provider_id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$own_cache[$provider_id] = is_array($own = json_decode((string) $json, true)) ? $own : [];
			}
			$own = $own_cache[$provider_id];
			$stripe = trim((string) ($own['stripe_secret_key'] ?? ''));
			$mollie = trim((string) ($own['mollie_api_key'] ?? ''));
			if ($stripe !== '') return ['type' => 'stripe', 'key' => $stripe, 'webhook_secret' => trim((string) ($own['stripe_webhook_secret'] ?? '')), 'own' => true];
			if ($mollie !== '') return ['type' => 'mollie', 'key' => $mollie, 'webhook_secret' => '', 'own' => true];
			$paypal_id = trim((string) ($own['paypal_client_id'] ?? ''));
			$paypal_secret = trim((string) ($own['paypal_client_secret'] ?? ''));
			if ($paypal_id !== '' && $paypal_secret !== '') return ['type' => 'paypal', 'key' => $paypal_secret, 'client_id' => $paypal_id, 'sandbox' => !empty($own['paypal_sandbox']), 'webhook_secret' => '', 'own' => true];
		}
		$stripe = trim((string) get_option('vachr_appointment_payment_stripe_secret_key', ''));
		if ($stripe !== '') return ['type' => 'stripe', 'key' => $stripe, 'webhook_secret' => (string) get_option('vachr_appointment_payment_stripe_webhook_secret', ''), 'own' => false];
		$mollie = trim((string) get_option('vachr_appointment_payment_mollie_api_key', ''));
		if ($mollie !== '') return ['type' => 'mollie', 'key' => $mollie, 'webhook_secret' => '', 'own' => false];
		$paypal_id = trim((string) get_option('vachr_appointment_payment_paypal_client_id', ''));
		$paypal_secret = trim((string) get_option('vachr_appointment_payment_paypal_client_secret', ''));
		if ($paypal_id !== '' && $paypal_secret !== '') return ['type' => 'paypal', 'key' => $paypal_secret, 'client_id' => $paypal_id, 'sandbox' => (string) get_option('vachr_appointment_payment_paypal_sandbox', '0') === '1', 'webhook_secret' => '', 'own' => false];
		return [];
	}

	public static function online_provider($provider_id = 0) {
		$gateway = self::online_gateway($provider_id);
		return $gateway ? $gateway['type'] : '';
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
