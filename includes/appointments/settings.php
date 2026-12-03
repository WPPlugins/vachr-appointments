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
		// Run after Settings API has appended registered options to the allowlist.
		add_filter('allowed_options', [__CLASS__, 'limit_saved_options'], 20);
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
		register_setting(self::GROUP, Vachr_Appointment_Deposit_Rules::ENABLED_OPTION, [
			'type' => 'boolean',
			'sanitize_callback' => static function ($value) { return empty($value) ? 0 : 1; },
			'default' => 0,
		]);
		register_setting(self::GROUP, Vachr_Appointment_Deposit_Rules::HOLD_OPTION, [
			'type' => 'integer',
			'sanitize_callback' => static function ($value) { return max(1, min(43200, (int) $value)); },
			'default' => 1440,
		]);
		register_setting(self::GROUP, Vachr_Appointment_Deposit_Rules::OPTION, [
			'type' => 'array',
			'sanitize_callback' => ['Vachr_Appointment_Deposit_Rules', 'sanitize'],
			'default' => [],
		]);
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
		register_setting(self::GROUP, Vachr_Appointment_Customer_Login::OPTION, [
			'type' => 'boolean',
			'sanitize_callback' => static function ($value) { return empty($value) ? 0 : 1; },
			'default' => 1,
		]);
		register_setting(self::GROUP, Vachr_Appointment_Booking_Verification::OPTION, [
			'type' => 'boolean',
			'sanitize_callback' => static function ($value) { return empty($value) ? 0 : 1; },
			'default' => 1,
		]);
		register_setting(self::GROUP, Vachr_Appointment_Desk::VISIT_CARD_OPTION, [
			'type' => 'boolean',
			'sanitize_callback' => static function ($value) { return empty($value) ? 0 : 1; },
			'default' => 1,
		]);
		foreach (['attendance', 'cooperation', 'reliability', 'visit_note'] as $section) {
			register_setting(self::GROUP, 'vachr_appointment_desk_' . $section, [
				'type' => 'boolean',
				'sanitize_callback' => static function ($value) { return empty($value) ? 0 : 1; },
				'default' => 1,
			]);
		}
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
		register_setting(self::GROUP, Vachr_Appointment_Cancellation::OPTION, [
			'type' => 'array',
			'sanitize_callback' => ['Vachr_Appointment_Cancellation', 'sanitize'],
			'default' => Vachr_Appointment_Cancellation::defaults(),
		]);
		register_setting(self::GROUP, Vachr_Appointment_Webhooks::OPTION, [
			'type' => 'array',
			'sanitize_callback' => ['Vachr_Appointment_Webhooks', 'sanitize'],
			'default' => [],
		]);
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
			'vachr_appointment_payment_paypal_client_id',
			'vachr_appointment_payment_paypal_client_secret',
			'vachr_appointment_payment_paypal_sandbox',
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

	/** Color settings of the booking form: option key => CSS variable. */
	public static function appearance_color_vars() {
		return [
			'primary' => '--vap-primary', 'primary_text' => '--vap-primary-text', 'surface' => '--vap-surface', 'border' => '--vap-border',
			'day' => '--vap-day', 'available' => '--vap-ok-bg', 'available_border' => '--vap-ok-border',
			'unavailable' => '--vap-no-bg', 'unavailable_border' => '--vap-no-border', 'unavailable_text' => '--vap-no-text',
		];
	}

	/** Colors that may be left empty so that the form inherits them from the theme. */
	public static function appearance_inheritable() {
		return ['text' => '--vap-text', 'background' => '--vap-bg'];
	}

	public static function appearance_designs() {
		return [
			'classic' => ['label' => __('Classic', 'vachr-appointments'), 'bw' => '1px', 'shadow' => 'none', 'pad' => '0'],
			'soft' => ['label' => __('Soft card', 'vachr-appointments'), 'bw' => '1px', 'shadow' => '0 6px 24px rgba(0,0,0,.12)', 'pad' => '20px'],
			'bold' => ['label' => __('Bold outlines', 'vachr-appointments'), 'bw' => '2px', 'shadow' => 'none', 'pad' => '0'],
		];
	}

	/** Ready-made looks. Selecting one in the settings fills in all the fields below it. */
	public static function appearance_presets() {
		$light = ['text' => '', 'background' => '', 'day' => '#f3f3f3', 'available' => '#e6f4ea', 'available_border' => '#86c79a', 'unavailable' => '#f7e8e6', 'unavailable_border' => '#d4a09b', 'unavailable_text' => '#742e28', 'surface' => '#ffffff', 'primary_text' => '#ffffff'];
		$dark = ['text' => '#e5e7eb', 'background' => '#111827', 'surface' => '#1f2937', 'border' => '#374151', 'day' => '#1f2937', 'unavailable' => '#3b1d1d', 'unavailable_border' => '#7f3b3b', 'unavailable_text' => '#fca5a5'];
		return [
			'green' => ['label' => __('Green (default)', 'vachr-appointments'), 'radius' => 6, 'design' => 'classic', 'primary' => '#1d6f42', 'border' => '#c3c4c7'] + $light,
			'ocean' => ['label' => __('Ocean', 'vachr-appointments'), 'radius' => 8, 'design' => 'classic', 'primary' => '#0b69c7', 'border' => '#c5d3e3', 'day' => '#eef3f9', 'available' => '#e3f0fc', 'available_border' => '#8fbbe6'] + $light,
			'violet' => ['label' => __('Violet', 'vachr-appointments'), 'radius' => 12, 'design' => 'soft', 'primary' => '#6d3fc0', 'border' => '#d9d0ec', 'day' => '#f4f1fa', 'available' => '#ece6f9', 'available_border' => '#b7a2e3'] + $light,
			'sunset' => ['label' => __('Sunset', 'vachr-appointments'), 'radius' => 10, 'design' => 'classic', 'primary' => '#d9480f', 'border' => '#ead7cb', 'day' => '#faf3ee', 'available' => '#fdebdc', 'available_border' => '#f0b38a'] + $light,
			'rose' => ['label' => __('Rose', 'vachr-appointments'), 'radius' => 16, 'design' => 'soft', 'primary' => '#c2255c', 'border' => '#efd3dd', 'day' => '#fbf1f4', 'available' => '#fde6ee', 'available_border' => '#f1a5be'] + $light,
			'graphite' => ['label' => __('Graphite', 'vachr-appointments'), 'radius' => 2, 'design' => 'bold', 'primary' => '#2b2f36', 'border' => '#8c8f94', 'day' => '#f1f1f1', 'available' => '#ffffff', 'available_border' => '#2b2f36'] + $light,
			'midnight' => ['label' => __('Midnight (dark)', 'vachr-appointments'), 'radius' => 8, 'design' => 'soft', 'primary' => '#38bdf8', 'primary_text' => '#0b1220', 'available' => '#12372f', 'available_border' => '#2f8f6f'] + $dark,
			'forest' => ['label' => __('Forest (dark)', 'vachr-appointments'), 'radius' => 6, 'design' => 'classic', 'primary' => '#4ade80', 'primary_text' => '#06210f', 'text' => '#e4efe7', 'background' => '#14231a', 'surface' => '#1c3024', 'border' => '#2f4a38', 'day' => '#1c3024', 'available' => '#24523a', 'available_border' => '#3f8f62', 'unavailable' => '#3b1d1d', 'unavailable_border' => '#7f3b3b', 'unavailable_text' => '#fca5a5'],
		];
	}

	public static function appearance_defaults() {
		$preset = self::appearance_presets()['green'];
		unset($preset['label']);
		return $preset + ['preset' => 'green', 'width' => 680, 'font_size' => 0];
	}

	public static function sanitize_appearance($value) {
		$value = is_array($value) ? $value : [];
		$defaults = self::appearance_defaults();
		$clean = [];
		foreach (array_keys(self::appearance_color_vars()) as $key) $clean[$key] = sanitize_hex_color((string) ($value[$key] ?? '')) ?: $defaults[$key];
		foreach (array_keys(self::appearance_inheritable()) as $key) {
			$clean[$key] = !empty($value[$key . '_inherit']) ? '' : (string) (sanitize_hex_color((string) ($value[$key] ?? '')) ?: '');
		}
		$preset = sanitize_key((string) ($value['preset'] ?? ''));
		$clean['preset'] = isset(self::appearance_presets()[$preset]) ? $preset : 'custom';
		$design = sanitize_key((string) ($value['design'] ?? ''));
		$clean['design'] = isset(self::appearance_designs()[$design]) ? $design : $defaults['design'];
		$clean['radius'] = max(0, min(24, absint($value['radius'] ?? $defaults['radius'])));
		$clean['width'] = max(320, min(1200, absint($value['width'] ?? $defaults['width'])));
		$font_size = absint($value['font_size'] ?? 0);
		$clean['font_size'] = $font_size ? max(12, min(22, $font_size)) : 0;
		return $clean;
	}

	public static function appearance_style() {
		$appearance = wp_parse_args((array) get_option('vachr_appointment_appearance', []), self::appearance_defaults());
		$appearance = self::sanitize_appearance($appearance);
		$design = self::appearance_designs()[$appearance['design']];
		$vars = [];
		foreach (self::appearance_color_vars() as $key => $var) $vars[$var] = $appearance[$key];
		foreach (self::appearance_inheritable() as $key => $var) if ($appearance[$key] !== '') $vars[$var] = $appearance[$key];
		if ($appearance['font_size']) $vars['--vap-font-size'] = $appearance['font_size'] . 'px';
		$vars['--vap-radius'] = $appearance['radius'] . 'px';
		$vars['--vap-width'] = $appearance['width'] . 'px';
		$vars['--vap-bw'] = $design['bw'];
		$vars['--vap-shadow'] = $design['shadow'];
		$vars['--vap-pad'] = $design['pad'] !== '0' ? $design['pad'] : ($appearance['background'] !== '' ? '20px' : '0');
		$style = [];
		foreach ($vars as $var => $css_value) $style[] = $var . ':' . $css_value;
		return implode(';', $style);
	}

	/** Static markup of the live preview: the real class names of the public form, filled with sample data. */
	private static function render_appearance_preview() {
		global $wp_locale;
		$start = (int) get_option('start_of_week', 1);
		$first = (int) gmdate('w', gmmktime(0, 0, 0, (int) gmdate('n'), 1, (int) gmdate('Y')));
		$offset = ($first - $start + 7) % 7;
		$days_in_month = (int) gmdate('t');
		?>
		<div class="vachr-appointment vap-appearance-sample" data-vap-appearance-sample>
			<div class="vachr-appointment-app">
				<div class="vachr-appointment-step"><h4><?php esc_html_e('Service', 'vachr-appointments'); ?></h4>
					<div class="vachr-appointment-choices">
						<button type="button" class="vachr-appointment-choice is-selected" tabindex="-1"><strong><?php esc_html_e('Consultation', 'vachr-appointments'); ?></strong><small>30 min · 40 EUR</small></button>
						<button type="button" class="vachr-appointment-choice" tabindex="-1"><strong><?php esc_html_e('Follow-up visit', 'vachr-appointments'); ?></strong><small>15 min · 20 EUR</small></button>
					</div>
				</div>
				<div class="vachr-appointment-step"><h4><?php esc_html_e('Date', 'vachr-appointments'); ?></h4>
					<div class="vachr-appointment-cal-head"><button type="button" class="vachr-appointment-nav" tabindex="-1">&lsaquo;</button><strong><?php echo esc_html(wp_date('F Y')); ?></strong><button type="button" class="vachr-appointment-nav" tabindex="-1">&rsaquo;</button></div>
					<div class="vachr-appointment-grid">
						<?php for ($i = 0; $i < 7; $i++) echo '<div class="vachr-appointment-dow">' . esc_html($wp_locale->get_weekday_abbrev($wp_locale->get_weekday(($start + $i) % 7))) . '</div>'; ?>
						<?php for ($i = 0; $i < $offset; $i++) echo '<span></span>'; ?>
						<?php for ($d = 1; $d <= min($days_in_month, 35 - $offset); $d++) :
							$weekday = ($first + $d - 1) % 7;
							$class = ''; $disabled = '';
							if ($weekday === 0 || $weekday === 6) $disabled = ' disabled';
							elseif ($d === 11) $class = ' is-selected';
							elseif ($d % 7 === 3) $class = ' is-full';
							else $class = ' is-available';
							?><button type="button" class="vachr-appointment-day<?php echo esc_attr($class); ?>"<?php echo $disabled; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute. ?> tabindex="-1"><?php echo (int) $d; ?></button><?php
						endfor; ?>
					</div>
				</div>
				<div class="vachr-appointment-step"><h4><?php esc_html_e('Time', 'vachr-appointments'); ?></h4>
					<div class="vachr-appointment-times">
						<button type="button" class="vachr-appointment-time" tabindex="-1"><span>09:00</span><small>40 EUR</small></button>
						<button type="button" class="vachr-appointment-time is-selected" tabindex="-1"><span>09:30</span><small>40 EUR</small></button>
						<button type="button" class="vachr-appointment-time is-unavailable" tabindex="-1"><span>10:00</span><small class="vachr-appointment-time-status"><?php esc_html_e('Occupied', 'vachr-appointments'); ?></small></button>
						<button type="button" class="vachr-appointment-time" tabindex="-1"><span>10:30</span><small>40 EUR</small></button>
					</div>
				</div>
				<div class="vachr-appointment-step"><h4><?php esc_html_e('Your details', 'vachr-appointments'); ?></h4>
					<div class="vachr-appointment-form">
						<label class="vachr-appointment-field"><span><?php esc_html_e('Name', 'vachr-appointments'); ?></span><input type="text" value="Jana Nováková" tabindex="-1" readonly></label>
						<label class="vachr-appointment-field"><span><?php esc_html_e('Email', 'vachr-appointments'); ?></span><input type="text" value="jana@example.com" tabindex="-1" readonly></label>
						<div class="vachr-appointment-summary"><div><span><?php esc_html_e('Consultation', 'vachr-appointments'); ?></span><span>40 EUR</span></div><div class="is-total"><span><?php esc_html_e('Total', 'vachr-appointments'); ?></span><span>40 EUR</span></div></div>
						<button type="button" class="vachr-appointment-submit" tabindex="-1"><?php esc_html_e('Book appointment', 'vachr-appointments'); ?></button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/** One bank account row of the Payments tab; also rendered with the index __INDEX__ as the template for new rows. */
	public static function render_bank_account_row(array $account, $index, $field = '') {
		$name = ($field !== '' ? $field : Vachr_Appointment_Payment_QR::OPTION) . '[' . $index . ']';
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
			'cancellation' => __('Cancellation', 'vachr-appointments'),
			'waitlist' => __('Waiting list', 'vachr-appointments'),
			'appearance' => __('Appearance', 'vachr-appointments'),
			'webhooks' => __('Webhooks', 'vachr-appointments'),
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
			<?php if ($active_tab === 'webhooks') Vachr_Appointment_Webhooks::render_test_notice(); ?>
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
					<tr><th scope="row"><?php esc_html_e('Customer sign-in', 'vachr-appointments'); ?></th><td>
						<input type="hidden" name="<?php echo esc_attr(Vachr_Appointment_Customer_Login::OPTION); ?>" value="0"><label><input type="checkbox" name="<?php echo esc_attr(Vachr_Appointment_Customer_Login::OPTION); ?>" value="1" <?php checked(Vachr_Appointment_Customer_Login::enabled()); ?>> <?php esc_html_e('Allow customers to sign in with an email link or PIN', 'vachr-appointments'); ?></label>
						<p class="description"><?php esc_html_e('When disabled, the sign-in form and customer account access are unavailable. Booking without signing in remains available.', 'vachr-appointments'); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e('Reservation email verification', 'vachr-appointments'); ?></th><td>
						<input type="hidden" name="<?php echo esc_attr(Vachr_Appointment_Booking_Verification::OPTION); ?>" value="0"><label><input type="checkbox" name="<?php echo esc_attr(Vachr_Appointment_Booking_Verification::OPTION); ?>" value="1" <?php checked(Vachr_Appointment_Booking_Verification::enabled()); ?>> <?php esc_html_e('Require email verification for online reservations', 'vachr-appointments'); ?></label>
						<p class="description"><?php esc_html_e('Customers confirm their email with a code before booking. Signed-in customers do not need a code for their verified email. The selected time is not held while the email is verified.', 'vachr-appointments'); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e('Reception visit card', 'vachr-appointments'); ?></th><td>
						<input type="hidden" name="<?php echo esc_attr(Vachr_Appointment_Desk::VISIT_CARD_OPTION); ?>" value="0"><label><input type="checkbox" name="<?php echo esc_attr(Vachr_Appointment_Desk::VISIT_CARD_OPTION); ?>" value="1" <?php checked(Vachr_Appointment_Desk::visit_card_enabled()); ?>> <?php esc_html_e('Show attendance, customer assessments and internal visit notes on the reception desk', 'vachr-appointments'); ?></label>
						<p class="description"><?php esc_html_e('This is the default for reception desk shortcodes. Use visit_card="1" to enable the card or visit_card="0" to disable it for a specific shortcode. Existing data is retained.', 'vachr-appointments'); ?></p>
						<?php foreach (['attendance' => __('Attendance', 'vachr-appointments'), 'cooperation' => __('Cooperation', 'vachr-appointments'), 'reliability' => __('Reliability (manual assessment)', 'vachr-appointments'), 'visit_note' => __('Internal visit note', 'vachr-appointments')] as $section => $label) :
							$option = 'vachr_appointment_desk_' . $section;
							$attribute = $section === 'visit_note' ? 'visit_note' : 'visit_' . $section;
						?>
						<p><input type="hidden" name="<?php echo esc_attr($option); ?>" value="0"><label><input type="checkbox" name="<?php echo esc_attr($option); ?>" value="1" <?php checked(get_option($option, 1), 1); ?>> <?php echo esc_html($label); ?></label> <code><?php echo esc_html($attribute); ?></code></p>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e('For each section, use its shortcode attribute with "1" to show it or "0" to hide it. The visit card must also be enabled.', 'vachr-appointments'); ?></p>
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
				<h3><?php esc_html_e('Deposit rules', 'vachr-appointments'); ?></h3>
				<p><input type="hidden" name="<?php echo esc_attr(Vachr_Appointment_Deposit_Rules::ENABLED_OPTION); ?>" value="0"><label><input type="checkbox" name="<?php echo esc_attr(Vachr_Appointment_Deposit_Rules::ENABLED_OPTION); ?>" value="1" <?php checked(get_option(Vachr_Appointment_Deposit_Rules::ENABLED_OPTION, 0), 1); ?>> <?php esc_html_e('Require deposits according to the enabled rules', 'vachr-appointments'); ?></label></p>
				<p class="description"><?php esc_html_e('Unpaid deposit reservations are cancelled after the deadline. Enable this only after checking your rules and payment methods.', 'vachr-appointments'); ?></p>
				<p><label><?php esc_html_e('Time to pay the deposit (minutes)', 'vachr-appointments'); ?> <input type="number" min="1" max="43200" name="<?php echo esc_attr(Vachr_Appointment_Deposit_Rules::HOLD_OPTION); ?>" value="<?php echo esc_attr((string) Vachr_Appointment_Deposit_Rules::hold_minutes(0)); ?>" required></label></p>
				<p class="description"><?php esc_html_e('All conditions in a rule must match. When several rules match, the highest deposit applies, up to the total price. Fixed amounts and price thresholds require a currency.', 'vachr-appointments'); ?></p>
				<div><?php Vachr_Appointment_Deposit_Rules::render_editor(Vachr_Appointment_Deposit_Rules::OPTION, (array) get_option(Vachr_Appointment_Deposit_Rules::OPTION, []), Vachr_Appointment_Data::services(false), Vachr_Appointment_Util::available_currencies()); ?></div>
				<table class="form-table" role="presentation"><tbody>
					<tr><th scope="row"><label for="vachr-appointment-stripe-key"><?php esc_html_e('Stripe secret key', 'vachr-appointments'); ?></label></th><td><input id="vachr-appointment-stripe-key" type="password" class="regular-text" name="vachr_appointment_payment_stripe_secret_key" value="<?php echo esc_attr((string) get_option('vachr_appointment_payment_stripe_secret_key', '')); ?>" autocomplete="new-password"></td></tr>
					<tr><th scope="row"><label for="vachr-appointment-stripe-webhook"><?php esc_html_e('Stripe webhook signing secret', 'vachr-appointments'); ?></label></th><td>
						<input id="vachr-appointment-stripe-webhook" type="password" class="regular-text" name="vachr_appointment_payment_stripe_webhook_secret" value="<?php echo esc_attr((string) get_option('vachr_appointment_payment_stripe_webhook_secret', '')); ?>" autocomplete="new-password">
						<p class="description"><?php echo esc_html(rest_url('vachr-appointments/v1/payment/stripe/webhook')); ?></p>
					</td></tr>
					<tr><th scope="row"><label for="vachr-appointment-mollie-key"><?php esc_html_e('Mollie API key', 'vachr-appointments'); ?></label></th><td><input id="vachr-appointment-mollie-key" type="password" class="regular-text" name="vachr_appointment_payment_mollie_api_key" value="<?php echo esc_attr((string) get_option('vachr_appointment_payment_mollie_api_key', '')); ?>" autocomplete="new-password">
						<p class="description"><?php echo esc_html(rest_url('vachr-appointments/v1/payment/mollie/webhook')); ?></p>
					</td></tr>
					<tr><th scope="row"><label for="vachr-appointment-paypal-client-id"><?php esc_html_e('PayPal client ID', 'vachr-appointments'); ?></label></th><td><input id="vachr-appointment-paypal-client-id" type="text" class="regular-text" name="vachr_appointment_payment_paypal_client_id" value="<?php echo esc_attr((string) get_option('vachr_appointment_payment_paypal_client_id', '')); ?>" autocomplete="off"></td></tr>
					<tr><th scope="row"><label for="vachr-appointment-paypal-secret"><?php esc_html_e('PayPal client secret', 'vachr-appointments'); ?></label></th><td>
						<input id="vachr-appointment-paypal-secret" type="password" class="regular-text" name="vachr_appointment_payment_paypal_client_secret" value="<?php echo esc_attr((string) get_option('vachr_appointment_payment_paypal_client_secret', '')); ?>" autocomplete="new-password">
						<p><input type="hidden" name="vachr_appointment_payment_paypal_sandbox" value="0"><label><input type="checkbox" name="vachr_appointment_payment_paypal_sandbox" value="1" <?php checked((string) get_option('vachr_appointment_payment_paypal_sandbox', '0'), '1'); ?>> <?php esc_html_e('Use PayPal sandbox (testing)', 'vachr-appointments'); ?></label></p>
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
				<?php if ($active_tab === 'cancellation') Vachr_Appointment_Cancellation::render_settings(); ?>
				<?php if ($active_tab === 'webhooks') Vachr_Appointment_Webhooks::render_settings(); ?>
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
				<p><?php esc_html_e('Pick a ready-made look or set the colors yourself. The preview updates immediately; nothing is published until you save.', 'vachr-appointments'); ?></p>
				<?php
				$color_labels = [
					'primary' => __('Accent color', 'vachr-appointments'), 'primary_text' => __('Text on accent color', 'vachr-appointments'),
					'surface' => __('Form surface', 'vachr-appointments'), 'border' => __('Borders', 'vachr-appointments'),
					'day' => __('Calendar day', 'vachr-appointments'), 'available' => __('Available time', 'vachr-appointments'), 'available_border' => __('Available time border', 'vachr-appointments'),
					'unavailable' => __('Occupied time', 'vachr-appointments'), 'unavailable_border' => __('Occupied time border', 'vachr-appointments'), 'unavailable_text' => __('Occupied time text', 'vachr-appointments'),
				];
				$inherit_labels = ['text' => __('Text color', 'vachr-appointments'), 'background' => __('Form background', 'vachr-appointments')];
				$inherit_defaults = ['text' => '#1d2327', 'background' => '#ffffff'];
				$presets = self::appearance_presets();
				$designs = self::appearance_designs();
				?>
				<div class="vap-appearance" data-vap-appearance>
					<div class="vap-appearance__fields">
						<table class="form-table" role="presentation"><tbody>
							<tr><th scope="row"><?php esc_html_e('Theme', 'vachr-appointments'); ?></th><td>
								<input type="hidden" name="vachr_appointment_appearance[preset]" value="<?php echo esc_attr($appearance['preset'] ?? 'green'); ?>" data-vap-preset-input>
								<div class="vap-appearance__presets">
									<?php foreach ($presets as $preset_key => $preset) : ?>
										<button type="button" class="vap-appearance__preset<?php echo ($appearance['preset'] ?? '') === $preset_key ? ' is-active' : ''; ?>" data-vap-preset="<?php echo esc_attr($preset_key); ?>"><span class="vap-appearance__swatch" style="background:<?php echo esc_attr($preset['background'] !== '' ? $preset['background'] : $preset['surface']); ?>"><i style="background:<?php echo esc_attr($preset['primary']); ?>"></i><i style="background:<?php echo esc_attr($preset['available']); ?>"></i></span><?php echo esc_html($preset['label']); ?></button>
									<?php endforeach; ?>
								</div>
							</td></tr>
							<tr><th scope="row"><label for="vachr-appointment-style-design"><?php esc_html_e('Design', 'vachr-appointments'); ?></label></th><td><select id="vachr-appointment-style-design" name="vachr_appointment_appearance[design]" data-vap-field="design"><?php foreach ($designs as $design_key => $design) : ?><option value="<?php echo esc_attr($design_key); ?>" <?php selected($appearance['design'], $design_key); ?>><?php echo esc_html($design['label']); ?></option><?php endforeach; ?></select></td></tr>
							<?php foreach ($color_labels as $key => $label) : ?>
							<tr><th scope="row"><label for="vachr-appointment-style-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th><td><input type="color" id="vachr-appointment-style-<?php echo esc_attr($key); ?>" name="vachr_appointment_appearance[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($appearance[$key]); ?>" data-vap-field="<?php echo esc_attr($key); ?>"></td></tr>
							<?php endforeach; ?>
							<?php foreach ($inherit_labels as $key => $label) : $inherits = $appearance[$key] === ''; ?>
							<tr><th scope="row"><label for="vachr-appointment-style-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th><td>
								<input type="color" id="vachr-appointment-style-<?php echo esc_attr($key); ?>" name="vachr_appointment_appearance[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($inherits ? $inherit_defaults[$key] : $appearance[$key]); ?>" data-vap-field="<?php echo esc_attr($key); ?>" <?php disabled($inherits); ?>>
								<label class="vap-appearance__inherit"><input type="checkbox" name="vachr_appointment_appearance[<?php echo esc_attr($key); ?>_inherit]" value="1" data-vap-inherit="<?php echo esc_attr($key); ?>" <?php checked($inherits); ?>> <?php esc_html_e('Use theme color', 'vachr-appointments'); ?></label>
							</td></tr>
							<?php endforeach; ?>
							<tr><th scope="row"><label for="vachr-appointment-style-radius"><?php esc_html_e('Corner radius (px)', 'vachr-appointments'); ?></label></th><td><input type="number" min="0" max="24" id="vachr-appointment-style-radius" name="vachr_appointment_appearance[radius]" value="<?php echo (int) $appearance['radius']; ?>" data-vap-field="radius"></td></tr>
							<tr><th scope="row"><label for="vachr-appointment-style-width"><?php esc_html_e('Form width (px)', 'vachr-appointments'); ?></label></th><td><input type="number" min="320" max="1200" id="vachr-appointment-style-width" name="vachr_appointment_appearance[width]" value="<?php echo (int) $appearance['width']; ?>" data-vap-field="width"></td></tr>
							<tr><th scope="row"><label for="vachr-appointment-style-font-size"><?php esc_html_e('Font size (px)', 'vachr-appointments'); ?></label></th><td><input type="number" min="0" max="22" id="vachr-appointment-style-font-size" name="vachr_appointment_appearance[font_size]" value="<?php echo (int) $appearance['font_size']; ?>" data-vap-field="font_size"><p class="description"><?php esc_html_e('0 uses the theme font size; otherwise 12 to 22.', 'vachr-appointments'); ?></p></td></tr>
						</tbody></table>
					</div>
					<aside class="vap-appearance__preview">
						<div class="vap-appearance__preview-bar">
							<strong><?php esc_html_e('Live preview', 'vachr-appointments'); ?></strong>
							<span class="vap-appearance__sizes" role="group" aria-label="<?php esc_attr_e('Preview width', 'vachr-appointments'); ?>">
								<button type="button" class="button is-active" data-vap-preview-width="desktop"><?php esc_html_e('Desktop', 'vachr-appointments'); ?></button>
								<button type="button" class="button" data-vap-preview-width="mobile"><?php esc_html_e('Mobile', 'vachr-appointments'); ?></button>
							</span>
						</div>
						<div class="vap-appearance__stage"><?php self::render_appearance_preview(); ?></div>
					</aside>
				</div>
				<?php endif; ?>
				<?php submit_button(); ?>
			</form>
			<?php if ($active_tab === 'payments') : ?>
				<?php self::render_deposit_preview(); ?>
			<?php endif; ?>
			<?php if ($active_tab === 'webhooks') Vachr_Appointment_Webhooks::render_log(); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Calculate a sample from the saved rules without changing a reservation. */
	private static function render_deposit_preview() {
		$services = Vachr_Appointment_Data::services(false);
		$providers = Vachr_Appointment_Data::providers(false);
		$currencies = Vachr_Appointment_Util::available_currencies();
		// Read-only administrator preview, no changes are made from this form.
		$input = wp_unslash($_GET); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$service_id = absint($input['deposit_preview_service'] ?? 0);
		$provider_id = absint($input['deposit_preview_provider'] ?? 0);
		$currency = sanitize_text_field($input['deposit_preview_currency'] ?? '');
		$reliability = sanitize_key($input['deposit_preview_reliability'] ?? '');
		$total = is_numeric($input['deposit_preview_total'] ?? null) ? max(0, (float) $input['deposit_preview_total']) : 0;
		if (!in_array($currency, $currencies, true)) $currency = $currencies[0];
		if (!in_array($reliability, ['unassessed', 'unreliable', 'normal', 'reliable'], true)) $reliability = 'unassessed';
		echo '<hr><h3>' . esc_html__('Test deposit calculation', 'vachr-appointments') . '</h3><p class="description">' . esc_html__('The test uses the saved rules. Save changes above before testing.', 'vachr-appointments') . '</p>';
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '"><input type="hidden" name="tab" value="payments">';
		echo '<label>' . esc_html__('Provider', 'vachr-appointments') . ' <select name="deposit_preview_provider" required><option value="">' . esc_html__('Choose provider', 'vachr-appointments') . '</option>';
		foreach ($providers as $provider) echo '<option value="' . (int) $provider['id'] . '"' . selected($provider_id, (int) $provider['id'], false) . '>' . esc_html($provider['name']) . '</option>';
		echo '</select></label> <label>' . esc_html__('Service', 'vachr-appointments') . ' <select name="deposit_preview_service" required><option value="">' . esc_html__('Choose a service', 'vachr-appointments') . '</option>';
		foreach ($services as $service) echo '<option value="' . (int) $service['id'] . '"' . selected($service_id, (int) $service['id'], false) . '>' . esc_html($service['name']) . '</option>';
		echo '</select></label> <label>' . esc_html__('Reliability', 'vachr-appointments') . ' <select name="deposit_preview_reliability">';
		foreach (['unassessed' => __('Not assessed', 'vachr-appointments'), 'unreliable' => __('Unreliable', 'vachr-appointments'), 'normal' => __('Normal reliability', 'vachr-appointments'), 'reliable' => __('Reliable', 'vachr-appointments')] as $value => $label) echo '<option value="' . esc_attr($value) . '"' . selected($reliability, $value, false) . '>' . esc_html($label) . '</option>';
		echo '</select></label> <label>' . esc_html__('Total', 'vachr-appointments') . ' <input type="number" name="deposit_preview_total" min="0" step="0.01" required value="' . esc_attr((string) $total) . '"></label> <label>' . esc_html__('Currency', 'vachr-appointments') . ' <select name="deposit_preview_currency">';
		foreach ($currencies as $value) echo '<option value="' . esc_attr($value) . '"' . selected($currency, $value, false) . '>' . esc_html($value) . '</option>';
		echo '</select></label> <button class="button" type="submit">' . esc_html__('Calculate', 'vachr-appointments') . '</button></form>';
		if (isset($input['deposit_preview_total']) && isset($services[$service_id], $providers[$provider_id])) {
			$amount = Vachr_Appointment_Deposit_Rules::calculate_configured($provider_id, ['service_id' => $service_id, 'complexity' => $services[$service_id]['complexity'], 'reliability' => $reliability, 'currency' => $currency, 'total' => $total]);
			echo '<p><strong>' . esc_html__('Calculated deposit', 'vachr-appointments') . ': ' . esc_html(number_format_i18n($amount, 2) . ' ' . $currency) . '</strong></p>';
		}
	}
}

Vachr_Appointment_Settings::init();
