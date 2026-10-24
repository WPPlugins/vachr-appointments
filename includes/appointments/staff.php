<?php
/**
 * Staff booking widget: [vachr_appointment_staff] lets logged-in staff (providers, managers, administrators)
 * reserve a time for someone who phoned, either for a found customer or for a bare name (pseudo contact)
 * that can be linked to a customer later in the reservations admin.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Staff {
	const CAP = 'vachr_appointment_staff';
	const ROLE = 'vachr_appointment_staff';

	public static function init() {
		add_action('init', [__CLASS__, 'register_role']);
		add_action('rest_api_init', [__CLASS__, 'register_routes']);
		add_shortcode('vachr_appointment_staff', [__CLASS__, 'shortcode']);
	}

	/** Who may book for customers: administrators and users with the "Appointment staff" role or capability. */
	public static function can() {
		return (bool) apply_filters('vachr_appointment_staff_can', current_user_can('manage_options') || current_user_can(self::CAP));
	}

	public static function register_role() {
		if (!get_role(self::ROLE)) add_role(self::ROLE, __('Appointment staff', 'vachr-appointments'), ['read' => true, self::CAP => true]);
	}

	public static function register_routes() {
		register_rest_route('vachr-appointments/v1', '/staff/customers', ['methods' => 'GET', 'callback' => [__CLASS__, 'rest_customers'], 'permission_callback' => [__CLASS__, 'can']]);
		register_rest_route('vachr-appointments/v1', '/staff/book', ['methods' => 'POST', 'callback' => [__CLASS__, 'rest_book'], 'permission_callback' => [__CLASS__, 'can']]);
	}

	public static function rest_customers($req) {
		$rows = Vachr_Appointment_Customers::search((string) $req->get_param('q'), 20);
		$items = array_map(static function ($c) {
			$name = trim($c['first_name'] . ' ' . $c['last_name']);
			return ['id' => (int) $c['id'], 'label' => implode(' · ', array_filter([$name, $c['email'], $c['phone']], 'strlen'))];
		}, $rows);
		$response = new WP_REST_Response(['customers' => $items], 200);
		$response->header('Cache-Control', 'no-store, max-age=0');
		return $response;
	}

	public static function rest_book($req) {
		$data = $req->get_json_params();
		if (!is_array($data)) $data = [];
		$text = static function ($key, $max = 190) use ($data) {
			return mb_substr(sanitize_text_field((string) ($data[$key] ?? '')), 0, $max);
		};
		$fail = static function ($code, $status = 400) {
			return new WP_REST_Response(['error' => $code], $status);
		};
		$offers = Vachr_Appointment_Data::offers_for_service((int) ($data['service_id'] ?? 0), (int) ($data['provider_id'] ?? 0));
		if (!$offers) return $fail('service_not_found', 404);
		$date = $text('date', 10);
		$start = $text('start', 5);
		if (!Vachr_Appointment_Util::valid_date($date) || !preg_match('/^\d{2}:\d{2}$/', $start)) return $fail('invalid_slot');

		$customer_id = absint($data['customer_id'] ?? 0);
		if ($customer_id) {
			$customer = Vachr_Appointment_Customers::get($customer_id);
			if (!$customer) return $fail('customer_not_found', 404);
			$name = $customer['first_name'];
			$lastname = $customer['last_name'];
			$email = $customer['email'];
			$phone = $customer['phone'];
		} else {
			$name = $text('first_name');
			$lastname = $text('last_name');
			$email = sanitize_email((string) ($data['email'] ?? ''));
			if ($name === '') return $fail('name_required');
			if ($email !== '' && !is_email($email)) return $fail('invalid_contact');
			// A phone call is not worth rejecting over a badly typed number: keep its digits as typed.
			$raw_phone = $text('phone', 64);
			$phone = Vachr_Appointment_Countries::normalize_phone($raw_phone) ?? mb_substr(preg_replace('/[^\d+]/', '', $raw_phone), 0, 64);
		}

		$language = Vachr_Appointment_Util::lang_code($text('language', 10));
		$result = Vachr_Appointment_Booking::book_slot($offers, $date, Vachr_Appointment_Util::to_minutes($start), [
			'name' => $name,
			'lastname' => $lastname,
			'email' => $email,
			'phone' => $phone,
			'note' => mb_substr(sanitize_textarea_field((string) ($data['note'] ?? '')), 0, 2000),
			'staff' => true,
			'customer_id' => $customer_id,
			'notify' => !empty($data['notify']),
		], $language, $text('currency', 3), $text('payment_method', 10), '[]', home_url('/'));
		return new WP_REST_Response($result['body'], $result['status']);
	}

	public static function shortcode($atts) {
		if (!self::can()) {
			return is_user_logged_in() ? '<p>' . esc_html__('You are not allowed to book appointments for customers.', 'vachr-appointments') . '</p>' : '<p>' . esc_html__('Please log in to book appointments for customers.', 'vachr-appointments') . ' <a href="' . esc_url(wp_login_url(get_permalink() ?: home_url('/'))) . '">' . esc_html__('Log in', 'vachr-appointments') . '</a></p>';
		}
		nocache_headers();
		return Vachr_Appointment_Frontend::render(shortcode_atts(['provider' => 0, 'service' => 0, 'language' => '', 'currency' => ''], $atts, 'vachr_appointment_staff'), true);
	}
}
Vachr_Appointment_Staff::init();
