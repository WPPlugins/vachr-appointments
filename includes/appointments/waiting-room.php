<?php
/**
 * Public waiting room status: [vachr_appointment_status provider="1" upcoming="1" refresh="60" language="cs"]
 * Shows whether the provider runs late today and, optionally, the rest of today's times with their expected start.
 * Contains no personal data; refreshes itself every "refresh" seconds (0 = never).
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Waiting_Room {
	public static function init() {
		add_shortcode('vachr_appointment_status', [__CLASS__, 'shortcode']);
		add_action('rest_api_init', [__CLASS__, 'register_routes']);
		add_action('wp_enqueue_scripts', [__CLASS__, 'register_assets']);
	}

	public static function register_assets() {
		$js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments-status.js';
		wp_register_script('vachr-appointments-status', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments-status.js', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($js), true);
	}

	public static function register_routes() {
		register_rest_route('vachr-appointments/v1', '/status', [
			'methods' => 'GET',
			'permission_callback' => '__return_true',
			'callback' => static function ($req) {
				$provider = Vachr_Appointment_Data::get_provider((int) $req->get_param('provider'));
				if (!$provider) return new WP_REST_Response(['error' => 'provider_not_found'], 404);
				$language = Vachr_Appointment_Util::lang_code(sanitize_text_field((string) $req->get_param('language')));
				$html = Vachr_Appointment_Util::in_language($language, static function () use ($provider, $req, $language) {
					return self::markup($provider, (string) $req->get_param('upcoming') === '1', $language);
				});
				$response = new WP_REST_Response(['html' => $html], 200);
				$response->header('Cache-Control', 'no-store');
				return $response;
			},
		]);
	}

	public static function shortcode($atts) {
		$atts = shortcode_atts(['provider' => 0, 'upcoming' => '1', 'refresh' => '60', 'language' => ''], $atts, 'vachr_appointment_status');
		$provider = Vachr_Appointment_Data::get_provider((int) $atts['provider']);
		if (!$provider) return current_user_can('manage_options') ? '<p>' . esc_html__('Set the provider attribute, e.g. [vachr_appointment_status provider="1"].', 'vachr-appointments') . '</p>' : '';
		$language = Vachr_Appointment_Util::lang_code($atts['language']);
		$upcoming = $atts['upcoming'] !== '0';
		$refresh = (int) $atts['refresh'];
		self::register_assets();
		$html = Vachr_Appointment_Util::in_language($language, static function () use ($provider, $upcoming, $language) {
			return self::markup($provider, $upcoming, $language);
		});
		if ($refresh <= 0) return '<div class="vachr-appointment-status">' . $html . '</div>';
		wp_enqueue_script('vachr-appointments-status');
		$url = add_query_arg(['provider' => (int) $provider['id'], 'upcoming' => $upcoming ? '1' : '0', 'language' => $language], rest_url('vachr-appointments/v1/status'));
		return '<div class="vachr-appointment-status" data-url="' . esc_url($url) . '" data-refresh="' . max(15, $refresh) . '" aria-live="polite">' . $html . '</div>';
	}

	private static function markup(array $provider, $upcoming, $language = '') {
		$status = Vachr_Appointment_Delay::status($provider);
		$name = Vachr_Appointment_Util::text($provider, Vachr_Appointment_Util::lang_code($language !== '' ? $language : determine_locale()));
		if ($status['minutes'] <= 0) {
			/* translators: %s: provider name */
			return '<p class="vachr-appointment-status-ok">' . esc_html(sprintf(__('%s is on time today.', 'vachr-appointments'), $name)) . '</p>';
		}
		/* translators: 1: provider name, 2: delay in minutes */
		$out = '<p class="vachr-appointment-status-late">' . esc_html(sprintf(__('%1$s is running about %2$d minutes late.', 'vachr-appointments'), $name, $status['minutes'])) . '</p>';
		if ($upcoming && $status['upcoming']) {
			$out .= '<table class="vachr-appointment-status-times"><thead><tr><th>' . esc_html__('Booked time', 'vachr-appointments') . '</th><th>' . esc_html__('Expected start', 'vachr-appointments') . '</th></tr></thead><tbody>';
			foreach ($status['upcoming'] as $row) {
				$out .= '<tr><td>' . esc_html($row['time']) . '</td><td>' . esc_html($row['expected']) . '</td></tr>';
			}
			$out .= '</tbody></table>';
		}
		return $out;
	}
}
Vachr_Appointment_Waiting_Room::init();
