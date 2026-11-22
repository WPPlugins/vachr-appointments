<?php
/**
 * Gutenberg block for the public appointment form.
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Block {
	const NAME = 'vachr-appointments/booking-form';
	const DESK_NAME = 'vachr-appointments/reception-desk';
	const SCRIPT = 'vachr-appointments-block-editor';

	public static function init() {
		add_action('init', [__CLASS__, 'register']);
		add_action('enqueue_block_editor_assets', [__CLASS__, 'enqueue_editor_data']);
	}

	public static function register() {
		$script = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments-block.js';
		$style = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments.css';
		wp_register_script(
			self::SCRIPT,
			VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments-block.js',
			['wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components'],
			VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($script),
			true
		);
		wp_register_style('vachr-appointments-block-editor', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments.css', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($style));
		wp_set_script_translations(self::SCRIPT, 'vachr-appointments');
		register_block_type(self::NAME, [
			'api_version' => 2,
			'editor_script' => self::SCRIPT,
			'editor_style' => 'vachr-appointments-block-editor',
			'attributes' => [
				'provider' => ['type' => 'number', 'default' => 0],
				'service' => ['type' => 'number', 'default' => 0],
				'providerIds' => ['type' => 'array', 'items' => ['type' => 'number'], 'default' => []],
				'serviceIds' => ['type' => 'array', 'items' => ['type' => 'number'], 'default' => []],
				'language' => ['type' => 'string', 'default' => ''],
				'currency' => ['type' => 'string', 'default' => ''],
				'layout' => ['type' => 'string', 'default' => 'standard'],
				'allowProviderChoice' => ['type' => 'boolean', 'default' => true],
				'showProvidersOnTimes' => ['type' => 'boolean', 'default' => false],
				'showCountry' => ['type' => 'boolean', 'default' => false],
				'showStreet' => ['type' => 'boolean', 'default' => false],
				'showLanguage' => ['type' => 'boolean', 'default' => false],
				'requirePhone' => ['type' => 'boolean', 'default' => false],
				'requireCountry' => ['type' => 'boolean', 'default' => false],
				'requireStreet' => ['type' => 'boolean', 'default' => false],
				'requireLanguage' => ['type' => 'boolean', 'default' => false],
			],
			'supports' => ['align' => ['wide', 'full'], 'html' => false],
			'render_callback' => [__CLASS__, 'render'],
		]);
		// The reception desk uses the simple provider/service/language/currency attributes.
		$simple = [
			'providerIds' => ['type' => 'array', 'items' => ['type' => 'number'], 'default' => []],
			'serviceIds' => ['type' => 'array', 'items' => ['type' => 'number'], 'default' => []],
			'language' => ['type' => 'string', 'default' => ''],
			'currency' => ['type' => 'string', 'default' => ''],
		];
		register_block_type(self::DESK_NAME, ['api_version' => 2, 'editor_script' => self::SCRIPT, 'editor_style' => 'vachr-appointments-block-editor', 'attributes' => $simple, 'supports' => ['align' => ['wide', 'full'], 'html' => false], 'render_callback' => [__CLASS__, 'render_desk']]);
	}

	/** Shortcode attributes from the simple block attributes. */
	public static function simple_atts($attributes) {
		$attributes = is_array($attributes) ? $attributes : [];
		return [
			'provider' => implode(',', Vachr_Appointment_Util::record_ids($attributes['providerIds'] ?? [])),
			'service' => implode(',', Vachr_Appointment_Util::record_ids($attributes['serviceIds'] ?? [])),
			'language' => is_scalar($attributes['language'] ?? null) ? Vachr_Appointment_Util::lang_code($attributes['language']) : '',
			'currency' => is_scalar($attributes['currency'] ?? null) ? strtoupper(sanitize_text_field($attributes['currency'])) : '',
		];
	}

	public static function render_desk($attributes = []) {
		return Vachr_Appointment_Desk::shortcode(self::simple_atts($attributes));
	}

	public static function enqueue_editor_data() {
		if (!wp_script_is(self::SCRIPT, 'registered')) return;
		$language = Vachr_Appointment_Util::lang_code(determine_locale());
		$active_services = array_fill_keys(array_keys(Vachr_Appointment_Data::services(true)), true);
		$providers = [];
		foreach (Vachr_Appointment_Data::providers(true) as $provider) {
			if (!array_intersect_key($provider['offers'], $active_services)) continue;
			$providers[] = ['value' => (int) $provider['id'], 'label' => Vachr_Appointment_Util::text($provider, $language)];
		}
		$service_providers = [];
		foreach (Vachr_Appointment_Data::providers(true) as $provider_row) {
			foreach (array_keys($provider_row['offers']) as $service_id) {
				$service_row = Vachr_Appointment_Data::get_service((int) $service_id);
				if (!$service_row || $service_row['status'] !== 'active') continue;
				$service_providers[(int) $service_id][] = (int) $provider_row['id'];
			}
		}
		$services = [];
		foreach (Vachr_Appointment_Data::services(true) as $service) {
			if (empty($service_providers[$service['id']])) continue;
			$services[] = ['value' => (int) $service['id'], 'label' => Vachr_Appointment_Util::text($service, $language)];
		}
		wp_localize_script(self::SCRIPT, 'VAPAppointmentBlock', [
			'providers' => $providers,
			'services' => $services,
			'serviceProviders' => $service_providers,
			'languages' => array_values(Vachr_Appointment_Util::languages()),
			'currencies' => Vachr_Appointment_Util::available_currencies(),
		]);
	}

	public static function render($attributes = []) {
		$attributes = is_array($attributes) ? $attributes : [];
		$layout_raw = is_scalar($attributes['layout'] ?? null) ? $attributes['layout'] : 'standard';
		$layout = sanitize_key($layout_raw);
		if (!in_array($layout, ['standard', 'compact', 'wide'], true)) $layout = 'standard';
		$provider = is_scalar($attributes['provider'] ?? null) ? absint($attributes['provider']) : 0;
		$service = is_scalar($attributes['service'] ?? null) ? absint($attributes['service']) : 0;
		$provider_ids = Vachr_Appointment_Util::record_ids($attributes['providerIds'] ?? []);
		$service_ids = Vachr_Appointment_Util::record_ids($attributes['serviceIds'] ?? []);
		$language = is_scalar($attributes['language'] ?? null) ? Vachr_Appointment_Util::lang_code($attributes['language']) : '';
		$currency = is_scalar($attributes['currency'] ?? null) ? strtoupper(sanitize_text_field($attributes['currency'])) : '';
		$html = Vachr_Appointment_Frontend::shortcode([
			'provider' => $provider_ids ? implode(',', $provider_ids) : $provider,
			'service' => $service_ids ? implode(',', $service_ids) : $service,
			'language' => $language,
			'currency' => $currency,
			'provider_choice' => !empty($attributes['allowProviderChoice']) ? '1' : '0',
			'providers_on_times' => !empty($attributes['showProvidersOnTimes']) ? '1' : '0',
			'show_country' => !empty($attributes['showCountry']) ? '1' : '0',
			'show_street' => !empty($attributes['showStreet']) ? '1' : '0',
			'show_language' => !empty($attributes['showLanguage']) ? '1' : '0',
			'require_phone' => !empty($attributes['requirePhone']) ? '1' : '0',
			'require_country' => !empty($attributes['requireCountry']) ? '1' : '0',
			'require_street' => !empty($attributes['requireStreet']) ? '1' : '0',
			'require_language' => !empty($attributes['requireLanguage']) ? '1' : '0',
		]);
		if ($html === '' || !preg_match('/<div class="vachr-appointment" style="([^"]*)"/', $html, $match)) return $html;
		$layout_style = $layout === 'compact' ? '--vap-width:520px' : ($layout === 'wide' ? '--vap-width:1100px' : '');
		$style = trim($match[1] . ($layout_style !== '' ? ';' . $layout_style : ''), ';');
		$replacement = '<div class="vachr-appointment vap-layout-' . esc_attr($layout) . '" style="' . esc_attr($style) . '"';
		return preg_replace('/<div class="vachr-appointment" style="[^"]*"/', $replacement, $html, 1);
	}
}

Vachr_Appointment_Block::init();
