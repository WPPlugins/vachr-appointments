<?php
/**
 * Elementor widget classes. Required lazily by Vachr_Appointment_Elementor once Elementor has loaded.
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

abstract class Vachr_Appointment_Elementor_Widget extends \Elementor\Widget_Base {
	public function get_categories() {
		return ['general'];
	}

	/** Provider, service, language and currency controls shared by all widgets (opens the section; the caller closes it). */
	protected function base_controls($section_label) {
		[$providers, $services] = Vachr_Appointment_Elementor::choices();
		$this->start_controls_section('vachr_section', ['label' => $section_label]);
		$this->add_control('providers', ['label' => __('Provider', 'vachr-appointments'), 'type' => \Elementor\Controls_Manager::SELECT2, 'multiple' => true, 'label_block' => true, 'options' => $providers, 'description' => __('All providers', 'vachr-appointments')]);
		$this->add_control('services', ['label' => __('Service', 'vachr-appointments'), 'type' => \Elementor\Controls_Manager::SELECT2, 'multiple' => true, 'label_block' => true, 'options' => $services, 'description' => __('All services', 'vachr-appointments')]);
		$languages = ['' => __('Use site language', 'vachr-appointments')];
		foreach (Vachr_Appointment_Util::languages() as $code) $languages[$code] = strtoupper($code);
		$this->add_control('language', ['label' => __('Language', 'vachr-appointments'), 'type' => \Elementor\Controls_Manager::SELECT, 'options' => $languages, 'default' => '']);
		$currencies = ['' => __('Automatic', 'vachr-appointments')];
		foreach (Vachr_Appointment_Util::available_currencies() as $code) $currencies[$code] = $code;
		$this->add_control('currency', ['label' => __('Currency', 'vachr-appointments'), 'type' => \Elementor\Controls_Manager::SELECT, 'options' => $currencies, 'default' => '']);
	}

	/** Block-style attributes from the common controls. */
	protected function attributes() {
		$s = $this->get_settings_for_display();
		return [
			'providerIds' => Vachr_Appointment_Util::record_ids(is_array($s['providers'] ?? null) ? $s['providers'] : []),
			'serviceIds' => Vachr_Appointment_Util::record_ids(is_array($s['services'] ?? null) ? $s['services'] : []),
			'language' => (string) ($s['language'] ?? ''),
			'currency' => (string) ($s['currency'] ?? ''),
		];
	}

	protected function in_editor() {
		return class_exists('\Elementor\Plugin') && \Elementor\Plugin::$instance->editor->is_edit_mode();
	}

	protected function placeholder($hint) {
		echo '<div class="vachr-appointment-block-preview" style="padding:16px;border:1px dashed #999;text-align:center"><strong>' . esc_html($this->get_title()) . '</strong><p>' . esc_html($hint) . '</p></div>';
	}
}

class Vachr_Appointment_Elementor_Form extends Vachr_Appointment_Elementor_Widget {
	public function get_name() { return 'vachr_appointment_form'; }
	public function get_title() { return __('Vachr Appointments', 'vachr-appointments'); }
	public function get_icon() { return 'eicon-calendar'; }
	public function get_keywords() { return ['appointment', 'booking', 'reservation', 'vachr']; }

	protected function register_controls() {
		$this->base_controls(__('Booking form settings', 'vachr-appointments'));
		$this->add_control('layout', ['label' => __('Layout preset', 'vachr-appointments'), 'type' => \Elementor\Controls_Manager::SELECT, 'default' => 'standard', 'options' => ['standard' => __('Standard width', 'vachr-appointments'), 'compact' => __('Compact', 'vachr-appointments'), 'wide' => __('Wide', 'vachr-appointments')]]);
		$switches = [
			'allow_provider_choice' => [__('Let customers choose who will serve them', 'vachr-appointments'), 'yes'],
			'providers_on_times' => [__('Show provider mini profiles on available times', 'vachr-appointments'), ''],
			'show_country' => [__('Ask for the customer country', 'vachr-appointments'), ''],
			'show_street' => [__('Ask for the customer street', 'vachr-appointments'), ''],
			'show_language' => [__('Ask for the customer language', 'vachr-appointments'), ''],
			'require_phone' => [__('Phone is required', 'vachr-appointments'), ''],
			'require_country' => [__('Country is required', 'vachr-appointments'), ''],
			'require_street' => [__('Street is required', 'vachr-appointments'), ''],
			'require_language' => [__('Language is required', 'vachr-appointments'), ''],
		];
		foreach ($switches as $key => [$label, $default]) {
			$this->add_control($key, ['label' => $label, 'type' => \Elementor\Controls_Manager::SWITCHER, 'return_value' => 'yes', 'default' => $default]);
		}
		$this->end_controls_section();
	}

	protected function render() {
		if ($this->in_editor()) {
			$this->placeholder(__('The booking form will appear here on the published page.', 'vachr-appointments'));
			return;
		}
		$s = $this->get_settings_for_display();
		$on = static function ($key) use ($s) { return ($s[$key] ?? '') === 'yes'; };
		echo Vachr_Appointment_Block::render($this->attributes() + [ // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the renderer.
			'layout' => (string) ($s['layout'] ?? 'standard'),
			'allowProviderChoice' => $on('allow_provider_choice'),
			'showProvidersOnTimes' => $on('providers_on_times'),
			'showCountry' => $on('show_country'),
			'showStreet' => $on('show_street'),
			'showLanguage' => $on('show_language'),
			'requirePhone' => $on('require_phone'),
			'requireCountry' => $on('require_country'),
			'requireStreet' => $on('require_street'),
			'requireLanguage' => $on('require_language'),
		]);
	}
}

class Vachr_Appointment_Elementor_Desk extends Vachr_Appointment_Elementor_Widget {
	public function get_name() { return 'vachr_appointment_desk'; }
	public function get_title() { return __('Appointment reception desk', 'vachr-appointments'); }
	public function get_icon() { return 'eicon-calendar'; }
	public function get_keywords() { return ['appointment', 'reception', 'desk', 'calendar', 'vachr']; }

	protected function register_controls() {
		$this->base_controls($this->get_title());
		$this->end_controls_section();
	}

	protected function render() {
		if ($this->in_editor()) {
			$this->placeholder(__('Set the page Visibility to Password protected so staff can use the desk without a login.', 'vachr-appointments'));
			return;
		}
		echo Vachr_Appointment_Block::render_desk($this->attributes()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the renderer.
	}
}
