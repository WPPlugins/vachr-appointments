<?php
/**
 * Bank accounts per currency and QR payment codes for appointment bank transfers.
 *
 * Every currency can have its own account (IBAN, BIC, holder and translated payment instructions). The QR format
 * follows the country of the account and the currency: Czech Short Payment Descriptor (CZ), PAY by square (SK, EUR),
 * Swiss QR-bill (CH/LI, CHF or EUR) and EPC QR for other SEPA IBANs (EUR).
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Payment_QR {
	const OPTION = 'vachr_appointment_bank_accounts';
	const MAX_ACCOUNTS = 20;

	/** Countries whose IBAN accounts can receive SEPA credit transfers in EUR (EPC QR). */
	const SEPA_COUNTRIES = [
		'AT', 'BE', 'BG', 'HR', 'CY', 'EE', 'FI', 'FR', 'DE', 'GR', 'IE', 'IT', 'LV', 'LT', 'LU',
		'MT', 'NL', 'PT', 'SI', 'ES', 'AD', 'MC', 'SM', 'VA', 'IS', 'NO', 'PL', 'HU', 'RO', 'SE', 'DK', 'GB',
	];

	/* ------------------------------------------------------------------
	 * Accounts
	 * ---------------------------------------------------------------- */

	/**
	 * Configured accounts. A row with an empty currency is the default for every currency without its own row.
	 * Sites that saved a single account before per-currency accounts existed keep working through the legacy options.
	 */
	public static function accounts($provider_id = 0) {
		if ($provider_id > 0) {
			$own = self::provider_accounts((int) $provider_id);
			if ($own) return $own;
		}
		$stored = get_option(self::OPTION, null);
		if (is_array($stored)) {
			$rows = [];
			foreach ($stored as $row) {
				$row = self::normalize_row($row);
				if ($row) $rows[] = $row;
			}
			return $rows;
		}
		$legacy = self::normalize_row([
			'currency' => '',
			'account' => (string) get_option('vachr_appointment_supplier_bank_account', ''),
			'instructions' => ['' => (string) get_option('vachr_appointment_payment_bank_details', '')],
		]);
		return $legacy ? [$legacy] : [];
	}

	/**
	 * Accounts a provider keeps for themselves (rented chair in a salon, separate practice...). When a provider has any,
	 * they replace the site-wide accounts for that provider; an empty holder falls back to the provider's name.
	 */
	public static function provider_accounts($provider_id) {
		static $cache = [];
		$provider_id = (int) $provider_id;
		if ($provider_id <= 0) return [];
		if (!isset($cache[$provider_id])) {
			global $wpdb;
			$table = Vachr_Appointment_DB::tables()['providers'];
			$r = $wpdb->get_row($wpdb->prepare("SELECT name, bank_accounts FROM {$table} WHERE id = %d", $provider_id), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$stored = $r ? json_decode((string) $r['bank_accounts'], true) : null;
			$rows = [];
			foreach (is_array($stored) ? $stored : [] as $row) {
				$row = self::normalize_row($row);
				if (!$row) continue;
				if ($row['holder'] === '') $row['holder'] = trim((string) $r['name']);
				$rows[] = $row;
			}
			$cache[$provider_id] = $rows;
		}
		return $cache[$provider_id];
	}

	private static function normalize_row($row) {
		if (!is_array($row)) return null;
		$currency = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($row['currency'] ?? '')));
		$instructions = [];
		foreach ((array) ($row['instructions'] ?? []) as $lang => $text) {
			$lang = $lang === '' ? '' : Vachr_Appointment_Util::lang_code($lang);
			$text = trim((string) $text);
			if ($text !== '') $instructions[$lang] = $text;
		}
		$normalized = [
			'currency' => strlen($currency) === 3 ? $currency : '',
			'account' => trim((string) ($row['account'] ?? '')),
			'bic' => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($row['bic'] ?? ''))),
			'holder' => trim((string) ($row['holder'] ?? '')),
			'instructions' => $instructions,
		];
		return ($normalized['account'] !== '' || $instructions) ? $normalized : null;
	}

	/** Cleans the submitted settings form into a list of account rows (one row per currency). */
	public static function sanitize_accounts($value) {
		$languages = array_keys(Vachr_Appointment_Util::languages());
		$rows = [];
		$used = [];
		foreach (array_slice(is_array($value) ? array_values($value) : [], 0, self::MAX_ACCOUNTS) as $row) {
			if (!is_array($row)) continue;
			$instructions = [];
			foreach ((array) ($row['instructions'] ?? []) as $lang => $text) {
				$lang = ($lang === '' || $lang === 'default') ? '' : Vachr_Appointment_Util::lang_code($lang);
				if ($lang !== '' && !in_array($lang, $languages, true)) continue;
				$text = trim(wp_kses_post((string) $text));
				if ($text !== '') $instructions[$lang] = $text;
			}
			$clean = self::normalize_row([
				'currency' => sanitize_text_field((string) ($row['currency'] ?? '')),
				'account' => sanitize_text_field((string) ($row['account'] ?? '')),
				'bic' => sanitize_text_field((string) ($row['bic'] ?? '')),
				'holder' => sanitize_text_field((string) ($row['holder'] ?? '')),
				'instructions' => $instructions,
			]);
			if (!$clean || isset($used[$clean['currency']])) continue;
			$used[$clean['currency']] = true;
			$iban = self::details($clean)['iban'];
			if ($iban !== '' && !self::iban_valid($iban)) {
				add_settings_error(
					Vachr_Appointment_Settings::GROUP,
					'vachr_appointment_invalid_iban_' . count($rows),
					/* translators: %s: IBAN typed by the administrator */
					sprintf(__('The IBAN %s has an invalid check digit. No QR code will be shown for it.', 'vachr-appointments'), $iban),
					'warning'
				);
			}
			$rows[] = $clean;
		}
		return $rows;
	}

	public static function has_accounts($provider_id = 0) {
		return (bool) self::accounts($provider_id);
	}

	/** The account for a currency: the row of that currency, otherwise the default row without a currency. */
	public static function account_for($currency, $provider_id = 0) {
		$currency = strtoupper(trim((string) $currency));
		$default = null;
		foreach (self::accounts($provider_id) as $row) {
			if ($row['currency'] !== '' && $row['currency'] === $currency) return $row;
			if ($row['currency'] === '' && $default === null) $default = $row;
		}
		return $default;
	}

	/** Currencies a bank transfer can be offered for; '*' means every currency. */
	public static function covered_currencies($provider_id = 0) {
		$out = [];
		foreach (self::accounts($provider_id) as $row) $out[] = $row['currency'] !== '' ? $row['currency'] : '*';
		return array_values(array_unique($out));
	}

	/** Account details derived from an account row. */
	public static function details(array $row) {
		$raw = (string) $row['account'];
		$iban = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $raw));
		$country = preg_match('/^[A-Z]{2}[0-9]{2}/', $iban) ? substr($iban, 0, 2) : '';
		$account_number = $raw;

		if ($country !== '' && strlen($iban) > 4) {
			$account_number = substr($iban, 4);
		}

		if (preg_match('/^CZ[0-9]{22}$/', $iban)) {
			$bank_code = substr($iban, 4, 4);
			$prefix = ltrim(substr($iban, 8, 6), '0');
			$number = ltrim(substr($iban, 14, 10), '0');
			$number = $number !== '' ? $number : '0';
			$account_number = ($prefix !== '' ? $prefix . '-' : '') . $number . '/' . $bank_code;
		}

		return [
			'iban' => $country !== '' ? $iban : '',
			'account_number' => $account_number,
			'country' => $country,
			'bic' => (string) $row['bic'],
			'holder' => self::holder($row),
			'currency' => (string) $row['currency'],
		];
	}

	/** Account details for a currency (empty strings when there is no account). */
	public static function supplier_account_details($currency = '', $provider_id = 0) {
		$row = self::account_for($currency, $provider_id);
		return $row ? self::details($row) : ['iban' => '', 'account_number' => '', 'country' => '', 'bic' => '', 'holder' => '', 'currency' => ''];
	}

	public static function iban_valid($iban) {
		$iban = strtoupper((string) preg_replace('/\s+/', '', (string) $iban));
		if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban)) return false;
		$numeric = '';
		foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $char) {
			$numeric .= ctype_digit($char) ? $char : (string) (ord($char) - 55);
		}
		$remainder = 0;
		foreach (str_split($numeric, 7) as $chunk) {
			$remainder = (int) ($remainder . $chunk) % 97;
		}
		return $remainder === 1;
	}

	private static function holder(array $row) {
		$name = self::sanitize_message((string) ($row['holder'] ?? ''));
		if ($name === '') $name = self::sanitize_message((string) get_option('vachr_appointment_supplier_name', ''));
		if ($name === '') $name = self::sanitize_message(get_bloginfo('name'));
		return $name;
	}

	/* ------------------------------------------------------------------
	 * Payment instructions
	 * ---------------------------------------------------------------- */

	/**
	 * Instructions for the customer in a language. The text of that language wins, then the default text, then
	 * instructions generated from the account; the generated labels are translated by the plugin catalogs.
	 * Placeholders: {iban} {account_number} {bic} {holder} {amount} {currency} {reference} {country}
	 */
	public static function instructions($currency, $lang, $amount, $reference, $provider_id = 0) {
		$row = self::account_for($currency, $provider_id);
		if (!$row) return '';
		$details = self::details($row);
		$lang = Vachr_Appointment_Util::lang_code($lang);
		$text = ($lang !== '' && isset($row['instructions'][$lang])) ? $row['instructions'][$lang] : (string) ($row['instructions'][''] ?? '');
		return Vachr_Appointment_Util::in_language($lang, static function () use ($text, $details, $currency, $amount, $reference) {
			$vars = [
				'{iban}' => trim(chunk_split($details['iban'], 4, ' ')),
				'{account_number}' => $details['account_number'],
				'{bic}' => $details['bic'],
				'{holder}' => $details['holder'],
				'{amount}' => number_format_i18n((float) $amount, 2),
				'{currency}' => strtoupper((string) $currency),
				'{reference}' => (string) $reference,
				'{country}' => $details['country'],
			];
			if (trim($text) === '') {
				$lines = [];
				if ($details['holder'] !== '') $lines[] = __('Account holder', 'vachr-appointments') . ': {holder}';
				if ($details['iban'] !== '') {
					$lines[] = __('IBAN', 'vachr-appointments') . ': {iban}';
					if ($details['bic'] !== '') $lines[] = __('BIC / SWIFT', 'vachr-appointments') . ': {bic}';
				} elseif ($details['account_number'] !== '') {
					$lines[] = __('Account number', 'vachr-appointments') . ': {account_number}';
				}
				$lines[] = __('Amount', 'vachr-appointments') . ': {amount} {currency}';
				$lines[] = __('Variable symbol / reference', 'vachr-appointments') . ': {reference}';
				$text = implode("\n", $lines);
			}
			return strtr($text, array_map('esc_html', $vars));
		});
	}

	/* ------------------------------------------------------------------
	 * QR payload
	 * ---------------------------------------------------------------- */

	public static function payload($amount, $currency, $reference = '', $message = '', $provider_id = 0) {
		$row = self::account_for($currency, $provider_id);
		if (!$row) return '';
		$account = self::details($row);
		$iban = $account['iban'];
		$country = $account['country'];
		$currency = strtoupper(trim((string) $currency));
		$amount = round((float) $amount, 2);
		if ($iban === '' || $amount <= 0 || !self::iban_valid($iban)) return '';

		if (($country === 'CH' || $country === 'LI') && ($currency === 'CHF' || $currency === 'EUR')) {
			return self::swiss_qr_bill_payload($account, $amount, $currency, $reference, $message);
		}

		if ($country === 'SK' && $currency === 'EUR') {
			return self::pay_by_square_payload($account, $amount, $reference, $message);
		}

		if ($country === 'CZ') {
			return self::spayd_payload($account, $amount, $currency, $reference, $message);
		}

		if ($currency === 'EUR' && in_array($country, self::SEPA_COUNTRIES, true)) {
			return self::epc_payload($account, $amount, $reference, $message);
		}

		return '';
	}

	/** Czech Short Payment Descriptor. */
	private static function spayd_payload(array $account, $amount, $currency, $reference, $message) {
		$parts = [
			'SPD*1.0',
			'ACC:' . $account['iban'],
			'AM:' . number_format($amount, 2, '.', ''),
			'CC:' . $currency,
		];

		$variable_symbol = preg_replace('/\D+/', '', (string) $reference);
		if ($variable_symbol !== '') {
			$parts[] = 'X-VS:' . substr($variable_symbol, -10);
		}

		$message = self::sanitize_message($message !== '' ? $message : $reference);
		if ($message !== '') {
			$parts[] = 'MSG:' . $message;
		}

		return implode('*', $parts);
	}

	/**
	 * Swiss QR-bill payload (CH and LI accounts, CHF or EUR).
	 * A QR-IBAN (IID 30000-31999) requires a QRR reference, a regular IBAN is sent without reference.
	 */
	private static function swiss_qr_bill_payload(array $account, $amount, $currency, $reference, $message) {
		$iban = $account['iban'];
		$name = $account['holder'];
		$street = self::sanitize_message((string) get_option('vachr_appointment_supplier_street', ''));
		$zip = self::sanitize_message((string) get_option('vachr_appointment_supplier_zip', ''));
		$city = self::sanitize_message((string) get_option('vachr_appointment_supplier_city', ''));
		if ($name === '' || $zip === '' || $city === '' || !preg_match('/^(CH|LI)[0-9]{2}[0-9A-Z]{17}$/', $iban)) {
			return '';
		}

		$iid = (int) substr($iban, 4, 5);
		$reference_type = 'NON';
		$reference_value = '';
		if ($iid >= 30000 && $iid <= 31999) {
			$digits = str_pad(substr(preg_replace('/\D+/', '', (string) $reference), -26), 26, '0', STR_PAD_LEFT);
			$table = [0, 9, 4, 6, 8, 2, 7, 1, 3, 5];
			$carry = 0;
			for ($i = 0; $i < 26; $i++) {
				$carry = $table[($carry + (int) $digits[$i]) % 10];
			}
			$reference_type = 'QRR';
			$reference_value = $digits . ((10 - $carry) % 10);
		}

		$info = self::sanitize_message($message !== '' ? $message : $reference);

		return implode("\n", array_merge(
			['SPC', '0200', '1', $iban, 'S', $name, $street, '', $zip, $city, $account['country']],
			array_fill(0, 7, ''),
			[number_format($amount, 2, '.', ''), $currency],
			array_fill(0, 7, ''),
			[$reference_type, $reference_value, $info, 'EPD']
		));
	}

	/** PAY by square payload, the QR standard used by Slovak banks. */
	private static function pay_by_square_payload(array $account, $amount, $reference, $message) {
		if ($account['holder'] === '') return '';
		$variable_symbol = substr(preg_replace('/\D+/', '', (string) $reference), -10);
		$note = self::sanitize_message($message !== '' ? $message : $reference);
		return Vachr_Appointment_Pay_By_Square::payload($amount, 'EUR', $variable_symbol, $note, $account['iban'], $account['holder']);
	}

	/** EPC QR (SEPA credit transfer) payload. */
	private static function epc_payload(array $account, $amount, $reference, $message) {
		$name = $account['holder'];
		if ($name === '') return '';

		$variable_symbol = substr(preg_replace('/\D+/', '', (string) $reference), -10);
		$remittance = self::sanitize_message($message !== '' ? $message : $reference);
		if ($variable_symbol !== '') {
			$remittance = trim('VS' . $variable_symbol . ' ' . $remittance);
		}

		return implode("\n", [
			'BCD',
			'002',
			'1',
			'SCT',
			$account['bic'],
			function_exists('mb_substr') ? mb_substr($name, 0, 70) : substr($name, 0, 70),
			$account['iban'],
			'EUR' . number_format($amount, 2, '.', ''),
			'',
			'',
			$remittance,
		]);
	}

	/* ------------------------------------------------------------------
	 * Rendering
	 * ---------------------------------------------------------------- */

	public static function render($payload, $label = '') {
		$payload = trim((string) $payload);
		if ($payload === '') return;
		if ($label === '') $label = sprintf('%s (QR)', __('Bank transfer', 'vachr-appointments'));
		?>
		<div class="vachr-appointment-payment-qr" data-vachr-appointment-payment-qr="<?php echo esc_attr($payload); ?>" style="margin-top:16px">
			<strong><?php echo esc_html($label); ?></strong>
			<div class="vachr-appointment-payment-qr-code" style="margin-top:8px"></div>
		</div>
		<?php
	}

	public static function render_assets() {
		self::register_assets();
		wp_enqueue_script('vachr-appointment-qrcode');
		wp_enqueue_script('vachr-appointment-payment-qr');
		wp_print_footer_scripts();
	}

	public static function register_assets() {
		if (!wp_script_is('vachr-appointment-qrcode', 'registered')) {
			wp_register_script('vachr-appointment-qrcode', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/vendor/qrcodejs/qrcode.min.js', [], '1.0.0', true);
		}
		if (!wp_script_is('vachr-appointment-payment-qr', 'registered')) {
			wp_register_script('vachr-appointment-payment-qr', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/payment-qr.js', ['vachr-appointment-qrcode'], VACHR_APPOINTMENTS_VERSION, true);
		}
	}

	private static function sanitize_message($message) {
		$message = wp_strip_all_tags((string) $message);
		$message = preg_replace('/[\x00-\x1F\x7F:*]/u', ' ', $message);
		$message = preg_replace('/\s+/u', ' ', trim((string) $message));

		return function_exists('mb_substr') ? mb_substr((string) $message, 0, 60) : substr((string) $message, 0, 60);
	}
}
