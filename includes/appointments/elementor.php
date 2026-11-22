<?php
/**
 * Elementor widgets for the appointment shortcodes: booking form and reception desk.
 * Loaded only when Elementor is active; the widgets reuse the Gutenberg block renderers.
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Elementor {
	public static function init() {
		add_action('elementor/widgets/register', [__CLASS__, 'register']);
	}

	public static function register($widgets_manager) {
		if (!class_exists('\Elementor\Widget_Base')) return;
		require_once __DIR__ . '/elementor-widgets.php';
		$widgets_manager->register(new Vachr_Appointment_Elementor_Form());
		$widgets_manager->register(new Vachr_Appointment_Elementor_Desk());
	}

	/** [providers, services] as id => label lists for the multi-select controls. */
	public static function choices() {
		$language = Vachr_Appointment_Util::lang_code(determine_locale());
		$providers = [];
		foreach (Vachr_Appointment_Data::providers(true) as $provider) $providers[(string) $provider['id']] = Vachr_Appointment_Util::text($provider, $language);
		$services = [];
		foreach (Vachr_Appointment_Data::services(true) as $service) $services[(string) $service['id']] = Vachr_Appointment_Util::text($service, $language);
		return [$providers, $services];
	}
}
Vachr_Appointment_Elementor::init();
