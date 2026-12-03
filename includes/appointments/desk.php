<?php
/**
 * Reception desk: [vachr_appointment_desk provider="3" service="2"] shows the calendar of a provider (day list, week or
 * month, any date) with the reservations already made and lets staff book a free time with one click (walk-in
 * customers, no name needed), delete unpaid reservations and cancel paid ones.
 *
 * Access: administrators / "Appointment staff" users, or anybody who unlocked a password-protected page
 * that holds the shortcode (Page > Visibility > Password protected), so no real login is required.
 * The page then hands the browser a signed, expiring token that is bound to the page password and to
 * the providers/services of the shortcode.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

// Custom tables, queried directly on purpose.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
class Vachr_Appointment_Desk {
	const TOKEN_TTL = 43200; // 12 hours
	const HEADER = 'x_vachr_desk';
	const VISIT_CARD_OPTION = 'vachr_appointment_desk_visit_card';

	public static function init() {
		add_shortcode('vachr_appointment_desk', [__CLASS__, 'shortcode']);
		add_action('rest_api_init', [__CLASS__, 'register_routes']);
		add_action('wp_enqueue_scripts', [__CLASS__, 'register_assets']);
	}

	public static function register_assets() {
		$js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments-desk.js';
		$css = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments-desk.css';
		wp_register_style('vachr-appointments-desk', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments-desk.css', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($css));
		wp_register_script('vachr-appointments-desk', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments-desk.js', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($js), true);
	}

	public static function register_routes() {
		$auth = [__CLASS__, 'permission'];
		register_rest_route('vachr-appointments/v1', '/desk/week', ['methods' => 'GET', 'callback' => [__CLASS__, 'rest_week'], 'permission_callback' => $auth]);
		register_rest_route('vachr-appointments/v1', '/desk/book', ['methods' => 'POST', 'callback' => [__CLASS__, 'rest_book'], 'permission_callback' => $auth]);
		register_rest_route('vachr-appointments/v1', '/desk/visit', [
			['methods' => 'GET', 'callback' => [__CLASS__, 'rest_visit'], 'permission_callback' => $auth],
			['methods' => 'POST', 'callback' => [__CLASS__, 'rest_save_visit'], 'permission_callback' => $auth],
		]);
			register_rest_route('vachr-appointments/v1', '/desk/customers', ['methods' => 'GET', 'callback' => [__CLASS__, 'rest_customers'], 'permission_callback' => $auth]);
			register_rest_route('vachr-appointments/v1', '/desk/delay', ['methods' => 'POST', 'callback' => [__CLASS__, 'rest_delay'], 'permission_callback' => $auth]);
			register_rest_route('vachr-appointments/v1', '/desk/cancel-range', ['methods' => 'POST', 'callback' => [__CLASS__, 'rest_cancel_range'], 'permission_callback' => $auth]);
			register_rest_route('vachr-appointments/v1', '/desk/reopen', ['methods' => 'POST', 'callback' => [__CLASS__, 'rest_reopen'], 'permission_callback' => $auth]);
			register_rest_route('vachr-appointments/v1', '/desk/delete', ['methods' => 'POST', 'callback' => [__CLASS__, 'rest_delete'], 'permission_callback' => $auth]);
			register_rest_route('vachr-appointments/v1', '/desk/slots', ['methods' => 'GET', 'callback' => [__CLASS__, 'rest_slots'], 'permission_callback' => $auth]);
			register_rest_route('vachr-appointments/v1', '/desk/update', ['methods' => 'POST', 'callback' => [__CLASS__, 'rest_update'], 'permission_callback' => $auth]);
			register_rest_route('vachr-appointments/v1', '/desk/cancel',['methods' => 'POST', 'callback' => [__CLASS__, 'rest_cancel'], 'permission_callback' => $auth]);
	}

	/* ------------------------------------------------------------------
	 * Token
	 * ---------------------------------------------------------------- */

	private static function key(WP_Post $post) {
		return wp_salt('auth') . '|' . $post->post_password;
	}

	/** Signed token: payload (post, providers, services, expiry) + HMAC bound to the page password. */
	private static function make_token(WP_Post $post, array $providers, array $services, $visit_mode, array $section_modes = []) {
		$payload = rtrim(strtr(base64_encode(wp_json_encode(['p' => $post->ID, 'pr' => $providers, 'sv' => $services, 'vc' => $visit_mode, 'vs' => $section_modes, 'e' => time() + self::TOKEN_TTL])), '+/', '-_'), '=');
		return $payload . '.' . hash_hmac('sha256', $payload, self::key($post));
	}

	/** Verified token scope ['pr' => [...], 'sv' => [...]] or null. */
	private static function verify_token($token) {
		$parts = explode('.', (string) $token);
		if (count($parts) !== 2) return null;
		$data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);
		if (!is_array($data) || empty($data['p']) || (int) ($data['e'] ?? 0) < time()) return null;
		$post = get_post((int) $data['p']);
		if (!$post || $post->post_status === 'trash') return null;
		if (!hash_equals(hash_hmac('sha256', $parts[0], self::key($post)), $parts[1])) return null;
		$visit_mode = in_array($data['vc'] ?? '', ['0', '1'], true) ? $data['vc'] : '';
		$sections = self::visit_sections(is_array($data['vs'] ?? null) ? $data['vs'] : []);
		return ['pr' => Vachr_Appointment_Util::record_ids($data['pr'] ?? []), 'sv' => Vachr_Appointment_Util::record_ids($data['sv'] ?? []), 'visit_card' => self::visit_card_enabled($visit_mode) && in_array(true, $sections, true), 'visit_sections' => $sections];
	}

	/** An explicit shortcode value overrides the site-wide default. */
	public static function visit_card_enabled($mode = '') {
		if ($mode === '1') return true;
		if ($mode === '0') return false;
		return (bool) get_option(self::VISIT_CARD_OPTION, 1);
	}

	/** Per-section defaults and signed shortcode overrides. */
	public static function visit_sections(array $modes = []) {
		$sections = [];
		foreach (['attendance', 'cooperation', 'reliability', 'visit_note'] as $name) {
			$mode = $modes[$name] ?? '';
			$sections[$name] = $mode === '1' ? true : ($mode === '0' ? false : (bool) get_option('vachr_appointment_desk_' . $name, 1));
		}
		return $sections;
	}

	private static $scope = null;

	public static function permission($req) {
		self::$scope = self::verify_token((string) $req->get_header(self::HEADER));
		return self::$scope !== null;
	}

	/** Provider may be used by this token (empty provider scope = every provider). */
	private static function provider_allowed($provider_id) {
		return !self::$scope['pr'] || in_array((int) $provider_id, self::$scope['pr'], true);
	}

	private static function service_allowed($service_id) {
		return !self::$scope['sv'] || in_array((int) $service_id, self::$scope['sv'], true);
	}

	/* ------------------------------------------------------------------
	 * Shortcode
	 * ---------------------------------------------------------------- */

	private static function notice($text) {
		return '<p class="vachr-desk-notice">' . esc_html($text) . '</p>';
	}

	public static function shortcode($atts) {
		$atts = shortcode_atts(['provider' => 0, 'service' => 0, 'language' => '', 'currency' => '', 'visit_card' => '', 'visit_attendance' => '', 'visit_cooperation' => '', 'visit_reliability' => '', 'visit_note' => ''], $atts, 'vachr_appointment_desk');
		$visit_mode = in_array((string) $atts['visit_card'], ['0', '1'], true) ? (string) $atts['visit_card'] : '';
		$section_modes = [];
		foreach (['attendance' => 'visit_attendance', 'cooperation' => 'visit_cooperation', 'reliability' => 'visit_reliability', 'visit_note' => 'visit_note'] as $name => $attribute) {
			$section_modes[$name] = in_array((string) $atts[$attribute], ['0', '1'], true) ? (string) $atts[$attribute] : '';
		}
		$sections = self::visit_sections($section_modes);
		$post = get_post();
		$staff = Vachr_Appointment_Staff::can();
		$protected = $post && $post->post_password !== '' && !post_password_required($post);
		if (!$post || (!$staff && !$protected)) {
			return $post && $post->post_password === ''
				? self::notice(__('Protect this page with a password (Visibility > Password protected) or log in as appointment staff to use the reception desk.', 'vachr-appointments'))
				: self::notice(__('You are not allowed to use the reception desk.', 'vachr-appointments'));
		}
		nocache_headers();

		$language = Vachr_Appointment_Util::lang_code($atts['language']) ?: Vachr_Appointment_Util::lang_code(determine_locale());
		$provider_filter = Vachr_Appointment_Util::record_ids($atts['provider']);
		$service_filter = Vachr_Appointment_Util::record_ids($atts['service']);
		$providers = [];
		foreach (Vachr_Appointment_Data::providers(true) as $provider) {
			if ($provider_filter && !in_array($provider['id'], $provider_filter, true)) continue;
			$services = [];
			foreach (Vachr_Appointment_Data::services(true) as $service) {
				if ($service_filter && !in_array($service['id'], $service_filter, true)) continue;
				$offer = Vachr_Appointment_Data::offer($provider, $service);
				if (!$offer) continue;
				$currency = Vachr_Appointment_Data::resolve_currency($offer, $atts['currency']);
				$services[] = [
					'id' => (int) $service['id'],
					'label' => Vachr_Appointment_Util::text($service, $language),
					'duration' => (int) $offer['duration'],
					'price' => (float) ($offer['prices'][$currency] ?? 0),
					'currency' => $currency,
					'methods' => Vachr_Appointment_Booking::allowed_methods($provider, true, $currency),
				];
			}
			if (!$services) continue;
			$providers[] = ['id' => (int) $provider['id'], 'name' => Vachr_Appointment_Util::text($provider, $language), 'step' => max(5, (int) $provider['step_minutes']), 'services' => $services];
		}
		if (!$providers) return self::notice(__('No bookable services found. Add a provider with at least one service and working hours.', 'vachr-appointments'));

		self::register_assets();
		wp_enqueue_style('vachr-appointments-desk');
		wp_enqueue_script('vachr-appointments-desk');
		$payload = [
			'restUrl' => esc_url_raw(rest_url('vachr-appointments/v1/')),
			'token' => self::make_token($post, array_column($providers, 'id'), $service_filter, $visit_mode, $section_modes),
			'visitCard' => self::visit_card_enabled($visit_mode) && in_array(true, $sections, true),
			'header' => 'X-Vachr-Desk',
			'language' => $language,
			'currency' => strtoupper((string) $atts['currency']),
			'locale' => str_replace('_', '-', $language !== '' ? $language : determine_locale()),
			'weekStart' => (int) get_option('start_of_week', 1),
			'providers' => $providers,
			'i18n' => Vachr_Appointment_Util::in_language($language, static function () { return self::strings(); }),
		];
		return '<div class="vachr-desk" style="' . esc_attr(Vachr_Appointment_Settings::appearance_style()) . '" data-config="' . esc_attr(wp_json_encode($payload)) . '"></div>';
	}

	private static function strings() {
		return [
			'provider' => __('Provider', 'vachr-appointments'),
			'service' => __('Service', 'vachr-appointments'),
			'today' => __('Today', 'vachr-appointments'),
			'prev' => __('Previous week', 'vachr-appointments'),
			'next' => __('Next week', 'vachr-appointments'),
			'delay' => __('Delay', 'vachr-appointments'),
			'delayTitle' => __('Provider delay', 'vachr-appointments'),
			'delayActive' => __('Delay %d min', 'vachr-appointments'),
			'delayMinutes' => __('Delay in minutes', 'vachr-appointments'),
			'delayHint' => __('The next minutes of the calendar are blocked for new bookings. Following reservations that are really pushed back (until a free gap absorbs the delay) can be notified.', 'vachr-appointments'),
			'delayNotify' => __('Notify the next', 'vachr-appointments'),
			'delayAll' => __('All', 'vachr-appointments'),
			'delaySend' => __('Send an email to the customers', 'vachr-appointments'),
			'delaySet' => __('Set delay', 'vachr-appointments'),
			'delayClear' => __('Clear delay', 'vachr-appointments'),
			'delaySaved' => __('Delay %d min set.', 'vachr-appointments'),
			'delayCleared' => __('Delay cleared.', 'vachr-appointments'),
			'delayAffected' => __('Reservations pushed back: %d.', 'vachr-appointments'),
			'delayEmailed' => __('Emails sent: %d.', 'vachr-appointments'),
			'delayNoEmail' => __('Without an email: %d.', 'vachr-appointments'),
			'cancelDays' => __('Cancel day', 'vachr-appointments'),
			'cancelDaysTitle' => __('Cancel reservations', 'vachr-appointments'),
			'cancelDaysHint' => __('Cancels all open reservations of this provider for the chosen day or range of days (e.g. when the provider is ill). Paid reservations are cancelled too; refunds are not made automatically.', 'vachr-appointments'),
			'cancelClosed' => __('The calendar is closed for this period, so nothing can be booked and the waiting list sends nothing. You can reopen it below, under Closed days.', 'vachr-appointments'),
			'reopenDay' => __('Reopen day', 'vachr-appointments'),
			'closedTitle' => __('Closed days', 'vachr-appointments'),
			'closedReopen' => __('Reopen', 'vachr-appointments'),
			'closedOffer' => __('Ask the customers to confirm their cancelled reservation (the time is held for them)', 'vachr-appointments'),
			'closedOfferHours' => __('Hours to confirm', 'vachr-appointments'),
			'closedOffered' => __('Confirmation requests sent: %d.', 'vachr-appointments'),
			'restorePending' => __('Awaiting customer confirmation', 'vachr-appointments'),
			'closedReopened' => __('The calendar was reopened.', 'vachr-appointments'),
			'cancelFrom' => __('From', 'vachr-appointments'),
			'cancelTo' => __('To', 'vachr-appointments'),
			'cancelMessage' => __('Explanation for the customers (optional)', 'vachr-appointments'),
			'cancelSend' => __('Send an email to the customers', 'vachr-appointments'),
			'cancelSubmit' => __('Cancel reservations', 'vachr-appointments'),
			'cancelConfirm' => __('Really cancel all open reservations in this period?', 'vachr-appointments'),
			'cancelDone' => __('Reservations cancelled: %d.', 'vachr-appointments'),
			'prevDay' =>__('Previous day', 'vachr-appointments'),
			'nextDay' => __('Next day', 'vachr-appointments'),
			'prevMonth' => __('Previous month', 'vachr-appointments'),
			'nextMonth' => __('Next month', 'vachr-appointments'),
			'view' => __('View', 'vachr-appointments'),
			'viewDay' => __('Day', 'vachr-appointments'),
			'viewWeek' => __('Week', 'vachr-appointments'),
			'viewMonth' => __('Month', 'vachr-appointments'),
			'date' => __('Date', 'vachr-appointments'),
			'noWork' => __('No working hours on this day.', 'vachr-appointments'),
			'noBookings' => __('No reservations yet.', 'vachr-appointments'),
			'freeTimes' => __('Free times', 'vachr-appointments'),
			'overrideTimes' => __('Available with sequence override', 'vachr-appointments'),
			'overrideWarning' => __('Warning: this time does not match the provider’s service sequence. Confirm to book it anyway.', 'vachr-appointments'),
			'overrideConfirm' => __('I understand and want to override the service sequence.', 'vachr-appointments'),
			'paid' => __('Paid', 'vachr-appointments'),
			'delete' => __('Delete reservation', 'vachr-appointments'),
			'time' => __('Time', 'vachr-appointments'),
			'noFree' => __('No free times on this day.', 'vachr-appointments'),
			'manualTime' => __('Enter the exact time manually', 'vachr-appointments'),
			'edit' => __('Edit', 'vachr-appointments'),
			'editTitle' => __('Edit reservation', 'vachr-appointments'),
			'firstName' => __('First name', 'vachr-appointments'),
			'lastName' => __('Last name', 'vachr-appointments'),
			'cancelBooking' =>__('Cancel reservation', 'vachr-appointments'),
			'confirmDelete' => __('Delete this unpaid reservation?', 'vachr-appointments'),
			'confirmCancel' => __('Cancel this paid reservation? The payment is not refunded automatically.', 'vachr-appointments'),
			'confirmCancelDeposit' => __('Cancel this reservation? Any payment must be refunded manually.', 'vachr-appointments'),
			'partiallyPaid' => __('Partially paid', 'vachr-appointments'),
			'bookings' => __('reservations', 'vachr-appointments'),
			'loading' => __('Loading…', 'vachr-appointments'),
			'loadError' => __('The calendar could not be loaded. Reload the page.', 'vachr-appointments'),
			'free' => __('Free', 'vachr-appointments'),
			'hint' => __('Click a free time to book it. You do not have to enter a name.', 'vachr-appointments'),
			'bookTitle' => __('Quick reservation', 'vachr-appointments'),
			'name' => __('Name (optional)', 'vachr-appointments'),
			'email' => __('Email (optional)', 'vachr-appointments'),
			'contactSearch' => __('Find a customer (name, email or phone)', 'vachr-appointments') . ' / ' . __('External system ID', 'vachr-appointments'),
			'contactNone' => __('No customer found', 'vachr-appointments'),
			'contactClear' => __('Remove the selected customer', 'vachr-appointments'),
			'notifyCustomer' => __('Send a confirmation email to the customer', 'vachr-appointments'),
			'phone' => __('Phone (optional)', 'vachr-appointments'),
			'visitCard' => __('Customer and visit', 'vachr-appointments'),
			'attendance' => __('Attendance', 'vachr-appointments'),
			'attendanceOptions' => [
				'' => __('Not recorded', 'vachr-appointments'),
				'on_time' => __('Arrived on time', 'vachr-appointments'),
				'late' => __('Arrived late', 'vachr-appointments'),
				'no_show' => __('Did not attend', 'vachr-appointments'),
				'excused' => __('Absence excused', 'vachr-appointments'),
			],
			'cooperation' => __('Cooperation', 'vachr-appointments'),
			'cooperationOptions' => ['' => __('Not assessed', 'vachr-appointments'), 'difficult' => __('Difficult cooperation', 'vachr-appointments'), 'normal' => __('Normal cooperation', 'vachr-appointments'), 'excellent' => __('Excellent cooperation', 'vachr-appointments')],
			'reliability' => __('Reliability (manual assessment)', 'vachr-appointments'),
			'reliabilityOptions' => ['' => __('Not assessed', 'vachr-appointments'), 'unreliable' => __('Unreliable', 'vachr-appointments'), 'normal' => __('Normal reliability', 'vachr-appointments'), 'reliable' => __('Reliable', 'vachr-appointments')],
			'externalId' => __('External system ID', 'vachr-appointments'),
			'visitNoCustomer' => __('This reservation is not linked to a customer card.', 'vachr-appointments'),
			'visitSave' => __('Save visit and assessment', 'vachr-appointments'),
			'visitSaved' => __('Visit and assessment saved.', 'vachr-appointments'),
			'visitHint' => __('Attendance is recorded for this reservation. Assessments apply to the customer card.', 'vachr-appointments'),
			'visitNote' => __('Internal visit note', 'vachr-appointments'),
			'visitNoteHint' => __('This note is for staff and is saved with this reservation.', 'vachr-appointments'),
			'language' => __('Language', 'vachr-appointments'),
			'note' => __('Note', 'vachr-appointments'),
			'payment' => __('Payment method', 'vachr-appointments'),
			'methods' => [
				'bank' => __('Bank transfer', 'vachr-appointments'),
				'cash' => __('Cash on the spot', 'vachr-appointments'),
			],
			'price' => __('Price', 'vachr-appointments'),
			'minutes' => __('min', 'vachr-appointments'),
			'save' => __('Reserve', 'vachr-appointments'),
			'cancel' => __('Cancel', 'vachr-appointments'),
			'close' => __('Close', 'vachr-appointments'),
			'saving' => __('Saving…', 'vachr-appointments'),
			'overtime' => __('Overtime', 'vachr-appointments'),
			'awaiting' => __('Awaiting approval', 'vachr-appointments'),
			'pending' => __('Pending payment', 'vachr-appointments'),
			'walkIn' => __('Walk-in', 'vachr-appointments'),
			'errors' => [
				'slot_taken' => __('This time was just taken. The calendar was refreshed.', 'vachr-appointments'),
				'invalid_date' => __('Choose a valid date range (at most 90 days).', 'vachr-appointments'),
				'invalid_email' => __('Enter a valid email address.', 'vachr-appointments'),
				'invalid_phone' => __('Enter a valid phone number with the country calling code, for example +420.', 'vachr-appointments'),
				'invalid_payment' => __('Choose a payment method.', 'vachr-appointments'),
				'service_not_found' => __('The service is not available.', 'vachr-appointments'),
				'paid' => __('A paid reservation cannot be deleted. Cancel it instead.', 'vachr-appointments'),
				'unpaid' => __('Only a paid reservation can be cancelled. Delete it instead.', 'vachr-appointments'),
				'not_found' => __('The reservation was not found.', 'vachr-appointments'),
				'invalid_slot' => __('Choose a valid date and time.', 'vachr-appointments'),
				'paid_price' => __('The reservation is paid and the new service has a different price. Cancel it and book again.', 'vachr-appointments'),
				'generic' =>__('The reservation could not be saved. Please try again.', 'vachr-appointments'),
			],
		];
	}

	/* ------------------------------------------------------------------
	 * REST
	 * ---------------------------------------------------------------- */

	private static function respond($data, $status = 200) {
		$response = new WP_REST_Response($data, $status);
		$response->header('Cache-Control', 'no-store, max-age=0');
		return $response;
	}

	/** Reservations and free start times of one provider for seven days starting at "start". */
	public static function rest_week($req) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$provider_id = (int) $req->get_param('provider_id');
		$provider = self::provider_allowed($provider_id) ? Vachr_Appointment_Data::get_provider($provider_id) : null;
		if (!$provider || $provider['status'] !== 'active') return self::respond(['error' => 'service_not_found'], 404);
		$service_id = (int) $req->get_param('service_id');
		$service = self::service_allowed($service_id) ? Vachr_Appointment_Data::get_service($service_id) : null;
		$offer = $service ? Vachr_Appointment_Data::offer($provider, $service) : null;
		$first = Vachr_Appointment_Util::valid_date(sanitize_text_field((string) $req->get_param('start')));
		if (!$offer || !$first) return self::respond(['error' => !$first ? 'invalid_date' : 'service_not_found'], !$first ? 400 : 404);
		$from = $first->format('Y-m-d');
		$span = max(1, min(42, (int) ($req->get_param('days') ?: 7)));
		$to = $first->modify('+' . ($span - 1) . ' days')->format('Y-m-d');

		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT id, appt_date, start_time, end_time, service_name, status, is_overtime, customer_name, customer_lastname, customer_email, customer_phone, language, note, service_id, total_price, currency, payment_status, amount_paid, deposit_amount
			 FROM {$t['reservations']}
			 WHERE provider_id = %d AND appt_date BETWEEN %s AND %s AND status <> 'cancelled'
			 AND NOT (status = 'pending' AND ((deposit_amount > 0 AND deposit_expires_at IS NOT NULL AND deposit_expires_at <= UTC_TIMESTAMP()) OR (deposit_amount = 0 AND payment_method = 'online' AND created_at < (NOW() - INTERVAL %d SECOND))))
			 ORDER BY appt_date, start_time",
			$provider_id, $from, $to, Vachr_Appointment_Engine::HOLD_SECONDS
		), ARRAY_A) ?: [];
		$busy = Vachr_Appointment_Engine::busy($provider_id, $from, $to);

		$days = [];
		for ($d = $first; $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
			$ymd = $d->format('Y-m-d');
			$day_busy = $busy[$ymd] ?? [];
			$starts = self::future_only(Vachr_Appointment_Engine::day_starts($provider, $offer, $ymd, $day_busy, true, true), $ymd);
			$without_sequence = self::future_only(Vachr_Appointment_Engine::day_starts($provider, $offer, $ymd, $day_busy, true, true, true), $ymd);
			$days[] = ['date' => $ymd, 'free' => array_map('intval', $starts), 'sequence_override' => array_values(array_map('intval', array_diff($without_sequence, $starts))), 'bookings' => []];
		}
		foreach ($rows as $r) {
			foreach ($days as &$day) {
				if ($day['date'] !== $r['appt_date']) continue;
				$day['bookings'][] = [
					'id' => (int) $r['id'],
					'start' => Vachr_Appointment_Util::to_minutes($r['start_time']),
					'end' => Vachr_Appointment_Util::to_minutes($r['end_time']),
					'service' => (string) $r['service_name'],
					'name' => trim($r['customer_name'] . ' ' . $r['customer_lastname']),
					'service_id' => (int) $r['service_id'],
					'first' => (string) $r['customer_name'],
					'last' => (string) $r['customer_lastname'],
					'email' => (string) $r['customer_email'],
					'phone' => (string) $r['customer_phone'],
						'language' => strtoupper((string) $r['language']),
					'note' => (string) $r['note'],
					'status' => (string) $r['status'],
					'overtime' => (bool) $r['is_overtime'],
					'price' => (float) $r['total_price'],
					'currency' => (string) $r['currency'],
					'paid' => $r['payment_status'] === 'paid',
					'partially_paid' => $r['payment_status'] !== 'paid' && (float) $r['amount_paid'] > 0,
					'cancel_only' => (float) $r['deposit_amount'] > 0,
				];
			}
			unset($day);
		}
		return self::respond(['days' => $days, 'duration' => (int) $offer['duration'], 'delay' => Vachr_Appointment_Delay::current($provider_id), 'closed' => Vachr_Appointment_Cancellation::closed_ranges($provider)]);
	}

	/** Drops start times that have already passed when the day is today. */
	private static function future_only(array $starts, $ymd) {
		$now = new DateTimeImmutable('now', wp_timezone());
		if ($now->format('Y-m-d') !== $ymd) return $starts;
		$minute = (int) $now->format('G') * 60 + (int) $now->format('i');
		return array_values(array_filter($starts, static function ($s) use ($minute) { return (int) $s > $minute; }));
	}

	/** Sets or clears today's delay of a provider and optionally emails the customers it pushes back. */
	public static function rest_delay($req) {
		$data = $req->get_json_params();
		if (!is_array($data)) $data = [];
		$provider_id = (int) ($data['provider_id'] ?? 0);
		$provider = self::provider_allowed($provider_id) ? Vachr_Appointment_Data::get_provider($provider_id) : null;
		if (!$provider || $provider['status'] !== 'active') return self::respond(['error' => 'service_not_found'], 404);
		$result = Vachr_Appointment_Delay::set($provider, (int) ($data['minutes'] ?? 0), max(0, (int) ($data['count'] ?? 0)), !empty($data['email']));
		if (!empty($result['error'])) return self::respond(['error' => 'generic'], 500);
		return self::respond($result + ['ok' => true]);
	}

	/** Cancels all open reservations of a provider for a day or a range of days, optionally emailing the customers with a message. */
	public static function rest_cancel_range($req) {
		$data = $req->get_json_params();
		if (!is_array($data)) $data = [];
		$provider_id = (int) ($data['provider_id'] ?? 0);
		$provider = self::provider_allowed($provider_id) ? Vachr_Appointment_Data::get_provider($provider_id) : null;
		if (!$provider || $provider['status'] !== 'active') return self::respond(['error' => 'service_not_found'], 404);
		$from = Vachr_Appointment_Util::valid_date(sanitize_text_field((string) ($data['from'] ?? '')));
		$to = Vachr_Appointment_Util::valid_date(sanitize_text_field((string) ($data['to'] ?? ''))) ?: $from;
		if (!$from || !$to || $to < $from || $from->modify('+90 days') < $to) return self::respond(['error' => 'invalid_date'], 400);
		$message = mb_substr(sanitize_textarea_field((string) ($data['message'] ?? '')), 0, 2000);
		$result = Vachr_Appointment_Cancellation::cancel_range($provider, $from->format('Y-m-d'), $to->format('Y-m-d'), $message, !empty($data['email']));
		return self::respond($result + ['ok' => true]);
	}

	/** Reopens the calendar of a provider: removes one whole-day closure (as listed in the week response). */
	public static function rest_reopen($req) {
		$data = $req->get_json_params();
		if (!is_array($data)) $data = [];
		$provider_id = (int) ($data['provider_id'] ?? 0);
		$provider = self::provider_allowed($provider_id) ? Vachr_Appointment_Data::get_provider($provider_id) : null;
		if (!$provider || $provider['status'] !== 'active') return self::respond(['error' => 'service_not_found'], 404);
		$line = sanitize_text_field((string) ($data['line'] ?? ''));
		$known = array_column(Vachr_Appointment_Cancellation::closed_ranges($provider), 'line');
		if (!in_array($line, $known, true) || ($result = Vachr_Appointment_Cancellation::reopen($provider, $line, max(0, (int) ($data['offer_hours'] ?? 0)))) === false) return self::respond(['error' => 'not_found'], 404);
		return self::respond($result + ['ok' => true]);
	}

	/** Reservation of this desk's scope, or null. */
	private static function scoped_booking($req) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$id = absint($req->get_param('id'));
		$b = $id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['reservations']} WHERE id = %d", $id), ARRAY_A) : null;
		return $b && self::provider_allowed($b['provider_id']) ? $b : null;
	}

	/** Read and update visit data only through a reservation in this desk's scope. */
	public static function rest_visit($req) {
		if (empty(self::$scope['visit_card'])) return self::respond(['error' => 'not_found'], 404);
		$b = self::scoped_booking($req);
		if (!$b || !self::service_allowed($b['service_id'])) return self::respond(['error' => 'not_found'], 404);
		$c = !empty($b['customer_id']) ? Vachr_Appointment_Customers::get((int) $b['customer_id']) : null;
		$sections = self::$scope['visit_sections'];
		$customer = $c ? ['id' => (int) $c['id'], 'external_id' => (string) $c['external_id']] : null;
		if ($c && $sections['cooperation']) $customer['cooperation'] = (string) $c['cooperation'];
		if ($c && $sections['reliability']) $customer['reliability'] = (string) $c['reliability'];
		$result = ['sections' => $sections, 'customer' => $customer];
		if ($sections['attendance']) $result['attendance'] = (string) ($b['attendance'] ?? '');
		if ($sections['visit_note']) $result['visit_note'] = (string) ($b['visit_note'] ?? '');
		return self::respond($result);
	}

	public static function rest_save_visit($req) {
		global $wpdb;
		if (empty(self::$scope['visit_card'])) return self::respond(['error' => 'not_found'], 404);
		$b = self::scoped_booking($req);
		if (!$b || !self::service_allowed($b['service_id'])) return self::respond(['error' => 'not_found'], 404);
		$data = $req->get_json_params();
		if (!is_array($data) || !isset($data['customer_id']) || !is_numeric($data['customer_id'])) return self::respond(['error' => 'generic'], 400);
		$sections = self::$scope['visit_sections'];
		$reservation_values = [];
		$customer_values = [];
		$allowed = ['attendance' => ['', 'on_time', 'late', 'no_show', 'excused'], 'cooperation' => ['', 'difficult', 'normal', 'excellent'], 'reliability' => ['', 'unreliable', 'normal', 'reliable']];
		foreach ($allowed as $field => $values) {
			if (!$sections[$field] || ($field !== 'attendance' && empty($b['customer_id']))) continue;
			if (!is_string($data[$field] ?? null) || !in_array($data[$field], $values, true)) return self::respond(['error' => 'generic'], 400);
			if ($field === 'attendance') $reservation_values[$field] = $data[$field];
			else $customer_values[$field] = $data[$field];
		}
		if ($sections['visit_note']) {
			if (!is_string($data['visit_note'] ?? null)) return self::respond(['error' => 'generic'], 400);
			$reservation_values['visit_note'] = mb_substr(sanitize_textarea_field($data['visit_note']), 0, 4000);
		}
		$t = Vachr_Appointment_DB::tables();
		$wpdb->query('START TRANSACTION');
		$table = esc_sql($t['reservations']);
		$locked = $wpdb->get_row($wpdb->prepare("SELECT customer_id, provider_id, service_id FROM {$table} WHERE id = %d FOR UPDATE", (int) $b['id']), ARRAY_A);
		if (!$locked || !self::provider_allowed($locked['provider_id']) || !self::service_allowed($locked['service_id']) || (int) $locked['customer_id'] !== (int) $data['customer_id']) {
			$wpdb->query('ROLLBACK');
			return self::respond(['error' => 'not_found'], 404);
		}
		$saved = $reservation_values ? $wpdb->update($t['reservations'], $reservation_values, ['id' => (int) $b['id']]) : true;
		$customer_saved = true;
		if (!empty($locked['customer_id']) && $customer_values) $customer_saved = $wpdb->update($t['customers'], $customer_values, ['id' => (int) $locked['customer_id']]);
		if ($saved === false || $customer_saved === false) {
			$wpdb->query('ROLLBACK');
			return self::respond(['error' => 'generic'], 500);
		}
		$wpdb->query('COMMIT');
		return self::respond(['ok' => true]);
	}

	/** Deletes a reservation that has not been paid. */
	public static function rest_delete($req) {
		global $wpdb;
		$b = self::scoped_booking($req);
		if (!$b) return self::respond(['error' => 'not_found'], 404);
		if ($b['payment_status'] === 'paid' || (float) ($b['amount_paid'] ?? 0) > 0 || (float) ($b['deposit_amount'] ?? 0) > 0) return self::respond(['error' => 'paid'], 409);
		$lock = 'vachr_appointment_' . (int) $b['provider_id'];
		if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) return self::respond(['error' => 'generic'], 503);
		try {
			$b = self::scoped_booking($req);
			if (!$b) return self::respond(['error' => 'not_found'], 404);
			if ($b['payment_status'] === 'paid' || (float) ($b['amount_paid'] ?? 0) > 0 || (float) ($b['deposit_amount'] ?? 0) > 0) return self::respond(['error' => 'paid'], 409);
			$wpdb->delete(Vachr_Appointment_DB::tables()['reservations'], ['id' => (int) $b['id']]);
		} finally {
			$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
		if ($b['status'] !== 'cancelled') Vachr_Appointment_Waitlist::reservation_freed($b);
		return self::respond(['ok' => true]);
	}

	/** Offer (provider + service) a reservation may be moved to, or null. The provider of the reservation never changes. */
	private static function edit_offer(array $b, $service_id) {
		if (!self::service_allowed($service_id)) return null;
		$provider = Vachr_Appointment_Data::get_provider((int) $b['provider_id']);
		$service = Vachr_Appointment_Data::get_service($service_id);
		if (!$provider || $provider['status'] !== 'active' || !$service) return null;
		$offer = Vachr_Appointment_Data::offer($provider, $service);
		return $offer ? [$provider, $service, $offer] : null;
	}

	/** Free start times for an existing reservation on a day, ignoring the reservation itself. */
	public static function rest_slots($req) {
		$b = self::scoped_booking($req);
		if (!$b) return self::respond(['error' => 'not_found'], 404);
		$first = Vachr_Appointment_Util::valid_date(sanitize_text_field((string) $req->get_param('date')));
		if (!$first) return self::respond(['error' => 'invalid_date'], 400);
		$target = self::edit_offer($b, (int) $req->get_param('service_id'));
		if (!$target) return self::respond(['error' => 'service_not_found'], 404);
		[$provider, , $offer] = $target;
		$ymd = $first->format('Y-m-d');
		$busy = Vachr_Appointment_Engine::busy((int) $b['provider_id'], $ymd, $ymd, (int) $b['id'])[$ymd] ?? [];
		return self::respond(['free' => array_map('intval', self::future_only(Vachr_Appointment_Engine::day_starts($provider, $offer, $ymd, $busy, true, true), $ymd))]);
	}

	/** Moves a reservation to another service and/or time when that time is free. Returns an error code or null. */
	private static function reschedule(array $b, array $data, &$changed) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$service_id = (int) ($data['service_id'] ?? $b['service_id']);
		$date = sanitize_text_field((string) ($data['date'] ?? $b['appt_date']));
		$start_text = sanitize_text_field((string) ($data['start'] ?? substr($b['start_time'], 0, 5)));
		if (!Vachr_Appointment_Util::valid_date($date) || !preg_match('/^\d{1,2}:\d{2}$/', $start_text)) return 'invalid_slot';
		$start = Vachr_Appointment_Util::to_minutes($start_text);
		if ($service_id === (int) $b['service_id'] && $date === $b['appt_date'] && $start === Vachr_Appointment_Util::to_minutes($b['start_time'])) return null;
		if ((float) ($b['deposit_amount'] ?? 0) > 0 && $service_id !== (int) $b['service_id']) return 'paid_price';
		$target = self::edit_offer($b, $service_id);
		if (!$target) return 'service_not_found';
		[$provider, $service, $offer] = $target;

		$lock = 'vachr_appointment_' . (int) $provider['id'];
		if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) return 'busy';
		try {
			$current = Vachr_Appointment_Booking::reservation((int) $b['id']);
			if (!$current || $current['status'] !== $b['status'] || (int) $current['provider_id'] !== (int) $provider['id']) return 'busy';
			$b = $current;
			$manual = !empty($data['manual']);
			$busy = Vachr_Appointment_Engine::busy((int) $provider['id'], $date, $date, (int) $b['id'], !$manual)[$date] ?? [];
			if ($manual) {
				// Staff picks an exact minute: the opening hours and the time grid are not applied, but it must not overlap another reservation.
				$block = (int) $offer['duration'] + (int) $offer['buffer'] + (int) $provider['gap_minutes'];
				if ($date < wp_date('Y-m-d') || $start + (int) $offer['duration'] > 1440) return 'invalid_slot';
				foreach ($busy as [$bs, $be]) {
					if ($start < $be && $bs < $start + $block) return 'slot_taken';
				}
				if (!Vachr_Appointment_Engine::sequence_allowed($provider, $offer, $start, $busy)) return 'slot_taken';
			} elseif (!in_array($start, Vachr_Appointment_Engine::day_starts($provider, $offer, $date, $busy, true, true), true)) {
				return 'slot_taken';
			}
			$currency = Vachr_Appointment_Data::resolve_currency($offer, $b['currency']);
			$is_overtime = Vachr_Appointment_Engine::is_overtime_start($provider, $date, $start, (int) $offer['duration']);
			$fee = $is_overtime ? Vachr_Appointment_Data::overtime_surcharge($provider, $offer, $currency, $date, $start, $busy) : 0;
			$total = round((float) ($offer['prices'][$currency] ?? 0) + $fee, 2);
			$paid = $b['payment_status'] === 'paid' || (float) ($b['amount_paid'] ?? 0) > 0 || (float) ($b['deposit_amount'] ?? 0) > 0;
			if ($paid && ($currency !== $b['currency'] || abs($total - (float) $b['total_price']) > 0.001)) return 'paid_price';
			$row = [
				'service_id' => (int) $service['id'],
				'service_name' => mb_substr(Vachr_Appointment_Util::text($service, (string) $b['language']), 0, 190),
				'appt_date' => $date,
				'start_time' => Vachr_Appointment_Util::minutes_to_time($start),
				'end_time' => Vachr_Appointment_Util::minutes_to_time($start + (int) $offer['duration']),
				'buffer_minutes' => (int) $offer['buffer'] + (int) $provider['gap_minutes'],
				'is_overtime' => $is_overtime ? 1 : 0,
				'overtime_fee' => $fee,
			];
			if ((float) ($b['deposit_amount'] ?? 0) > 0 && $b['status'] === 'pending' && !empty($b['deposit_expires_at'])) {
				$new_start = new DateTimeImmutable($date . ' ' . Vachr_Appointment_Util::minutes_to_time($start), wp_timezone());
				$row['deposit_expires_at'] = gmdate('Y-m-d H:i:s', min(strtotime($b['deposit_expires_at'] . ' UTC'), $new_start->getTimestamp()));
			}
			if (!$paid) {
				$method = (string) $b['payment_method'];
				if ($total > 0) {
					$allowed = Vachr_Appointment_Booking::allowed_methods($provider, true, $currency);
					if (!in_array($method, $allowed, true)) $method = in_array('cash', $allowed, true) ? 'cash' : (string) ($allowed[0] ?? '');
					if ($method === '') return 'invalid_payment';
				} else {
					$method = '';
				}
				$row += ['total_price' => $total, 'currency' => $currency, 'payment_method' => $method];
				if (in_array($b['payment_status'], ['none', 'unpaid'], true)) $row['payment_status'] = $total > 0 ? 'unpaid' : 'none';
			}
			if ($wpdb->update($t['reservations'], $row, ['id' => (int) $b['id']]) === false) return 'generic';
		} finally {
			$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
		$changed = true;
		Vachr_Appointment_Waitlist::reservation_freed($b);
		return null;
	}

	/** Edits a reservation: contact details, note and (when the new time is free) the service and the time. */
	public static function rest_update($req) {
		global $wpdb;
		$b = self::scoped_booking($req);
		if (!$b) return self::respond(['error' => 'not_found'], 404);
		$data = $req->get_json_params();
		if (!is_array($data)) $data = [];
		$text = static function ($key, $max = 190) use ($data) {
			return mb_substr(sanitize_text_field((string) ($data[$key] ?? '')), 0, $max);
		};
		$email = sanitize_email((string) ($data['email'] ?? ''));
		if ($email !== '' && !is_email($email)) return self::respond(['error' => 'invalid_email'], 400);
		$raw_phone = $text('phone', 64);
		$phone = Vachr_Appointment_Countries::normalize_phone($raw_phone);
		if ($phone === null) return self::respond(['error' => 'invalid_phone'], 400);
		$changed = false;
		if ($b['status'] !== 'cancelled' && ($error = self::reschedule($b, $data, $changed))) return self::respond(['error' => $error], in_array($error, ['slot_taken', 'paid_price'], true) ? 409 : 400);
		$wpdb->update(Vachr_Appointment_DB::tables()['reservations'], [
			'customer_name' => $text('first'),
			'customer_lastname' => $text('last'),
			'customer_email' => $email,
			'customer_phone' => $phone,
			'note' => mb_substr(sanitize_textarea_field((string) ($data['note'] ?? '')), 0, 2000),
		], ['id' => (int) $b['id']]);
		if ($changed && is_email($email) && !empty($data['notify'])) {
			$current = Vachr_Appointment_Booking::reservation((int) $b['id']);
			if ($current && $current['status'] === 'pending' && (float) ($current['deposit_amount'] ?? 0) > 0) Vachr_Appointment_Booking::send_deposit_request((int) $b['id']);
			else Vachr_Appointment_Booking::send_emails((int) $b['id'], true);
		}
		Vachr_Appointment_Webhooks::fire('booking_updated', (int) $b['id']);
		return self::respond(['ok' => true]);
	}

	/** Cancels a paid reservation (keeps the record; the refund is up to the owner). */
	public static function rest_cancel($req) {
		global $wpdb;
		$b = self::scoped_booking($req);
		if (!$b) return self::respond(['error' => 'not_found'], 404);
		if ($b['payment_status'] !== 'paid' && (float) ($b['amount_paid'] ?? 0) <= 0 && (float) ($b['deposit_amount'] ?? 0) <= 0) return self::respond(['error' => 'unpaid'], 409);
		if ($b['status'] === 'cancelled') return self::respond(['ok' => true]);
		$lock = 'vachr_appointment_' . (int) $b['provider_id'];
		if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) return self::respond(['error' => 'generic'], 503);
		try {
			$b = self::scoped_booking($req);
			if (!$b || $b['status'] === 'cancelled') return self::respond(['ok' => true]);
			$wpdb->update(Vachr_Appointment_DB::tables()['reservations'], ['status' => 'cancelled', 'approval_token_hash' => null, 'cancelled_at' => current_time('mysql'), 'cancel_fee' => 0], ['id' => (int) $b['id']]);
		} finally {
			$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
		Vachr_Appointment_Waitlist::reservation_freed($b);
		Vachr_Appointment_Webhooks::fire('booking_cancelled', (int) $b['id']);
		return self::respond(['ok' => true]);
	}

	/** Customer search for the quick reservation (at least two characters, a handful of results). */
	public static function rest_customers($req) {
		$q = trim((string) $req->get_param('q'));
		$items = [];
		if (mb_strlen($q) >= 2) {
			foreach (Vachr_Appointment_Customers::search($q, 10) as $c) {
				$name = trim($c['first_name'] . ' ' . $c['last_name']);
				$items[] = [
					'id' => (int) $c['id'],
					'name' => $name,
					'email' => (string) $c['email'],
					'phone' => (string) $c['phone'],
					'label' => implode(' · ', array_filter([$name, $c['email'], $c['phone'], $c['external_id']], 'strlen')),
				];
			}
		}
		return self::respond(['customers' => $items]);
	}

	/** One-click reservation: trusted staff booking without notification and without any contact detail. */
	public static function rest_book($req) {
		$data = $req->get_json_params();
		if (!is_array($data)) $data = [];
		$text = static function ($key, $max = 190) use ($data) {
			return mb_substr(sanitize_text_field((string) ($data[$key] ?? '')), 0, $max);
		};
		$provider_id = (int) ($data['provider_id'] ?? 0);
		$service_id = (int) ($data['service_id'] ?? 0);
		if (!self::provider_allowed($provider_id) || !self::service_allowed($service_id)) return self::respond(['error' => 'service_not_found'], 404);
		$offers = Vachr_Appointment_Data::offers_for_service($service_id, $provider_id);
		if (!$offers) return self::respond(['error' => 'service_not_found'], 404);
		$date = $text('date', 10);
		$start = $text('start', 5);
		if (!Vachr_Appointment_Util::valid_date($date) || !preg_match('/^\d{2}:\d{2}$/', $start)) return self::respond(['error' => 'invalid_slot'], 400);

		$language = Vachr_Appointment_Util::lang_code($text('language', 10)) ?: Vachr_Appointment_Util::lang_code(determine_locale());
		$name = $text('name');
		$lastname = '';
		$email = sanitize_email((string) ($data['email'] ?? ''));
		if ($email !== '' && !is_email($email)) return self::respond(['error' => 'invalid_email'], 400);
		$raw_phone = $text('phone', 64);
		// A contact picked from the customer database wins over the typed values: the booking is linked to that customer.
		$customer = !empty($data['customer_id']) ? Vachr_Appointment_Customers::get((int) $data['customer_id']) : null;
		if ($customer && empty($customer['archived_at'])) {
			$name = (string) $customer['first_name'];
			$lastname = (string) $customer['last_name'];
			if (is_email($customer['email']) && $email === '') $email = (string) $customer['email'];
			if ($raw_phone === '') $raw_phone = (string) $customer['phone'];
			$language = Vachr_Appointment_Util::lang_code($customer['language'] ?? '') ?: $language;
		} else {
			$customer = null;
		}
		if ($name === '' && $lastname === '') $name = Vachr_Appointment_Util::in_language($language, static function () { return __('Walk-in', 'vachr-appointments'); });
		$phone = Vachr_Appointment_Countries::normalize_phone($raw_phone);
		if ($phone === null) return self::respond(['error' => 'invalid_phone'], 400);
		$result = Vachr_Appointment_Booking::book_slot($offers, $date, Vachr_Appointment_Util::to_minutes($start), [
			'name' => $name,
			'lastname' => $lastname,
			'email' => $email,
			'phone' => $phone,
			'note' => mb_substr(sanitize_textarea_field((string) ($data['note'] ?? '')), 0, 2000),
			'staff' => true,
			'immediate' => true,
			'override_sequence' => !empty($data['override_sequence']),
			'customer_id' => $customer ? (int) $customer['id'] : 0,
			'notify' => is_email($email) && !empty($data['notify']),
		], $language, $text('currency', 3), $text('payment_method', 10), '[]', home_url('/'));
		return self::respond($result['body'], $result['status']);
	}
}
Vachr_Appointment_Desk::init();
// phpcs:enable
