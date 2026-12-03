<?php
/**
 * Appointment staff: the "Appointment staff" role and capability, and the customer search used by the
 * reservations admin. Staff book through the reception desk ([vachr_appointment_desk], see desk.php).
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
	}

	/** Who may use the reception desk without a page password: administrators and users with the "Appointment staff" role or capability. */
	public static function can() {
		return (bool) apply_filters('vachr_appointment_staff_can', current_user_can('manage_options') || current_user_can(self::CAP));
	}

	public static function register_role() {
		if (!get_role(self::ROLE)) add_role(self::ROLE, __('Appointment staff', 'vachr-appointments'), ['read' => true, self::CAP => true]);
	}

	public static function register_routes() {
		register_rest_route('vachr-appointments/v1', '/staff/customers', ['methods' => 'GET', 'callback' => [__CLASS__, 'rest_customers'], 'permission_callback' => [__CLASS__, 'can']]);
	}

	public static function rest_customers($req) {
		$rows = Vachr_Appointment_Customers::search((string) $req->get_param('q'), 20);
		$items = array_map(static function ($c) {
			$name = trim($c['first_name'] . ' ' . $c['last_name']);
			return ['id' => (int) $c['id'], 'label' => implode(' · ', array_filter([$name, $c['email'], $c['phone'], $c['external_id']], 'strlen'))];
		}, $rows);
		$response = new WP_REST_Response(['customers' => $items], 200);
		$response->header('Cache-Control', 'no-store, max-age=0');
		return $response;
	}
}
Vachr_Appointment_Staff::init();
