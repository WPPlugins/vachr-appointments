<?php
/**
 * Standalone plugin settings.
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Settings {
	const PAGE = 'vachr-appointment-settings';
	const GROUP = 'vachr_appointment_settings';

	public static function init() {
		add_action('admin_init', [__CLASS__, 'register']);
		add_filter('allowed_options', [__CLASS__, 'limit_saved_options']);
	}

	/**
	 * options.php sets every registered option that is missing from the submitted form to an empty value. The settings are
	 * split into tabs, so saving one tab must only touch the options that tab submitted (a field named
	 * "<option>_present" marks an option whose rows may all be removed, so that it is missing from the request).
	 */
	public static function limit_saved_options($allowed) {
		if (empty($allowed[self::GROUP]) || sanitize_key(wp_unslash($_POST['option_page'] ?? '')) !== self::GROUP) return $allowed; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php verifies the nonce before saving.
		$allowed[self::GROUP] = array_values(array_filter($allowed[self::GROUP], static function ($option) {
			return isset($_POST[$option]) || isset($_POST[$option . '_present']); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php verifies the nonce before saving.
		}));
		return $allowed;
	}

	public static function register() {
		register_setting(self::GROUP, 'vachr_appointment_available_currencies', [
			'type' => 'string',
			'sanitize_callback' => [__CLASS__, 'sanitize_currencies'],
			'default' => 'EUR',
		]);
		register_setting(self::GROUP, 'vachr_appointment_base_currency', [
			'type' => 'string',
			'sanitize_callback' => [__CLASS__, 'sanitize_currency'],
			'default' => 'EUR',
		]);
		register_setting(self::GROUP, 'vachr_appointment_available_languages', [
			'type' => 'string',
			'sanitize_callback' => [__CLASS__, 'sanitize_languages'],
			'default' => 'cs,en',
		]);
		register_setting(self::GROUP, 'vachr_appointment_require_provider_confirmation', [
			'type' => 'boolean',
			'sanitize_callback' => static function ($value) { return empty($value) ? 0 : 1; },
			'default' => 0,
		]);
		register_setting(self::GROUP, 'vachr_appointment_waitlist_mode', [
			'type' => 'string',
			'sanitize_callback' => static function ($value) { return $value === 'simultaneous' ? 'simultaneous' : 'sequential'; },
			'default' => 'sequential',
		]);
		foreach (['offer_minutes' => [1, 10080, 30], 'max_notified' => [0, 500, 0], 'entry_days' => [1, 365, 30], 'max_slots' => [1, 50, 10]] as $key => [$min, $max, $default]) {
			register_setting(self::GROUP, 'vachr_appointment_waitlist_' . $key, [
				'type' => 'integer',
				'sanitize_callback' => static function ($value) use ($min, $max) { return max($min, min($max, (int) $value)); },
				'default' => $default,
			]);
		}
		register_setting(self::GROUP, 'vachr_appointment_booking_custom_fields', [
			'type' => 'string',
			'sanitize_callback' => [__CLASS__, 'sanitize_booking_custom_fields'],
			'default' => '',
		]);
		register_setting(self::GROUP, 'vachr_appointment_appearance', [
			'type' => 'array',
			'sanitize_callback' => [__CLASS__, 'sanitize_appearance'],
			'default' => [],
		]);
		foreach ([
			'vachr_appointment_payment_stripe_secret_key',
			'vachr_appointment_payment_stripe_webhook_secret',
			'vachr_appointment_payment_mollie_api_key',
			'vachr_appointment_invoice_prefix',
			'vachr_appointment_invoice_number_format',
			'vachr_appointment_invoice_language',
			'vachr_appointment_supplier_name',
			'vachr_appointment_supplier_street',
			'vachr_appointment_supplier_zip',
			'vachr_appointment_supplier_city',
			'vachr_appointment_supplier_country_name',
			'vachr_appointment_supplier_company_id',
			'vachr_appointment_supplier_company_id_label',
			'vachr_appointment_supplier_vat_id',
			'vachr_appointment_supplier_vat_id_label',
		] as $option) {
			register_setting(self::GROUP, $option, [
				'type' => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			]);
		}
		register_setting(self::GROUP, Vachr_Appointment_Payment_QR::OPTION, [
			'type' => 'array',
			'sanitize_callback' => ['Vachr_Appointment_Payment_QR', 'sanitize_accounts'],
			'default' => [],
		]);
		register_setting(self::GROUP, 'vachr_appointment_supplier_tax_note', [
			'type' => 'string',
			'sanitize_callback' => 'sanitize_textarea_field',
		]);
	}

	public static function sanitize_currencies($value) {
		$currencies = [];
		foreach (explode(',', strtoupper((string) $value)) as $currency) {
			$currency = preg_replace('/[^A-Z]/', '', trim($currency));
			if (strlen($currency) === 3) $currencies[$currency] = $currency;
		}
		return implode(',', array_values($currencies ?: ['EUR']));
	}

	public static function sanitize_currency($value) {
		$value = strtoupper((string) preg_replace('/[^A-Z]/', '', (string) $value));
		return strlen($value) === 3 ? $value : 'EUR';
	}

	public static function sanitize_languages($value) {
		$languages = [];
		foreach (explode(',', strtolower((string) $value)) as $language) {
			$language = preg_replace('/[^a-z]/', '', trim($language));
			if (strlen($language) === 2) $languages[$language] = $language;
		}
		return implode(',', array_values($languages ?: ['en']));
	}

	public static function sanitize_booking_custom_fields($value) {
		$input = $value;
		if (is_string($input)) {
			$decoded = json_decode($input, true);
			if (is_array($decoded)) {
				$input = $decoded;
			} else {
				// Convert the former one-label-per-line setting into text fields.
				$language = array_key_first(Vachr_Appointment_Util::languages());
				$input = [];
				foreach (preg_split('/\r\n|\r|\n/', $value) as $index => $line) {
					$label = mb_substr(sanitize_text_field($line), 0, 100);
					if ($label === '') continue;
					$input[] = ['key' => 'field_' . substr(sha1($index . ':' . $label), 0, 12), 'type' => 'text', 'translations' => [$language => ['label' => $label]]];
				}
			}
		}
		if (!is_array($input)) $input = [];

		$languages = array_keys(Vachr_Appointment_Util::languages());
		$fields = [];
		$used_keys = [];
		foreach (array_slice($input, 0, 30) as $index => $field) {
			if (!is_array($field)) continue;
			$field_translations = is_array($field['translations'] ?? null) ? $field['translations'] : [];
			$key_input = $field['key'] ?? '';
			$key = sanitize_key(is_scalar($key_input) ? (string) $key_input : '');
			if ($key === '' || isset($used_keys[$key])) $key = 'field_' . substr(sha1($index . ':' . wp_json_encode($field)), 0, 12);
			$used_keys[$key] = true;
			$type_input = $field['type'] ?? 'text';
			$type = sanitize_key(is_scalar($type_input) ? (string) $type_input : 'text');
			if (!in_array($type, ['text', 'textarea', 'number', 'select', 'checkbox', 'date'], true)) $type = 'text';
			$translations = [];
			foreach ($languages as $language) {
				$translation = $field_translations[$language] ?? [];
				if (!is_array($translation)) continue;
				$label_input = $translation['label'] ?? '';
				$description_input = $translation['description'] ?? '';
				$label = mb_substr(sanitize_text_field(is_scalar($label_input) ? (string) $label_input : ''), 0, 100);
				$description = mb_substr(sanitize_textarea_field(is_scalar($description_input) ? (string) $description_input : ''), 0, 500);
				if ($label !== '' || $description !== '') $translations[$language] = ['label' => $label, 'description' => $description];
			}
			if (!array_filter(array_column($translations, 'label'))) continue;

			$options = [];
			$used_option_keys = [];
			if ($type === 'select' && is_array($field['options'] ?? null)) {
				foreach (array_slice($field['options'], 0, 30) as $option_index => $option) {
					if (!is_array($option)) continue;
					$option_input_translations = is_array($option['translations'] ?? null) ? $option['translations'] : [];
					$option_key_input = $option['key'] ?? '';
					$option_key = sanitize_key(is_scalar($option_key_input) ? (string) $option_key_input : '');
					if ($option_key === '' || isset($used_option_keys[$option_key])) $option_key = 'option_' . substr(sha1($index . ':' . $option_index . ':' . wp_json_encode($option)), 0, 10);
					$used_option_keys[$option_key] = true;
					$option_translations = [];
					foreach ($languages as $language) {
						$option_label_input = $option_input_translations[$language] ?? '';
						$label = mb_substr(sanitize_text_field(is_scalar($option_label_input) ? (string) $option_label_input : ''), 0, 100);
						if ($label !== '') $option_translations[$language] = $label;
					}
					if ($option_translations) $options[] = ['key' => $option_key, 'translations' => $option_translations];
				}
			}
			$fields[] = ['key' => $key, 'type' => $type, 'required' => empty($field['required']) ? 0 : 1, 'translations' => $translations, 'options' => $options];
		}
		$json = wp_json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		return is_string($json) ? $json : '[]';
	}

	public static function booking_custom_fields() {
		$fields = json_decode(self::sanitize_booking_custom_fields(get_option('vachr_appointment_booking_custom_fields', '')), true);
		return is_array($fields) ? $fields : [];
	}

	private static function booking_custom_field_text(array $field, $language, $property) {
		$language = Vachr_Appointment_Util::lang_code($language);
		$value = trim((string) ($field['translations'][$language][$property] ?? ''));
		if ($value !== '') return $value;
		foreach ($field['translations'] as $translation) {
			$value = trim((string) ($translation[$property] ?? ''));
			if ($value !== '') return $value;
		}
		return '';
	}

	public static function booking_custom_fields_for_language($language) {
		$fields = [];
		foreach (self::booking_custom_fields() as $field) {
			$label = self::booking_custom_field_text($field, $language, 'label');
			if ($label === '') continue;
			$options = [];
			foreach ($field['options'] ?? [] as $option) {
				$option_translations = [];
				foreach ($option['translations'] ?? [] as $option_language => $option_text) {
					$option_translations[$option_language] = ['label' => $option_text];
				}
				$option_label = self::booking_custom_field_text(['translations' => $option_translations], $language, 'label');
				if ($option_label !== '') $options[] = ['key' => $option['key'], 'label' => $option_label];
			}
			if ($field['type'] === 'select' && !$options) continue;
			$fields[] = [
				'key' => $field['key'], 'type' => $field['type'], 'required' => !empty($field['required']),
				'label' => $label, 'description' => self::booking_custom_field_text($field, $language, 'description'), 'options' => $options,
			];
		}
		return $fields;
	}

	public static function sanitize_appearance($value) {
		$value = is_array($value) ? $value : [];
		$defaults = self::appearance_defaults();
		$color = static function ($candidate, $fallback) {
			$candidate = sanitize_hex_color((string) $candidate);
			return $candidate ?: $fallback;
		};
		return [
			'primary' => $color($value['primary'] ?? '', $defaults['primary']),
			'primary_text' => $color($value['primary_text'] ?? '', $defaults['primary_text']),
			'surface' => $color($value['surface'] ?? '', $defaults['surface']),
			'border' => $color($value['border'] ?? '', $defaults['border']),
			'radius' => max(0, min(24, absint($value['radius'] ?? $defaults['radius']))),
			'width' => max(320, min(1200, absint($value['width'] ?? $defaults['width']))),
		];
	}

	public static function appearance_defaults() {
		return ['primary' => '#1d6f42', 'primary_text' => '#ffffff', 'surface' => '#ffffff', 'border' => '#c3c4c7', 'radius' => 6, 'width' => 680];
	}

	public static function appearance_style() {
		$appearance = wp_parse_args((array) get_option('vachr_appointment_appearance', []), self::appearance_defaults());
		$appearance = self::sanitize_appearance($appearance);
		return sprintf('--vap-primary:%s;--vap-primary-text:%s;--vap-surface:%s;--vap-border:%s;--vap-radius:%dpx;--vap-width:%dpx', $appearance['primary'], $appearance['primary_text'], $appearance['surface'], $appearance['border'], $appearance['radius'], $appearance['width']);
	}

	/** One bank account row of the Payments tab; also rendered with the index __INDEX__ as the template for new rows. */
	private static function render_bank_account_row(array $account, $index) {
		$name = Vachr_Appointment_Payment_QR::OPTION . '[' . $index . ']';
		$languages = Vachr_Appointment_Util::languages();
		?>
		<fieldset class="vap-repeater__item vap-bank-account">
			<div class="vap-repeater__header">
				<strong><?php esc_html_e('Bank account', 'vachr-appointments'); ?></strong>
				<button type="button" class="button-link button-link-delete" data-vap-repeater-remove><?php esc_html_e('Remove', 'vachr-appointments'); ?></button>
			</div>
			<div class="vap-repeater__grid">
				<label><span><?php esc_html_e('Currency', 'vachr-appointments'); ?></span><input type="text" class="small-text" maxlength="3" name="<?php echo esc_attr($name); ?>[currency]" value="<?php echo esc_attr((string) $account['currency']); ?>" placeholder="<?php esc_attr_e('All', 'vachr-appointments'); ?>"></label>
				<label><span><?php esc_html_e('IBAN / account number', 'vachr-appointments'); ?></span><input type="text" class="regular-text" name="<?php echo esc_attr($name); ?>[account]" value="<?php echo esc_attr((string) $account['account']); ?>" placeholder="CZ65 0800 0000 1920 0014 5399"></label>
				<label><span><?php esc_html_e('BIC / SWIFT', 'vachr-appointments'); ?></span><input type="text" class="regular-text" name="<?php echo esc_attr($name); ?>[bic]" value="<?php echo esc_attr((string) $account['bic']); ?>"></label>
				<label><span><?php esc_html_e('Account holder', 'vachr-appointments'); ?></span><input type="text" class="regular-text" name="<?php echo esc_attr($name); ?>[holder]" value="<?php echo esc_attr((string) $account['holder']); ?>" placeholder="<?php esc_attr_e('Supplier name', 'vachr-appointments'); ?>"></label>
			</div>
			<details class="vap-repeater__details" <?php echo !empty($account['instructions']) ? 'open' : ''; ?>>
				<summary><?php esc_html_e('Bank transfer instructions by language', 'vachr-appointments'); ?></summary>
				<p class="description"><?php esc_html_e('Shown to the customer after choosing a bank transfer. Leave all texts empty to generate the instructions from the account. Placeholders: {holder} {iban} {account_number} {bic} {amount} {currency} {reference}.', 'vachr-appointments'); ?></p>
				<label class="vap-repeater__wide"><span><?php esc_html_e('Default text (languages without their own text)', 'vachr-appointments'); ?></span><textarea class="large-text" rows="3" name="<?php echo esc_attr($name); ?>[instructions][default]"><?php echo esc_textarea((string) ($account['instructions'][''] ?? '')); ?></textarea></label>
				<?php foreach ($languages as $language) : ?>
					<label class="vap-repeater__wide"><span><?php echo esc_html(strtoupper($language)); ?></span><textarea class="large-text" rows="3" name="<?php echo esc_attr($name); ?>[instructions][<?php echo esc_attr($language); ?>]"><?php echo esc_textarea((string) ($account['instructions'][$language] ?? '')); ?></textarea></label>
				<?php endforeach; ?>
			</details>
		</fieldset>
		<?php
	}

	public static function page() {
		if (!current_user_can('manage_options')) return;
		$currencies = (string) get_option('vachr_appointment_available_currencies', 'EUR');
		$appearance = wp_parse_args((array) get_option('vachr_appointment_appearance', []), self::appearance_defaults());
		$tabs = [
			'general' => __('General', 'vachr-appointments'),
			'payments' => __('Payments', 'vachr-appointments'),
			'invoicing' => __('Invoicing', 'vachr-appointments'),
			'waitlist' => __('Waiting list', 'vachr-appointments'),
			'appearance' => __('Appearance', 'vachr-appointments'),
			'email-payments' => __('Email Payments', 'vachr-appointments'),
		];
		$active_tab = sanitize_key(wp_unslash($_GET['tab'] ?? 'general')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only settings tab selection; output is allowlisted below.
		if (!isset($tabs[$active_tab])) $active_tab = 'general';
		?>
		<div class="wrap vachr-appointment-settings-page">
			<h1><?php esc_html_e('Appointments settings', 'vachr-appointments'); ?></h1>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e('Settings sections', 'vachr-appointments'); ?>">
				<?php foreach ($tabs as $tab => $label) : ?>
					<a class="nav-tab <?php echo $active_tab === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(add_query_arg(['page' => self::PAGE, 'tab' => $tab], admin_url('admin.php'))); ?>"><?php echo esc_html($label); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php if (isset($_GET['settings-updated'])) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e('Settings saved.', 'vachr-appointments'); ?></p></div>
			<?php endif; ?>
			<?php if ($active_tab === 'email-payments') : ?>
				<?php Vachr_Appointment_Email_Payment_Import::render_settings(); ?>
			<?php else : ?>
			<form action="options.php" method="post">
				<?php settings_fields(self::GROUP); ?>
				<?php if ($active_tab === 'general') : ?>
				<h2><?php esc_html_e('General', 'vachr-appointments'); ?></h2>
				<table class="form-table" role="presentation"><tbody>
					<tr><th scope="row"><label for="vachr-appointment-currencies"><?php esc_html_e('Currencies', 'vachr-appointments'); ?></label></th><td>
						<input id="vachr-appointment-currencies" class="regular-text" name="vachr_appointment_available_currencies" value="<?php echo esc_attr($currencies); ?>">
						<p class="description"><?php esc_html_e('Comma-separated ISO codes, for example EUR,CZK.', 'vachr-appointments'); ?></p>
					</td></tr>
					<tr><th scope="row"><label for="vachr-appointment-base-currency"><?php esc_html_e('Base currency', 'vachr-appointments'); ?></label></th><td>
						<input id="vachr-appointment-base-currency" class="small-text" name="vachr_appointment_base_currency" value="<?php echo esc_attr((string) get_option('vachr_appointment_base_currency', 'EUR')); ?>" maxlength="3">
					</td></tr>
					<tr><th scope="row"><label for="vachr-appointment-languages"><?php esc_html_e('Content languages', 'vachr-appointments'); ?></label></th><td>
						<input id="vachr-appointment-languages" class="regular-text" name="vachr_appointment_available_languages" value="<?php echo esc_attr((string) get_option('vachr_appointment_available_languages', 'cs,en')); ?>">
						<p class="description"><?php esc_html_e('Comma-separated two-letter codes used for provider and service text.', 'vachr-appointments'); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e('Provider approval', 'vachr-appointments'); ?></th><td>
						<input type="hidden" name="vachr_appointment_require_provider_confirmation" value="0"><label><input type="checkbox" name="vachr_appointment_require_provider_confirmation" value="1" <?php checked(get_option('vachr_appointment_require_provider_confirmation', 0), 1); ?>> <?php esc_html_e('Require provider approval for all new reservations by default', 'vachr-appointments'); ?></label>
						<p class="description"><?php esc_html_e('This can also be enabled separately for each provider. Overtime requests always require provider approval.', 'vachr-appointments'); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e('Custom fields', 'vachr-appointments'); ?></th><td>
						<div id="vachr-appointment-custom-fields" data-vap-custom-fields-builder></div>
						<input type="hidden" name="vachr_appointment_booking_custom_fields" data-vap-custom-fields-config value="<?php echo esc_attr(wp_json_encode(Vachr_Appointment_Settings::booking_custom_fields(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?>">
						<button type="button" class="button" data-vap-add-booking-field><?php esc_html_e('Add field', 'vachr-appointments'); ?></button>
						<p class="description"><?php esc_html_e('Choose each field type and translate its label and description into the configured content languages. Dropdown choices can also be translated.', 'vachr-appointments'); ?></p>
					</td></tr>
				</tbody></table>
				<?php endif; ?>
				<?php if ($active_tab === 'payments') : ?>
				<h2><?php esc_html_e('Payments', 'vachr-appointments'); ?></h2>
				<table class="form-table" role="presentation"><tbody>
					<tr><th scope="row"><label for="vachr-appointment-stripe-key"><?php esc_html_e('Stripe secret key', 'vachr-appointments'); ?></label></th><td><input id="vachr-appointment-stripe-key" type="password" class="regular-text" name="vachr_appointment_payment_stripe_secret_key" value="<?php echo esc_attr((string) get_option('vachr_appointment_payment_stripe_secret_key', '')); ?>" autocomplete="new-password"></td></tr>
					<tr><th scope="row"><label for="vachr-appointment-stripe-webhook"><?php esc_html_e('Stripe webhook signing secret', 'vachr-appointments'); ?></label></th><td>
						<input id="vachr-appointment-stripe-webhook" type="password" class="regular-text" name="vachr_appointment_payment_stripe_webhook_secret" value="<?php echo esc_attr((string) get_option('vachr_appointment_payment_stripe_webhook_secret', '')); ?>" autocomplete="new-password">
						<p class="description"><?php echo esc_html(rest_url('vachr-appointments/v1/payment/stripe/webhook')); ?></p>
					</td></tr>
					<tr><th scope="row"><label for="vachr-appointment-mollie-key"><?php esc_html_e('Mollie API key', 'vachr-appointments'); ?></label></th><td><input id="vachr-appointment-mollie-key" type="password" class="regular-text" name="vachr_appointment_payment_mollie_api_key" value="<?php echo esc_attr((string) get_option('vachr_appointment_payment_mollie_api_key', '')); ?>" autocomplete="new-password">
						<p class="description"><?php echo esc_html(rest_url('vachr-appointments/v1/payment/mollie/webhook')); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e('Bank accounts', 'vachr-appointments'); ?></th><td>
						<p class="description"><?php esc_html_e('Add one account per currency. An account without a currency is used for every currency that has no account of its own. The QR code format follows the country of the IBAN and the currency: CZ (Czech QR payment), SK + EUR (PAY by square), CH/LI + CHF or EUR (Swiss QR-bill) and other SEPA countries + EUR (EPC QR). The Swiss QR-bill also needs the supplier address on the Invoicing tab.', 'vachr-appointments'); ?></p>
						<?php $accounts = Vachr_Appointment_Payment_QR::accounts(); if (!$accounts) $accounts = [['currency' => '', 'account' => '', 'bic' => '', 'holder' => '', 'instructions' => []]]; ?>
						<input type="hidden" name="<?php echo esc_attr(Vachr_Appointment_Payment_QR::OPTION); ?>_present" value="1">
						<div class="vap-repeater" data-vap-repeater data-next-index="<?php echo esc_attr((string) count($accounts)); ?>">
							<?php foreach (array_values($accounts) as $index => $account) self::render_bank_account_row($account, $index); ?>
						</div>
						<template data-vap-repeater-template><?php self::render_bank_account_row(['currency' => '', 'account' => '', 'bic' => '', 'holder' => '', 'instructions' => []], '__INDEX__'); ?></template>
						<p><button type="button" class="button" data-vap-repeater-add><?php esc_html_e('Add bank account', 'vachr-appointments'); ?></button></p>
					</td></tr>
					</tbody></table>
				<?php endif; ?>
				<?php if ($active_tab === 'invoicing') : ?>
				<h2><?php esc_html_e('Invoicing', 'vachr-appointments'); ?></h2>
				<table class="form-table" role="presentation"><tbody>
					<tr><th scope="row"><label for="vachr-appointment-invoice-prefix"><?php esc_html_e('Invoice and receipt number prefix', 'vachr-appointments'); ?></label></th><td><input id="vachr-appointment-invoice-prefix" class="regular-text" name="vachr_appointment_invoice_prefix" value="<?php echo esc_attr((string) get_option('vachr_appointment_invoice_prefix', '')); ?>"></td></tr>
					<tr><th scope="row"><label for="vachr-appointment-invoice-format"><?php esc_html_e('Number format', 'vachr-appointments'); ?></label></th><td><input id="vachr-appointment-invoice-format" class="regular-text" name="vachr_appointment_invoice_number_format" value="<?php echo esc_attr((string) get_option('vachr_appointment_invoice_number_format', '{prefix}{id}')); ?>"><p class="description"><?php esc_html_e('Placeholders: {prefix}, {id}, {yyyy}, {yy}, {mm}, {dd}.', 'vachr-appointments'); ?></p></td></tr>
					<tr><th scope="row"><label for="vachr-appointment-invoice-language"><?php esc_html_e('Document language', 'vachr-appointments'); ?></label></th><td><select id="vachr-appointment-invoice-language" name="vachr_appointment_invoice_language"><option value=""><?php esc_html_e('Use reservation language', 'vachr-appointments'); ?></option><?php foreach (Vachr_Appointment_Util::languages() as $language) : ?><option value="<?php echo esc_attr($language); ?>" <?php selected(get_option('vachr_appointment_invoice_language', ''), $language); ?>><?php echo esc_html(strtoupper($language)); ?></option><?php endforeach; ?></select><p class="description"><?php esc_html_e('Controls printable receipts and proforma invoices.', 'vachr-appointments'); ?></p></td></tr>
					<tr><th scope="row"><label for="vachr-appointment-supplier-name"><?php esc_html_e('Supplier name', 'vachr-appointments'); ?></label></th><td><input id="vachr-appointment-supplier-name" class="regular-text" name="vachr_appointment_supplier_name" value="<?php echo esc_attr((string) get_option('vachr_appointment_supplier_name', '')); ?>"></td></tr>
					<tr><th scope="row"><label for="vachr-appointment-supplier-street"><?php esc_html_e('Street', 'vachr-appointments'); ?></label></th><td><input id="vachr-appointment-supplier-street" class="regular-text" name="vachr_appointment_supplier_street" value="<?php echo esc_attr((string) get_option('vachr_appointment_supplier_street', '')); ?>"></td></tr>
					<tr><th scope="row"><?php esc_html_e('Postal code and city', 'vachr-appointments'); ?></th><td>
						<input class="small-text" aria-label="<?php esc_attr_e('Postal code', 'vachr-appointments'); ?>" name="vachr_appointment_supplier_zip" value="<?php echo esc_attr((string) get_option('vachr_appointment_supplier_zip', '')); ?>">
						<input class="regular-text" aria-label="<?php esc_attr_e('City', 'vachr-appointments'); ?>" name="vachr_appointment_supplier_city" value="<?php echo esc_attr((string) get_option('vachr_appointment_supplier_city', '')); ?>">
					</td></tr>
					<tr><th scope="row"><label for="vachr-appointment-supplier-country"><?php esc_html_e('Country', 'vachr-appointments'); ?></label></th><td><input id="vachr-appointment-supplier-country" class="regular-text" name="vachr_appointment_supplier_country_name" value="<?php echo esc_attr((string) get_option('vachr_appointment_supplier_country_name', '')); ?>"></td></tr>
					<tr><th scope="row"><?php esc_html_e('Company ID', 'vachr-appointments'); ?></th><td>
						<input class="regular-text" aria-label="<?php esc_attr_e('Company ID', 'vachr-appointments'); ?>" name="vachr_appointment_supplier_company_id" value="<?php echo esc_attr((string) get_option('vachr_appointment_supplier_company_id', '')); ?>">
						<input class="small-text" aria-label="<?php esc_attr_e('Company ID label', 'vachr-appointments'); ?>" name="vachr_appointment_supplier_company_id_label" value="<?php echo esc_attr((string) get_option('vachr_appointment_supplier_company_id_label', '')); ?>">
					</td></tr>
					<tr><th scope="row"><?php esc_html_e('VAT ID', 'vachr-appointments'); ?></th><td>
						<input class="regular-text" aria-label="<?php esc_attr_e('VAT ID', 'vachr-appointments'); ?>" name="vachr_appointment_supplier_vat_id" value="<?php echo esc_attr((string) get_option('vachr_appointment_supplier_vat_id', '')); ?>">
						<input class="small-text" aria-label="<?php esc_attr_e('VAT ID label', 'vachr-appointments'); ?>" name="vachr_appointment_supplier_vat_id_label" value="<?php echo esc_attr((string) get_option('vachr_appointment_supplier_vat_id_label', '')); ?>">
					</td></tr>
					<tr><th scope="row"><label for="vachr-appointment-tax-note"><?php esc_html_e('Tax note', 'vachr-appointments'); ?></label></th><td><textarea id="vachr-appointment-tax-note" class="large-text" rows="3" name="vachr_appointment_supplier_tax_note"><?php echo esc_textarea((string) get_option('vachr_appointment_supplier_tax_note', '')); ?></textarea></td></tr>
				</tbody></table>
				<?php endif; ?>
				<?php if ($active_tab === 'waitlist') : $waitlist = Vachr_Appointment_Waitlist::settings(); ?>
				<h2><?php esc_html_e('Waiting list', 'vachr-appointments'); ?></h2>
				<p><?php esc_html_e('When a time is taken, customers can join a waiting list. If the time is freed, they get an email with a confirmation link. The waiting list is switched on or off for each service on the Services page.', 'vachr-appointments'); ?></p>
				<table class="form-table" role="presentation"><tbody>
					<tr><th scope="row"><?php esc_html_e('Notification mode', 'vachr-appointments'); ?></th><td>
						<label><input type="radio" name="vachr_appointment_waitlist_mode" value="sequential" <?php checked($waitlist['mode'], 'sequential'); ?>> <?php esc_html_e('One after another: the next person is notified when the previous one does not confirm in time', 'vachr-appointments'); ?></label><br>
						<label><input type="radio" name="vachr_appointment_waitlist_mode" value="simultaneous" <?php checked($waitlist['mode'], 'simultaneous'); ?>> <?php esc_html_e('All at once: everyone waiting for the time is notified, the first to confirm gets it', 'vachr-appointments'); ?></label>
					</td></tr>
					<tr><th scope="row"><label for="vachr-appointment-waitlist-minutes"><?php esc_html_e('Confirmation time (minutes)', 'vachr-appointments'); ?></label></th><td>
						<input id="vachr-appointment-waitlist-minutes" type="number" min="1" max="10080" class="small-text" name="vachr_appointment_waitlist_offer_minutes" value="<?php echo (int) $waitlist['offer_minutes']; ?>">
						<p class="description"><?php esc_html_e('How long the confirmation link stays valid. In one-after-another mode the next person is notified after this time.', 'vachr-appointments'); ?></p>
					</td></tr>
					<tr><th scope="row"><label for="vachr-appointment-waitlist-max-notified"><?php esc_html_e('People notified at once per time', 'vachr-appointments'); ?></label></th><td>
						<input id="vachr-appointment-waitlist-max-notified" type="number" min="0" max="500" class="small-text" name="vachr_appointment_waitlist_max_notified" value="<?php echo (int) $waitlist['max_notified']; ?>">
						<p class="description"><?php esc_html_e('Only for all-at-once mode. 0 means everyone waiting.', 'vachr-appointments'); ?></p>
					</td></tr>
					<tr><th scope="row"><label for="vachr-appointment-waitlist-days"><?php esc_html_e('Keep a waiting list entry for (days)', 'vachr-appointments'); ?></label></th><td>
						<input id="vachr-appointment-waitlist-days" type="number" min="1" max="365" class="small-text" name="vachr_appointment_waitlist_entry_days" value="<?php echo (int) $waitlist['entry_days']; ?>">
					</td></tr>
					<tr><th scope="row"><label for="vachr-appointment-waitlist-slots"><?php esc_html_e('Maximum times per entry', 'vachr-appointments'); ?></label></th><td>
						<input id="vachr-appointment-waitlist-slots" type="number" min="1" max="50" class="small-text" name="vachr_appointment_waitlist_max_slots" value="<?php echo (int) $waitlist['max_slots']; ?>">
						<p class="description"><?php esc_html_e('How many occupied times one customer can wait for.', 'vachr-appointments'); ?></p>
					</td></tr>
				</tbody></table>
				<?php endif; ?>
				<?php if ($active_tab === 'appearance') : ?>
				<h2><?php esc_html_e('Booking form appearance', 'vachr-appointments'); ?></h2>
				<p><?php esc_html_e('These settings change colors, corners and width of the public appointment form.', 'vachr-appointments'); ?></p>
				<table class="form-table" role="presentation"><tbody>
					<?php foreach (['primary' => __('Accent color', 'vachr-appointments'), 'primary_text' => __('Text on accent color', 'vachr-appointments'), 'surface' => __('Form surface', 'vachr-appointments'), 'border' => __('Borders', 'vachr-appointments')] as $key => $label) : ?>
					<tr><th scope="row"><label for="vachr-appointment-style-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th><td><input type="color" id="vachr-appointment-style-<?php echo esc_attr($key); ?>" name="vachr_appointment_appearance[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($appearance[$key]); ?>"></td></tr>
					<?php endforeach; ?>
					<tr><th scope="row"><label for="vachr-appointment-style-radius"><?php esc_html_e('Corner radius (px)', 'vachr-appointments'); ?></label></th><td><input type="number" min="0" max="24" id="vachr-appointment-style-radius" name="vachr_appointment_appearance[radius]" value="<?php echo (int) $appearance['radius']; ?>"></td></tr>
					<tr><th scope="row"><label for="vachr-appointment-style-width"><?php esc_html_e('Form width (px)', 'vachr-appointments'); ?></label></th><td><input type="number" min="320" max="1200" id="vachr-appointment-style-width" name="vachr_appointment_appearance[width]" value="<?php echo (int) $appearance['width']; ?>"></td></tr>
				</tbody></table>
				<?php endif; ?>
				<?php submit_button(); ?>
			</form>
			<?php endif; ?>
		</div>
		<?php
	}
}

Vachr_Appointment_Settings::init();
