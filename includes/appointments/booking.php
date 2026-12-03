<?php
/**
 * Public booking of the appointments module: REST routes, payment, e-mails and the receipt.
 *
 * Payment webhooks, CAPTCHA verification and bank QR generation are handled by this plugin.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

// Custom tables, queried directly on purpose.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
class Vachr_Appointment_Booking {
	public static function init() {
		add_action('rest_api_init', [__CLASS__, 'register_routes']);
		add_action('admin_post_vachr_appointment_receipt', [__CLASS__, 'handle_receipt']);
		add_action('admin_post_nopriv_vachr_appointment_receipt', [__CLASS__, 'handle_receipt']);
		add_action('admin_post_vachr_appointment_provider_decision', [__CLASS__, 'handle_provider_decision']);
		add_action('admin_post_nopriv_vachr_appointment_provider_decision', [__CLASS__, 'handle_provider_decision']);
		add_action('rest_api_init', [__CLASS__, 'register_payment_routes']);
		add_action('template_redirect', [__CLASS__, 'handle_paypal_return']);
	}

	private static function t() {
		return Vachr_Appointment_DB::tables();
	}

	/* ------------------------------------------------------------------
	 * REST API
	 * ---------------------------------------------------------------- */

	public static function register_routes() {
		register_rest_route('vachr-appointments/v1', '/appointments/days', ['methods' => 'GET', 'callback' => [__CLASS__, 'rest_days'], 'permission_callback' => '__return_true']);
		register_rest_route('vachr-appointments/v1', '/appointments/times', ['methods' => 'GET', 'callback' => [__CLASS__, 'rest_times'], 'permission_callback' => '__return_true']);
		register_rest_route('vachr-appointments/v1', '/appointments/captcha', [
			'methods' => 'GET',
			'callback' => static function () { return new WP_REST_Response(Vachr_Appointment_Captcha::generate(), 200); },
			'permission_callback' => '__return_true',
		]);
		register_rest_route('vachr-appointments/v1', '/appointments/book', ['methods' => 'POST', 'callback' => [__CLASS__, 'rest_book'], 'permission_callback' => '__return_true']);
	}

	public static function register_payment_routes() {
		register_rest_route('vachr-appointments/v1', '/payment/stripe/webhook', [
			'methods' => 'POST',
			'callback' => [__CLASS__, 'stripe_webhook'],
			'permission_callback' => '__return_true',
		]);
		register_rest_route('vachr-appointments/v1', '/payment/mollie/webhook', [
			'methods' => 'POST',
			'callback' => [__CLASS__, 'mollie_webhook'],
			'permission_callback' => '__return_true',
		]);
	}

	/** Webhook URL of a gateway; a provider with their own keys has a URL carrying their ID so the right keys verify it. */
	public static function webhook_url($gateway, $provider_id = 0) {
		$url = rest_url('vachr-appointments/v1/payment/' . $gateway . '/webhook');
		return $provider_id > 0 ? add_query_arg('provider', (int) $provider_id, $url) : $url;
	}

	/** The gateway keys a webhook request is verified with: the provider's own keys on a provider URL, otherwise the site-wide keys. */
	private static function webhook_gateway($request, $type) {
		$provider_id = (int) $request->get_param('provider');
		$gateway = $provider_id > 0 ? Vachr_Appointment_Util::online_gateway($provider_id) : [];
		if ($provider_id > 0) return ($gateway && $gateway['own'] && $gateway['type'] === $type) ? $gateway + ['provider_id' => $provider_id] : [];
		$key = trim((string) get_option($type === 'stripe' ? 'vachr_appointment_payment_stripe_secret_key' : 'vachr_appointment_payment_mollie_api_key', ''));
		if ($key === '' && $type === 'mollie') return [];
		return ['type' => $type, 'key' => $key, 'webhook_secret' => (string) get_option('vachr_appointment_payment_stripe_webhook_secret', ''), 'own' => false, 'provider_id' => 0];
	}

	/** A webhook on a provider URL may only settle that provider's own reservations. */
	private static function booking_matches_provider($booking_id, $provider_id) {
		if ($provider_id < 1) return true;
		$b = self::reservation($booking_id);
		return $b && (int) $b['provider_id'] === (int) $provider_id;
	}

	public static function stripe_webhook($request) {
		$payload = (string) $request->get_body();
		$gateway = self::webhook_gateway($request, 'stripe');
		$secret = $gateway ? (string) $gateway['webhook_secret'] : '';
		if ($secret === '') return new WP_REST_Response(['error' => 'webhook_secret_missing'], 400);
		if (!self::stripe_signature_is_valid($payload, (string) $request->get_header('stripe-signature'), $secret)) {
			return new WP_REST_Response(['error' => 'invalid_signature'], 400);
		}
		$event = json_decode($payload, true);
		if (!is_array($event) || empty($event['type'])) return new WP_REST_Response(['error' => 'invalid_payload'], 400);
		$type = sanitize_text_field((string) $event['type']);
		$object = $event['data']['object'] ?? null;
		if (!is_array($object)) return new WP_REST_Response(['error' => 'invalid_event_object'], 400);
		$metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
		$booking_id = (int) ($metadata['appt_booking_id'] ?? 0);
		if ($booking_id < 1 || !self::booking_matches_provider($booking_id, $gateway['provider_id'])) return new WP_REST_Response(['ok' => true, 'ignored' => true], 200);

		$is_checkout = in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true);
		if ($is_checkout && ($object['payment_status'] ?? '') === 'paid') {
			$state = 'paid';
			$amount = $object['amount_total'] ?? null;
			$reference = (string) ($object['payment_intent'] ?? $object['id'] ?? '');
		} elseif ($type === 'payment_intent.succeeded' && ($object['status'] ?? '') === 'succeeded') {
			$state = 'paid';
			$amount = $object['amount_received'] ?? null;
			$reference = (string) ($object['id'] ?? '');
		} elseif (in_array($type, ['checkout.session.expired', 'checkout.session.async_payment_failed', 'payment_intent.payment_failed'], true)) {
			$state = 'failed';
			$amount = null;
			$reference = (string) ($object['id'] ?? '');
		} else {
			return new WP_REST_Response(['ok' => true, 'ignored' => true], 200);
		}

		$currency = strtoupper(sanitize_text_field((string) ($object['currency'] ?? '')));
		if (!self::dispatch_payment_event($booking_id, $state, is_numeric($amount) ? (float) $amount / self::stripe_unit_factor($currency) : null, $currency, $reference)) return new WP_REST_Response(['error' => 'payment_recording_failed'], 503);
		return new WP_REST_Response(['ok' => true, 'appointment' => true], 200);
	}

	private static function stripe_signature_is_valid($payload, $header, $secret) {
		$parts = [];
		foreach (explode(',', (string) $header) as $item) {
			$pair = array_map('trim', explode('=', $item, 2));
			if (count($pair) === 2) $parts[$pair[0]][] = $pair[1];
		}
		$timestamp = (int) ($parts['t'][0] ?? 0);
		if ($timestamp < 1 || abs(time() - $timestamp) > 300) return false;
		$expected = hash_hmac('sha256', $timestamp . '.' . (string) $payload, (string) $secret);
		foreach ($parts['v1'] ?? [] as $signature) {
			if (hash_equals($expected, (string) $signature)) return true;
		}
		return false;
	}

	public static function mollie_webhook($request) {
		$data = $request->get_body_params();
		if (!is_array($data) || empty($data['id'])) {
			parse_str((string) $request->get_body(), $data);
		}
		$payment_id = sanitize_text_field((string) ($data['id'] ?? ''));
		if ($payment_id === '') return new WP_REST_Response(['error' => 'missing_payment_id'], 400);

		$gateway = self::webhook_gateway($request, 'mollie');
		$key = $gateway ? $gateway['key'] : '';
		if ($key === '') return new WP_REST_Response(['error' => 'payment_provider_not_configured'], 400);
		$response = wp_remote_get('https://api.mollie.com/v2/payments/' . rawurlencode($payment_id), [
			'timeout' => 15,
			'headers' => ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'],
		]);
		if (is_wp_error($response)) return new WP_REST_Response(['error' => 'payment_provider_unavailable'], 502);
		$status_code = (int) wp_remote_retrieve_response_code($response);
		if ($status_code < 200 || $status_code >= 300) return new WP_REST_Response(['error' => 'payment_provider_rejected_request'], 502);
		$payment = json_decode((string) wp_remote_retrieve_body($response), true);
		if (!is_array($payment)) return new WP_REST_Response(['error' => 'invalid_provider_response'], 502);
		$metadata = is_array($payment['metadata'] ?? null) ? $payment['metadata'] : [];
		$booking_id = (int) ($metadata['appt_booking_id'] ?? 0);
		if ($booking_id < 1 || !self::booking_matches_provider($booking_id, $gateway['provider_id'])) return new WP_REST_Response(['ok' => true, 'ignored' => true], 200);

		$states = ['paid' => 'paid', 'failed' => 'failed', 'expired' => 'failed', 'canceled' => 'cancelled', 'cancelled' => 'cancelled'];
		$status = sanitize_key((string) ($payment['status'] ?? ''));
		if (!isset($states[$status])) return new WP_REST_Response(['ok' => true, 'ignored' => true, 'status' => $status], 200);
		$amount = $payment['amount']['value'] ?? null;
		if (!self::dispatch_payment_event($booking_id, $states[$status], is_numeric($amount) ? (float) $amount : null, strtoupper(sanitize_text_field((string) ($payment['amount']['currency'] ?? ''))), $payment_id)) return new WP_REST_Response(['error' => 'payment_recording_failed'], 503);

		return new WP_REST_Response(['ok' => true, 'appointment' => true, 'status' => $status], 200);
	}

	private static function no_cache(WP_REST_Response $r) {
		$r->header('Cache-Control', 'no-store, max-age=0');
		return $r;
	}

	/** Days of a month on which the service can be booked with the provider (0 = anyone). */
	public static function rest_days($req) {
		$offers = Vachr_Appointment_Data::offers_for_service((int) $req->get_param('service_id'), (int) $req->get_param('provider_id'), $req->get_param('provider_ids'));
		if (!current_user_can('manage_options')) $offers = Vachr_Appointment_Data::customer_offers($offers);
		if (!$offers) return new WP_REST_Response(['error' => 'service_not_found'], 404);
		$month = Vachr_Appointment_Util::valid_date(sanitize_text_field((string) $req->get_param('month')) . '-01');
		if (!$month) return new WP_REST_Response(['error' => 'invalid_month'], 400);
		$first = $month->format('Y-m-d');
		$last = $month->modify('last day of this month')->format('Y-m-d');
		$busy = [];
		$exclude_id = self::admin_exclude_booking_id($req, (int) $req->get_param('provider_id'));
		foreach ($offers as [$provider]) $busy[$provider['id']] = Vachr_Appointment_Engine::busy($provider['id'], $first, $last, $exclude_id);

		$days = [];
		for ($d = $month; $d->format('Y-m-d') <= $last; $d = $d->modify('+1 day')) {
			$ymd = $d->format('Y-m-d');
			$exists = false;
			$free = false;
			$overtime = false;
			foreach ($offers as [$provider, $offer]) {
				$all_starts = Vachr_Appointment_Engine::day_starts($provider, $offer, $ymd, [], false);
				if (!$all_starts) continue;
				$exists = true;
				$free_starts = Vachr_Appointment_Engine::day_starts($provider, $offer, $ymd, $busy[$provider['id']][$ymd] ?? []);
				if ($free_starts) $free = true;
				foreach ($free_starts as $start) {
					if (Vachr_Appointment_Engine::is_overtime_start($provider, $ymd, $start, (int) $offer['duration'])) {
						$overtime = true;
						break;
					}
				}
			}
			if ($exists) $days[$ymd] = ['status' => $free ? 'available' : 'full', 'overtime' => $overtime];
		}
		// Providers running late today, so the form can warn visitors who want to come right away.
		$delays = [];
		foreach ($offers as [$provider]) {
			$delay = Vachr_Appointment_Delay::current($provider['id']);
			if ($delay) $delays[(string) $provider['id']] = $delay['minutes'];
		}
		return self::no_cache(new WP_REST_Response(['days' => (object) $days, 'delays' => (object) $delays], 200));
	}

	/** Free start times of one day. With "anyone" each time is offered by the first provider who has it free. */
	public static function rest_times($req) {
		$offers = Vachr_Appointment_Data::offers_for_service((int) $req->get_param('service_id'), (int) $req->get_param('provider_id'), $req->get_param('provider_ids'));
		if (!current_user_can('manage_options')) $offers = Vachr_Appointment_Data::customer_offers($offers);
		if (!$offers) return new WP_REST_Response(['error' => 'service_not_found'], 404);
		$date = sanitize_text_field((string) $req->get_param('date'));
		if (!Vachr_Appointment_Util::valid_date($date)) return new WP_REST_Response(['error' => 'invalid_date'], 400);
		$requested_currency = sanitize_text_field((string) $req->get_param('currency'));
		$exclude_id = self::admin_exclude_booking_id($req, (int) $req->get_param('provider_id'));

		$times = [];
		foreach ($offers as [$provider, $offer]) {
			$busy = Vachr_Appointment_Engine::busy($provider['id'], $date, $date, $exclude_id)[$date] ?? [];
			$free_starts = Vachr_Appointment_Engine::day_starts($provider, $offer, $date, $busy);
				// Times the fill mode has not opened yet are hidden (neither bookable nor offered for the waiting list).
				$not_opened = array_diff(Vachr_Appointment_Engine::day_starts($provider, $offer, $date, $busy, false), $free_starts);
			foreach (Vachr_Appointment_Engine::day_starts($provider, $offer, $date, [], false) as $s) {
					if (in_array($s, $not_opened, true)) continue;
				$key = Vachr_Appointment_Util::minutes_to_time($s, false);
				$is_available = in_array($s, $free_starts, true);
				$currency = Vachr_Appointment_Data::resolve_currency($offer, $requested_currency);
				$base_price = (float) ($offer['prices'][$currency] ?? 0);
				$is_overtime = Vachr_Appointment_Engine::is_overtime_start($provider, $date, $s, (int) $offer['duration']);
				$overtime_fee = $is_overtime ? Vachr_Appointment_Data::overtime_surcharge($provider, $offer, $currency, $date, $s, $busy) : 0;
				$provider_slot = [
					'provider_id' => (int) $provider['id'],
					'end' => Vachr_Appointment_Util::minutes_to_time($s + $offer['duration'], false),
					'duration' => (int) $offer['duration'],
					'currency' => $currency,
					'base_price' => $base_price,
					'overtime_fee' => $overtime_fee,
					'price' => round($base_price + $overtime_fee, 2),
					'available' => $is_available,
					'overtime' => $is_overtime,
				];
				if (isset($times[$key])) {
					$times[$key]['provider_ids'][] = (int) $provider['id'];
					$times[$key]['providers'][] = $provider_slot;
					$times[$key]['available'] = $times[$key]['available'] || $is_available;
					if ($is_available && empty($times[$key]['_has_available_provider'])) {
						$times[$key] = array_merge($times[$key], $provider_slot);
						$times[$key]['_has_available_provider'] = true;
					}
					continue;
				}
				$times[$key] = [
					'start' => $key,
					'end' => $provider_slot['end'],
					'duration' => $provider_slot['duration'],
					'provider_id' => (int) $provider['id'],
					'provider_ids' => [(int) $provider['id']],
					'providers' => [$provider_slot],
					'currency' => $currency,
					'price' => $provider_slot['price'],
					'available' => $is_available,
					'_has_available_provider' => $is_available,
				];
			}
		}
		foreach ($times as &$time) unset($time['_has_available_provider']);
		unset($time);
		ksort($times);

		// Breaks of the working-hours rows; with several providers only the breaks they all share are shown.
		$weekday = (int) Vachr_Appointment_Util::valid_date($date)->format('N');
		$breaks = null;
		foreach ($offers as [$provider]) {
			$own = [];
			foreach ($provider['ranges'][$weekday] ?? [] as $range) {
				if (($range[2] ?? null) === null) continue;
				$own[$range[2] . '-' . $range[3]] = ['start' => Vachr_Appointment_Util::minutes_to_time($range[2], false), 'end' => Vachr_Appointment_Util::minutes_to_time($range[3], false)];
			}
			$breaks = $breaks === null ? $own : array_intersect_key($breaks, $own);
		}
		$breaks = array_values($breaks ?? []);
		usort($breaks, static function ($a, $b) { return strcmp($a['start'], $b['start']); });
		return self::no_cache(new WP_REST_Response(['times' => array_values($times), 'breaks' => $breaks], 200));
	}

	/** Exclude the edited reservation only for authenticated administrators. */
	private static function admin_exclude_booking_id($req, $provider_id) {
		if (!current_user_can('manage_options')) return 0;
		$id = absint($req->get_param('exclude_booking_id'));
		if (!$id) return 0;
		$b = self::reservation($id);
		return $b && (int) $b['provider_id'] === (int) $provider_id ? $id : 0;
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
		if ($text('hp') !== '') return $fail('robot_detected');
		if (!current_user_can('manage_options') && !Vachr_Appointment_Captcha::verify($text('captcha_token', 500), $text('captcha', 20))) {
			return $fail('captcha_invalid');
		}
		$offers = Vachr_Appointment_Data::offers_for_service((int) ($data['service_id'] ?? 0), (int) ($data['provider_id'] ?? 0));
		if (!$offers) return $fail('service_not_found', 404);

		$date = $text('date', 10);
		$start = $text('start', 5);
		if (!Vachr_Appointment_Util::valid_date($date) || !preg_match('/^\d{2}:\d{2}$/', $start)) return $fail('invalid_slot');
		$start_min = Vachr_Appointment_Util::to_minutes($start);

		$name = $text('first_name');
		$lastname = $text('last_name');
		$email = sanitize_email((string) ($data['email'] ?? ''));
		if ($name === '' || $lastname === '' || !is_email($email)) return $fail('invalid_contact');
		$offers = Vachr_Appointment_Data::customer_offers($offers, $email);
		if (!$offers) return $fail('customer_sign_in_required', 403);
		if (empty($data['consent'])) return $fail('consent_required');
		$phone = Vachr_Appointment_Countries::normalize_phone($text('phone', 64), $text('phone_prefix', 8));
		if ($phone === null) return $fail('invalid_phone');
		$language = Vachr_Appointment_Util::lang_code($text('language', 10));
		$custom = self::parse_custom_fields($data, $language);
		if ($custom['error'] !== '') return $fail($custom['error']);
		$verified_email = Vachr_Appointment_Booking_Verification::verified($email, $text('email_verification_proof', 64));
		if (Vachr_Appointment_Booking_Verification::enabled() && !$verified_email) return $fail('email_verification_required', 403);

		$result = self::book_slot($offers, $date, $start_min, [
			'name' => $name,
			'lastname' => $lastname,
			'email' => $email,
			'verified_email' => $verified_email,
			'phone' => $phone,
			'country' => Vachr_Appointment_Countries::sanitize($text('country', 2)),
			'street' => $text('street', 190),
			'customer_language' => Vachr_Appointment_Util::lang_code($text('customer_language', 10)),
			'note' => mb_substr(sanitize_textarea_field((string) ($data['note'] ?? '')), 0, 2000),
		], $language, $text('currency', 3), $text('payment_method', 10), $custom['json'], (string) $req->get_header('referer'));
		return new WP_REST_Response($result['body'], $result['status']);
	}

	/** Validated custom-field answers of a booking or waiting-list request: ['json' => stored JSON, 'error' => error code or '']. */
	public static function parse_custom_fields(array $data, $language) {
		$service = Vachr_Appointment_Data::get_service((int) ($data['service_id'] ?? 0));
		$service_keys = $service['custom_field_keys'] ?? null;
		$custom_field_definitions = Vachr_Appointment_Settings::booking_custom_fields();
		$custom_field_presentations = [];
		foreach (Vachr_Appointment_Settings::booking_custom_fields_for_language($language) as $field) {
			if ($service_keys === null || in_array($field['key'], $service_keys, true)) $custom_field_presentations[$field['key']] = $field;
		}
		$submitted_custom_fields = $data['custom_fields'] ?? [];
		$submitted_by_key = [];
		if (is_array($submitted_custom_fields)) {
			foreach (array_slice($submitted_custom_fields, 0, 30) as $field) {
				if (!is_array($field)) continue;
				$key = sanitize_key($field['key'] ?? '');
				if ($key !== '' && !array_key_exists($key, $submitted_by_key)) $submitted_by_key[$key] = $field['value'] ?? '';
			}
		}
		$custom_fields = [];
		foreach ($custom_field_definitions as $definition) {
			$key = $definition['key'];
			if (!isset($custom_field_presentations[$key])) continue;
			$type = $definition['type'];
			$raw_value = $submitted_by_key[$key] ?? '';
			if ($type === 'checkbox') {
				$value = ($raw_value === true || $raw_value === 1 || $raw_value === '1') ? '1' : '0';
				if (!empty($definition['required']) && $value !== '1') return ['json' => '[]', 'error' => 'custom_fields_required'];
			} else {
				$value = is_scalar($raw_value) ? (string) $raw_value : '';
				$value = $type === 'textarea' ? sanitize_textarea_field($value) : sanitize_text_field($value);
				$value = mb_substr($value, 0, 2000);
				if (!empty($definition['required']) && trim($value) === '') return ['json' => '[]', 'error' => 'custom_fields_required'];
				if ($value !== '' && $type === 'number' && !is_numeric(str_replace(',', '.', $value))) return ['json' => '[]', 'error' => 'invalid_custom_field'];
				if ($value !== '' && $type === 'date' && !Vachr_Appointment_Util::valid_date($value)) return ['json' => '[]', 'error' => 'invalid_custom_field'];
				if ($type === 'select' && $value !== '') {
					$selected_option = null;
					foreach ($custom_field_presentations[$key]['options'] as $option) if ($option['key'] === sanitize_key($value)) { $selected_option = $option; break; }
					if (!$selected_option) return ['json' => '[]', 'error' => 'invalid_custom_field'];
					$value = $selected_option['label'];
				}
			}
			if ($value !== '' || $type === 'checkbox') {
				$custom_fields[] = ['key' => $key, 'type' => $type, 'name' => $custom_field_presentations[$key]['label'], 'value' => $value];
			}
		}
		$custom_fields_json = wp_json_encode($custom_fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if (!is_string($custom_fields_json)) $custom_fields_json = '[]';
		return ['json' => $custom_fields_json, 'error' => ''];
	}

	/**
	 * Create the reservation of a start time with the first of the offered providers who has it free, then start
	 * approval, payment or confirmation. Shared by the public form and by waiting-list confirmations.
	 * Returns ['status' => HTTP status, 'body' => response data or ['error' => code]].
	 */
	public static function book_slot(array $offers, $date, $start_min, array $contact, $language, $currency_input, $method_input, $custom_fields_json, $return_url) {
		$fail = static function ($code, $status = 400) {
			return ['status' => $status, 'body' => ['error' => $code]];
		};
		$name = $contact['name'];
		$lastname = $contact['lastname'];
		$email = $contact['email'];
		$phone = $contact['phone'];
		$note = $contact['note'];
		// Staff bookings (phone calls) are trusted: no provider approval, no online checkout, and the contact may be only a name.
		$staff = !empty($contact['staff']);
		$known_customer_id = (int) ($contact['customer_id'] ?? 0);

		global $wpdb;
		$t = self::t();
		$error = 'slot_taken';
		$id = 0;
		$chosen = null;
		foreach ($offers as [$provider, $offer]) {
			$service_access = Vachr_Appointment_Data::get_service($offer['service_id']);
			if (!$service_access) continue;
			if (!$staff && (!empty($provider['registered_only']) || !empty($service_access['registered_only'])) && empty($contact['registered_waitlist']) && !Vachr_Appointment_Data::customer_offers([[$provider, $offer]], $email)) { $error = 'customer_sign_in_required'; continue; }
			$currency = Vachr_Appointment_Data::resolve_currency($offer, $currency_input);
			$base_total = round((float) ($offer['prices'][$currency] ?? 0), 2);
			$is_overtime = Vachr_Appointment_Engine::is_overtime_start($provider, $date, $start_min, (int) $offer['duration']);
			$initial_busy = Vachr_Appointment_Engine::busy($provider['id'], $date, $date)[$date] ?? [];
			$overtime_fee = $is_overtime ? Vachr_Appointment_Data::overtime_surcharge($provider, $offer, $currency, $date, $start_min, $initial_busy) : 0;
			$total = round($base_total + $overtime_fee, 2);
			$method = '';
			if ($total > 0) {
				$method = $method_input;
				if (!in_array($method, self::allowed_methods($provider, $staff, $currency), true)) {
					$error = 'invalid_payment';
					continue;
				}
			}
			// Serialize bookings of the same provider so the calendar cannot be double-booked.
			$lock = 'vachr_appointment_' . (int) $provider['id'];
			if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) return $fail('busy', 503);
			try {
				$busy = Vachr_Appointment_Engine::busy($provider['id'], $date, $date)[$date] ?? [];
				$ignore_notice = !empty($contact['immediate']);
				$override_sequence = $staff && !empty($contact['override_sequence']);
				if (!in_array($start_min, Vachr_Appointment_Engine::day_starts($provider, $offer, $date, $busy, true, $ignore_notice, $override_sequence), true)) {
					if ($staff && !$override_sequence && in_array($start_min, Vachr_Appointment_Engine::day_starts($provider, $offer, $date, $busy, true, $ignore_notice, true), true)) $error = 'sequence_conflict';
					continue;
				}
				$is_overtime = Vachr_Appointment_Engine::is_overtime_start($provider, $date, $start_min, (int) $offer['duration']);
				$overtime_fee = $is_overtime ? Vachr_Appointment_Data::overtime_surcharge($provider, $offer, $currency, $date, $start_min, $busy) : 0;
				$total = round($base_total + $overtime_fee, 2);
				$method = $total > 0 ? $method_input : '';
				if ($total > 0 && !in_array($method, self::allowed_methods($provider, $staff, $currency), true)) {
					$error = 'invalid_payment';
					continue;
				}
				$needs_approval = !$staff && ($is_overtime || !empty($provider['require_confirmation']) || (bool) get_option('vachr_appointment_require_provider_confirmation', 0));
				if ($needs_approval && !is_email($provider['email'])) {
					$error = 'provider_email_missing';
					continue;
				}
				$approval_token = $needs_approval ? bin2hex(random_bytes(32)) : '';
				$online = $method === 'online';
				$service = Vachr_Appointment_Data::get_service($offer['service_id']);
				if ($known_customer_id) {
					$customer_id = $known_customer_id;
				} elseif ($staff && !is_email($email)) {
					$customer_id = 0; // pseudo contact: just the typed name, to be linked to a customer later
				} else {
					$customer_id = Vachr_Appointment_Customers::find_or_create($name, $lastname, $email, $phone, ['country' => $contact['country'] ?? '', 'street' => $contact['street'] ?? '', 'language' => $contact['customer_language'] ?? ''], $staff || !empty($contact['verified_email']) || !empty($contact['verified_waitlist']));
					if (!$customer_id) return $fail('save_failed', 500);
				}
				$deposit = 0;
				$hold_minutes = 0;
				$deposit_expiry = null;
				if (!$staff && get_option(Vachr_Appointment_Deposit_Rules::ENABLED_OPTION, 0)) {
					$customer = $customer_id ? Vachr_Appointment_Customers::get($customer_id) : null;
					$deposit = Vachr_Appointment_Deposit_Rules::calculate_configured((int) $provider['id'], ['service_id' => (int) $offer['service_id'], 'complexity' => $service['complexity'], 'reliability' => $customer['reliability'] ?? '', 'total' => $total, 'currency' => $currency]);
					if ($deposit > 0 && !in_array($method, ['online', 'bank'], true)) { $error = 'deposit_payment_required'; continue; }
					if ($deposit > 0 && Vachr_Appointment_Deposit_Rules::whole_unit_currency($currency) && abs($total - round($total)) > 0.001) { $error = 'currency_amount_invalid'; continue; }
					if ($deposit > 0) {
						$hold_minutes = Vachr_Appointment_Deposit_Rules::hold_minutes((int) $provider['id']);
						if (!$needs_approval) {
							$deposit_expiry = Vachr_Appointment_Deposit_Payments::deadline($date, Vachr_Appointment_Util::minutes_to_time($start_min), $hold_minutes);
							if (!$deposit_expiry || strtotime($deposit_expiry . ' UTC') <= time()) { $error = 'slot_taken'; continue; }
						}
					}
				}
				$ok = $wpdb->insert($t['reservations'], [
					'customer_id' => $customer_id ?: null,
					'provider_id' => (int) $provider['id'],
					'service_id' => (int) $offer['service_id'],
					'service_name' => mb_substr(Vachr_Appointment_Util::text($service, $language), 0, 190),
					'appt_date' => $date,
					'start_time' => Vachr_Appointment_Util::minutes_to_time($start_min),
					'end_time' => Vachr_Appointment_Util::minutes_to_time($start_min + $offer['duration']),
					'buffer_minutes' => (int) $offer['buffer'] + (int) $provider['gap_minutes'],
					'status' => $needs_approval ? 'awaiting_provider' : (($online || $deposit > 0) ? 'pending' : 'confirmed'),
					'is_overtime' => $is_overtime ? 1 : 0,
					'approval_token_hash' => $needs_approval ? hash('sha256', $approval_token) : null,
					'language' => $language,
					'customer_name' => $name,
					'customer_lastname' => $lastname,
					'customer_email' => $email,
					'customer_phone' => $phone,
					'note' => $note,
					'custom_fields' => $custom_fields_json,
					'total_price' => $total,
					'deposit_amount' => $deposit,
					'deposit_expires_at' => $deposit_expiry,
					'deposit_hold_minutes' => $hold_minutes,
					'overtime_fee' => $overtime_fee,
					'currency' => $currency,
					'payment_method' => $method,
					'payment_status' => $needs_approval ? 'none' : ($total > 0 ? (($online || $deposit > 0) ? 'pending' : 'unpaid') : 'none'),
				]);
				$id = (int) $wpdb->insert_id;
				$chosen = [$provider, $offer, $currency, $total, $overtime_fee, $method, $online, $needs_approval, $approval_token, $deposit, $deposit_expiry];
			} finally {
				$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
			}
			if ($chosen) {
				if (!$ok) return $fail('save_failed', 500);
				break;
			}
		}
		if (!$chosen) return $fail($error, in_array($error, ['slot_taken', 'sequence_conflict'], true) ? 409 : 400);

		[$provider, $offer, $currency, $total, $overtime_fee, $method, $online, $needs_approval, $approval_token, $deposit, $deposit_expiry] = $chosen;
		if ($customer_id) Vachr_Appointment_Customers::link_provider($customer_id, (int) $provider['id']);
		if (is_email($email)) Vachr_Appointment_Waitlist::reservation_booked($email, (int) $offer['service_id']);
		$response = ['ok' => true, 'booking_id' => $id, 'total' => $total, 'currency' => $currency, 'provider' => Vachr_Appointment_Util::text($provider, $language)];
		if ($needs_approval) {
			$response['awaiting_provider_approval'] = true;
			if (!self::send_provider_approval_request($id, $approval_token)) {
				$wpdb->update($t['reservations'], ['status' => 'cancelled', 'approval_token_hash' => null], ['id' => $id]);
				return $fail('approval_email_failed', 502);
			}
			self::send_customer_awaiting_approval($id);
			Vachr_Appointment_Webhooks::fire('booking_created', $id);
			return ['status' => 200, 'body' => $response];
		}
		if ($online) {
			$return = wp_validate_redirect($return_url, home_url('/'));
			$checkout = self::create_checkout($id, $deposit > 0 ? $deposit : $total, $currency, $email, $return, $language);
			if (empty($checkout['url'])) {
				$wpdb->update($t['reservations'], ['status' => 'cancelled', 'payment_status' => 'failed'], ['id' => $id]);
				return $fail('payment_failed', 502);
			}
			$wpdb->update($t['reservations'], ['payment_ref' => $checkout['id']], ['id' => $id]);
			if ($deposit > 0) self::send_deposit_request($id);
			$response['redirect_url'] = $checkout['url'];
			Vachr_Appointment_Webhooks::fire('booking_created', $id);
			return ['status' => 200, 'body' => $response];
		}
		if ($method === 'bank') $response['bank'] = self::bank_info($id, $language, $currency, $deposit > 0 ? $deposit : $total);
		if ($deposit > 0) {
			$response['deposit_required'] = true;
			$response['deposit'] = $deposit;
			$response['deposit_deadline'] = wp_date(get_option('date_format') . ' ' . get_option('time_format'), strtotime($deposit_expiry . ' UTC'), wp_timezone());
			$response['portal_url'] = Vachr_Appointment_Portal::url($id);
			$response['deposit_email_sent'] = (bool) self::send_deposit_request($id);
			Vachr_Appointment_Webhooks::fire('booking_created', $id);
			return ['status' => 200, 'body' => $response];
		}
		self::send_emails($id, !$staff || !empty($contact['notify']));
		Vachr_Appointment_Webhooks::fire('booking_created', $id);
		Vachr_Appointment_Webhooks::fire('booking_confirmed', $id);
		return ['status' => 200, 'body' => $response];
	}

	/** Payment methods a booking may use; staff cannot start an online checkout on the customer's behalf. */
	public static function allowed_methods(array $provider, $staff, $currency) {
		$methods = Vachr_Appointment_Data::payment_methods($provider);
		if (!Vachr_Appointment_Payment_QR::account_for($currency, (int) $provider['id'])) $methods = array_values(array_diff($methods, ['bank']));
		return $staff ? array_values(array_diff($methods, ['online'])) : $methods;
	}

	/* ------------------------------------------------------------------
	 * Payment
	 * ---------------------------------------------------------------- */

	public static function bank_info($id, $language, $currency, $total) {
		$b = self::reservation($id);
		$provider_id = $b ? (int) $b['provider_id'] : 0;
		return [
			'instructions' => wp_kses_post(wpautop(Vachr_Appointment_Payment_QR::instructions($currency, $language, $total, (string) $id, $provider_id))),
			'reference' => (string) $id,
			'qr' => Vachr_Appointment_Payment_QR::payload($total, $currency, (string) $id, $b ? $b['service_name'] : '', $provider_id),
		];
	}

	/** Stripe charge amounts use whole units for zero-decimal currencies; UGX has a compatibility exception. */
	public static function stripe_unit_factor($currency) {
		return in_array(strtoupper((string) $currency), ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'], true) ? 1 : 100;
	}

	/** Create a hosted checkout at the configured provider. Returns ['id' => ..., 'url' => ...] or [] on failure. */
	private static function create_checkout($id, $total, $currency, $email, $return_url, $language) {
		$b = self::reservation($id);
		$gateway = Vachr_Appointment_Util::online_gateway($b ? (int) $b['provider_id'] : 0);
		$provider = $gateway ? $gateway['type'] : '';
		$success = add_query_arg(['vachr_appointment_payment' => 'success', 'appt_booking' => $id], $return_url);
		$cancel = add_query_arg(['vachr_appointment_payment' => 'cancel', 'appt_booking' => $id], $return_url);
		$service_name = $b ? $b['service_name'] : '';
		$title = Vachr_Appointment_Util::in_language($language, static function () use ($id, $service_name) {
			/* translators: 1: reservation number, 2: service name */
			return sprintf(__('Reservation #%1$d – %2$s', 'vachr-appointments'), $id, $service_name);
		});
		if ($provider === 'stripe') {
			$factor = self::stripe_unit_factor($currency);
			if (($factor === 1 || in_array(strtoupper($currency), ['ISK', 'UGX'], true)) && abs((float) $total - round((float) $total)) > 0.001) return [];
			$response = wp_remote_post('https://api.stripe.com/v1/checkout/sessions', [
				'timeout' => 20,
				'headers' => ['Authorization' => 'Bearer ' . $gateway['key'], 'Idempotency-Key' => 'appt-' . $id . '-' . wp_generate_uuid4()],
				'body' => [
					'mode' => 'payment',
					'success_url' => $success,
					'cancel_url' => $cancel,
					'customer_email' => $email,
					'line_items[0][quantity]' => 1,
					'line_items[0][price_data][currency]' => strtolower($currency),
					'line_items[0][price_data][unit_amount]' => (int) round($total * $factor),
					'line_items[0][price_data][product_data][name]' => $title,
					'metadata[appt_booking_id]' => (string) $id,
					'payment_intent_data[metadata][appt_booking_id]' => (string) $id,
				],
			]);
			$body = is_wp_error($response) ? [] : (json_decode((string) wp_remote_retrieve_body($response), true) ?: []);
			return !empty($body['url']) ? ['id' => (string) ($body['id'] ?? ''), 'url' => esc_url_raw($body['url'])] : [];
		}
		if ($provider === 'mollie') {
			$response = wp_remote_post('https://api.mollie.com/v2/payments', [
				'timeout' => 20,
				'headers' => ['Authorization' => 'Bearer ' . $gateway['key'], 'Content-Type' => 'application/json', 'Idempotency-Key' => 'appt-' . $id . '-' . wp_generate_uuid4()],
				'body' => wp_json_encode([
					'amount' => ['currency' => $currency, 'value' => number_format($total, 2, '.', '')],
					'description' => $title,
					'redirectUrl' => $success,
					'webhookUrl' => self::webhook_url('mollie', $gateway['own'] ? (int) $b['provider_id'] : 0),
					'metadata' => ['appt_booking_id' => (string) $id],
				]),
			]);
			$body = is_wp_error($response) ? [] : (json_decode((string) wp_remote_retrieve_body($response), true) ?: []);
			$url = $body['_links']['checkout']['href'] ?? '';
			return $url !== '' ? ['id' => (string) ($body['id'] ?? ''), 'url' => esc_url_raw($url)] : [];
		}
		if ($provider === 'paypal') {
			$token = self::paypal_token($gateway);
			if ($token === '') return [];
			$response = wp_remote_post(self::paypal_base($gateway) . '/v2/checkout/orders', [
				'timeout' => 20,
				'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'PayPal-Request-Id' => 'appt-' . $id . '-' . wp_generate_uuid4()],
				'body' => wp_json_encode([
					'intent' => 'CAPTURE',
					'purchase_units' => [[
						'reference_id' => (string) $id,
						'custom_id' => (string) $id,
						'description' => function_exists('mb_substr') ? mb_substr($title, 0, 127) : substr($title, 0, 127),
						'amount' => ['currency_code' => strtoupper($currency), 'value' => number_format($total, 2, '.', '')],
					]],
					'payment_source' => ['paypal' => ['experience_context' => [
						'return_url' => add_query_arg('vachr_appointment_paypal', 'return', $success),
						'cancel_url' => $cancel,
						'user_action' => 'PAY_NOW',
						'shipping_preference' => 'NO_SHIPPING',
						'brand_name' => function_exists('mb_substr') ? mb_substr(wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), 0, 127) : substr(get_bloginfo('name'), 0, 127),
					]]],
				]),
			]);
			$body = is_wp_error($response) ? [] : (json_decode((string) wp_remote_retrieve_body($response), true) ?: []);
			foreach ((array) ($body['links'] ?? []) as $link) {
				if (in_array($link['rel'] ?? '', ['payer-action', 'approve'], true) && !empty($link['href'])) {
					return ['id' => (string) ($body['id'] ?? ''), 'url' => esc_url_raw($link['href'])];
				}
			}
			return [];
		}
		return [];
	}

	private static function paypal_base(array $gateway) {
		return !empty($gateway['sandbox']) ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
	}

	/** OAuth access token for the PayPal REST API, or '' on failure. */
	private static function paypal_token(array $gateway) {
		$response = wp_remote_post(self::paypal_base($gateway) . '/v1/oauth2/token', [
			'timeout' => 20,
			'headers' => ['Authorization' => 'Basic ' . base64_encode($gateway['client_id'] . ':' . $gateway['key']), 'Accept' => 'application/json'],
			'body' => ['grant_type' => 'client_credentials'],
		]);
		if (is_wp_error($response)) return '';
		$body = json_decode((string) wp_remote_retrieve_body($response), true);
		return is_array($body) ? (string) ($body['access_token'] ?? '') : '';
	}

	/**
	 * The customer returns from PayPal after approving the payment: capture the order and settle the reservation.
	 * The order ID PayPal appends as "token" must be the one stored with the reservation when the checkout was created.
	 */
	public static function handle_paypal_return() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Return from PayPal; the order ID is verified against the reservation.
		if (!isset($_GET['vachr_appointment_paypal'], $_GET['token'], $_GET['appt_booking'])) return;
		$booking_id = absint(wp_unslash($_GET['appt_booking']));
		$order_id = sanitize_text_field(wp_unslash($_GET['token']));
		// phpcs:enable
		$b = $booking_id ? self::reservation($booking_id) : null;
		if ($b && $order_id !== '' && hash_equals((string) $b['payment_ref'], $order_id) && in_array($b['payment_status'], ['pending', 'unpaid', 'partial'], true)) {
			$gateway = Vachr_Appointment_Util::online_gateway((int) $b['provider_id']);
			if ($gateway && $gateway['type'] === 'paypal') {
				$token = self::paypal_token($gateway);
				if ($token !== '') {
					$headers = ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'PayPal-Request-Id' => 'appt-capture-' . $booking_id . '-' . $order_id];
					$response = wp_remote_post(self::paypal_base($gateway) . '/v2/checkout/orders/' . rawurlencode($order_id) . '/capture', ['timeout' => 25, 'headers' => $headers, 'body' => '{}']);
					$order = is_wp_error($response) ? [] : (json_decode((string) wp_remote_retrieve_body($response), true) ?: []);
					if (($order['status'] ?? '') !== 'COMPLETED') {
						// Already captured (page reload, retry): read the order instead.
						$response = wp_remote_get(self::paypal_base($gateway) . '/v2/checkout/orders/' . rawurlencode($order_id), ['timeout' => 15, 'headers' => $headers]);
						$order = is_wp_error($response) ? [] : (json_decode((string) wp_remote_retrieve_body($response), true) ?: []);
					}
					$unit = $order['purchase_units'][0] ?? [];
					$capture = $unit['payments']['captures'][0] ?? [];
					if (($order['status'] ?? '') === 'COMPLETED' && ($capture['status'] ?? '') === 'COMPLETED' && (string) ($unit['custom_id'] ?? $unit['reference_id'] ?? '') === (string) $booking_id) {
						$amount = $capture['amount']['value'] ?? null;
						if (!self::dispatch_payment_event($booking_id, 'paid', is_numeric($amount) ? (float) $amount : null, strtoupper(sanitize_text_field((string) ($capture['amount']['currency_code'] ?? ''))), sanitize_text_field((string) ($capture['id'] ?? $order_id)))) {
							wp_die(esc_html__('Your payment could not be recorded yet. Please reload this page or contact us.', 'vachr-appointments'), '', ['response' => 503]);
						}
					}
				}
			}
		}
		wp_safe_redirect(remove_query_arg(['vachr_appointment_paypal', 'token', 'PayerID']));
		exit;
	}

	/** New hosted checkout for a reservation that is still unpaid (customer page). Returns ['id' => ..., 'url' => ...] or [] on failure. */
	public static function portal_checkout(array $b, $return_url) {
		global $wpdb;
		$amount = (float) ($b['deposit_amount'] ?? 0) > 0 ? Vachr_Appointment_Deposit_Payments::amount_due($b) : (float) $b['total_price'];
		if ($amount <= 0) return [];
		$checkout = self::create_checkout((int) $b['id'], $amount, $b['currency'], $b['customer_email'], $return_url, $b['language']);
		if (!empty($checkout['url'])) $wpdb->update(self::t()['reservations'], ['payment_ref' => $checkout['id']], ['id' => (int) $b['id']]);
		return $checkout;
	}

	/** Persist deposit events before acknowledging gateway webhooks, so transient errors are retried. */
	private static function dispatch_payment_event($booking_id, $state, $amount, $currency, $reference) {
		$b = self::reservation($booking_id);
		if ($b && (float) ($b['deposit_amount'] ?? 0) > 0 && $state === 'paid') {
			$result = Vachr_Appointment_Deposit_Payments::settle($booking_id, $amount, $currency, $reference);
			if (!in_array($result, ['recorded', 'duplicate'], true)) return false;
		}
		do_action('vachr_appointment_payment_event', $booking_id, $state, $amount, $currency, $reference);
		return true;
	}

	/** Called from the Stripe/Mollie webhooks for payments created by this module. */
	public static function handle_payment_event($booking_id, $state, $amount, $currency, $reference) {
		global $wpdb;
		$t = self::t();
		$b = self::reservation($booking_id);
		if ($b && (float) ($b['deposit_amount'] ?? 0) > 0) {
			if ($state === 'paid') Vachr_Appointment_Deposit_Payments::settle($booking_id, $amount, $currency, $reference);
			return;
		}
		if (!$b || $b['payment_status'] === 'paid') return;
		if (!empty($b['cancelled_at'])) {
			// The customer cancelled while the payment was still in progress: keep it cancelled and let the owner refund.
			if ($state === 'paid') {
				$wpdb->update($t['reservations'], ['payment_status' => 'paid', 'paid_at' => current_time('mysql'), 'payment_ref' => (string) $reference], ['id' => (int) $b['id']]);
				wp_mail(get_option('admin_email'), sprintf(/* translators: %d: reservation number */ __('Payment for a cancelled reservation: #%d', 'vachr-appointments'), $b['id']),
					sprintf(/* translators: %d: reservation number */ __('Reservation %d was cancelled by the customer, but a payment arrived afterwards. Please refund it, less any cancellation fee.', 'vachr-appointments'), $b['id']) . "\n" . admin_url('admin.php?page=' . Vachr_Appointment_Admin::BOOKINGS_PAGE));
			}
			return;
		}
		if ($state === 'paid') {
			$enough = $amount === null || ((float) $amount >= (float) $b['total_price'] - 0.01 && ($currency === '' || strtoupper($currency) === strtoupper($b['currency'])));
			if (!$enough) {
				$wpdb->update($t['reservations'], ['payment_status' => 'partial', 'payment_ref' => (string) $reference], ['id' => (int) $b['id']]);
				return;
			}
			// A payment that arrives after the hold expired may find the time taken by someone else.
			$start = Vachr_Appointment_Util::to_minutes($b['start_time']);
			$end = Vachr_Appointment_Util::to_minutes($b['end_time']) + (int) $b['buffer_minutes'];
			$overbooked = false;
			foreach (Vachr_Appointment_Engine::busy($b['provider_id'], $b['appt_date'], $b['appt_date'], $b['id'], false)[$b['appt_date']] ?? [] as [$bs, $be]) {
				if ($start < $be && $bs < $end) { $overbooked = true; break; }
			}
			if ($overbooked) {
				wp_mail(get_option('admin_email'), sprintf(/* translators: %d: reservation number */ __('Overbooked appointment: reservation #%d', 'vachr-appointments'), $b['id']),
					sprintf(/* translators: %d: reservation number */ __('Reservation %d was paid after its hold expired and the time is now taken by another reservation. Please contact the customer.', 'vachr-appointments'), $b['id']) . "\n" . admin_url('admin.php?page=' . Vachr_Appointment_Admin::BOOKINGS_PAGE));
			}
			$wpdb->update($t['reservations'], ['status' => 'confirmed', 'payment_status' => 'paid', 'paid_at' => current_time('mysql'), 'payment_ref' => (string) $reference, 'overbooked' => $overbooked ? 1 : (int) $b['overbooked']], ['id' => (int) $b['id']]);
			self::send_emails((int) $b['id']);
			Vachr_Appointment_Webhooks::fire('booking_paid', (int) $b['id']);
			Vachr_Appointment_Webhooks::fire('booking_confirmed', (int) $b['id']);
		} elseif ($b['payment_status'] === 'pending') {
			$wpdb->update($t['reservations'], ['status' => 'cancelled', 'payment_status' => 'failed'], ['id' => (int) $b['id']]);
			Vachr_Appointment_Webhooks::fire('booking_cancelled', (int) $b['id']);
			Vachr_Appointment_Waitlist::reservation_freed($b);
		}
	}

	/* ------------------------------------------------------------------
	 * E-mails and receipt
	 * ---------------------------------------------------------------- */

	public static function reservation($id) {
		global $wpdb;
		$t = self::t();
		return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['reservations']} WHERE id = %d", (int) $id), ARRAY_A) ?: null;
	}

	/** Plain-text summary lines of a reservation, translated to the active plugin language. */
	private static function summary_lines(array $b, $provider_name) {
		$when = wp_date(get_option('date_format'), strtotime($b['appt_date'])) . ' ' . substr($b['start_time'], 0, 5) . '–' . substr($b['end_time'], 0, 5);
		$lines = [
			/* translators: %d: reservation number */
			sprintf(__('Reservation number: %d', 'vachr-appointments'), $b['id']),
			/* translators: %s: service name */
			sprintf(__('Service: %s', 'vachr-appointments'), $b['service_name']),
			/* translators: %s: name of the person performing the service */
			sprintf(__('Provider: %s', 'vachr-appointments'), $provider_name),
			/* translators: %s: date and time range */
			sprintf(__('Date and time: %s', 'vachr-appointments'), $when),
		];
		if ((float) ($b['overtime_fee'] ?? 0) > 0) {
			/* translators: %s: formatted overtime surcharge amount and currency. */
			$lines[] = sprintf(__('Overtime surcharge: %s', 'vachr-appointments'), number_format_i18n((float) $b['overtime_fee'], 2) . ' ' . $b['currency']);
		}
		return $lines;
	}

	public static function receipt_url($id) {
		return add_query_arg(['action' => 'vachr_appointment_receipt', 'id' => (int) $id, 'key' => hash_hmac('sha256', 'appt-receipt-' . (int) $id, wp_salt('auth'))], admin_url('admin-post.php'));
	}

	/** Send the pending deposit instructions without claiming that the booking is confirmed. */
	public static function send_deposit_request($booking_id) {
		$b = self::reservation($booking_id);
		if (!$b || !is_email($b['customer_email']) || empty($b['deposit_expires_at'])) return false;
		return Vachr_Appointment_Util::in_language($b['language'], static function () use ($b) {
			$deadline = wp_date(get_option('date_format') . ' ' . get_option('time_format'), strtotime($b['deposit_expires_at'] . ' UTC'), wp_timezone());
			$amount = number_format_i18n((float) $b['deposit_amount'], 2) . ' ' . $b['currency'];
			/* translators: 1: reservation number, 2: deposit amount, 3: payment deadline, 4: reservation URL. */
			$body = sprintf(__('Reservation #%1$d is held pending a deposit of %2$s. Pay by %3$s to confirm it. Payment details: %4$s', 'vachr-appointments'), (int) $b['id'], $amount, $deadline, Vachr_Appointment_Portal::url((int) $b['id']));
			return wp_mail($b['customer_email'], __('Deposit required to confirm your appointment', 'vachr-appointments'), $body);
		});
	}

	public static function send_emails($booking_id, $notify_customer = true) {
		$b = self::reservation($booking_id);
		$provider = $b ? Vachr_Appointment_Data::get_provider($b['provider_id']) : null;
		if (!$b || !$provider) return;

		$build = static function ($lang) use ($b, $provider) {
			$lines = self::summary_lines($b, Vachr_Appointment_Util::text($provider, $lang));
			if ((float) $b['total_price'] > 0) {
				/* translators: %s: formatted price */
				$lines[] = sprintf(__('Total: %s', 'vachr-appointments'), number_format_i18n((float) $b['total_price'], 2) . ' ' . $b['currency']);
				if ((float) ($b['deposit_amount'] ?? 0) > 0 && (float) ($b['amount_paid'] ?? 0) > 0) {
					$lines[] = sprintf(/* translators: %s: formatted amount */ __('Amount paid: %s', 'vachr-appointments'), number_format_i18n((float) $b['amount_paid'], 2) . ' ' . $b['currency']);
					$lines[] = sprintf(/* translators: %s: formatted amount */ __('Amount remaining: %s', 'vachr-appointments'), number_format_i18n(max(0, (float) $b['total_price'] - (float) $b['amount_paid']), 2) . ' ' . $b['currency']);
				}
				/* translators: %s: URL of the customer reservation page */
				$lines[] = sprintf(__('Your reservation page (details, payment, receipt): %s', 'vachr-appointments'), Vachr_Appointment_Portal::url((int) $b['id']));
				if ($b['payment_status'] === 'paid') {
					$lines[] = __('Payment received. Thank you!', 'vachr-appointments');
				} elseif ($b['payment_method'] === 'bank') {
					$bank_amount = (float) ($b['deposit_amount'] ?? 0) > 0 ? Vachr_Appointment_Deposit_Payments::amount_due($b) : (float) $b['total_price'];
					$bank = self::bank_info((int) $b['id'], $lang, $b['currency'], $bank_amount);
					$lines[] = __('Please pay by bank transfer:', 'vachr-appointments');
					$lines[] = wp_strip_all_tags($bank['instructions']);
					/* translators: %s: variable symbol / reservation number */
					$lines[] = sprintf(__('Payment reference: %s', 'vachr-appointments'), $bank['reference']);
				} elseif ($b['payment_method'] === 'cash') {
					$lines[] = __('Payment in cash on the spot.', 'vachr-appointments');
				}
			}
			// Free reservations have no payment page, but the page is still where the customer can cancel.
			if ((float) $b['total_price'] <= 0 && Vachr_Appointment_Cancellation::settings()['enabled']) {
				/* translators: %s: URL of the customer reservation page */
				$lines[] = sprintf(__('Your reservation page (details, cancellation): %s', 'vachr-appointments'), Vachr_Appointment_Portal::url((int) $b['id']));
			}
			return implode("\n", $lines);
		};

		[$subject, $greeting, $body] = Vachr_Appointment_Util::in_language($b['language'], static function () use ($build, $b) {
			return [
				/* translators: %s: service name */
				sprintf(__('Reservation confirmed: %s', 'vachr-appointments'), $b['service_name']),
				__('Thank you for your reservation.', 'vachr-appointments'),
				$build($b['language']),
			];
		});
		if ($notify_customer && is_email($b['customer_email'])) {
			$google_link = Vachr_Appointment_ICS::google_link($b, $provider, Vachr_Appointment_Util::text($provider, $b['language']));
			if ($google_link !== '') {
				$body .= "\n\n" . Vachr_Appointment_Util::in_language($b['language'], static function () use ($google_link) {
					/* translators: %s: URL that adds the appointment to Google Calendar */
					return sprintf(__('Add to Google Calendar: %s', 'vachr-appointments'), $google_link);
				});
			}
			wp_mail($b['customer_email'], $subject, $greeting . "\n\n" . $body);
		}

		// The site owner and the provider get the message in the site language.
		$admin_body = $build('') . "\n\n" . trim($b['customer_name'] . ' ' . $b['customer_lastname']) . "\n" . $b['customer_email'] . "\n" . $b['customer_phone'] . "\n" . $b['note'];
		/* translators: %s: service name */
		$admin_subject = sprintf(__('New appointment: %s', 'vachr-appointments'), $b['service_name']);
		wp_mail(get_option('admin_email'), $admin_subject, $admin_body);
		if (is_email($provider['email']) && $provider['email'] !== get_option('admin_email')) wp_mail($provider['email'], $admin_subject, $admin_body);
	}

	/** Tell the customer the request waits for the provider's approval or decline, with a link to the reservation page. */
	private static function send_customer_awaiting_approval($booking_id) {
		$b = self::reservation($booking_id);
		$provider = $b ? Vachr_Appointment_Data::get_provider($b['provider_id']) : null;
		if (!$b || !$provider || !is_email($b['customer_email'])) return;
		[$subject, $message] = Vachr_Appointment_Util::in_language($b['language'], static function () use ($b, $provider) {
			$lines = self::summary_lines($b, Vachr_Appointment_Util::text($provider, $b['language']));
			$lines[] = '';
			$lines[] = __('Your reservation is waiting for the provider to confirm or decline it. We will email you as soon as they decide.', 'vachr-appointments');
			/* translators: %s: URL of the customer reservation page */
			$lines[] = sprintf(__('Follow the status on your reservation page: %s', 'vachr-appointments'), Vachr_Appointment_Portal::url((int) $b['id']));
			return [
				/* translators: %s: service name */
				sprintf(__('Reservation awaiting confirmation: %s', 'vachr-appointments'), $b['service_name']),
				__('Thank you for your reservation request.', 'vachr-appointments') . "\n\n" . implode("\n", $lines),
			];
		});
		wp_mail($b['customer_email'], $subject, $message);
	}

	private static function provider_decision_url($id, $token, $decision) {
		return add_query_arg([
			'action' => 'vachr_appointment_provider_decision',
			'id' => (int) $id,
			'key' => (string) $token,
			'decision' => $decision,
		], admin_url('admin-post.php'));
	}

	private static function send_provider_approval_request($booking_id, $token) {
		$b = self::reservation($booking_id);
		$provider = $b ? Vachr_Appointment_Data::get_provider($b['provider_id']) : null;
		if (!$b || !$provider || !is_email($provider['email'])) return;
		$lines = self::summary_lines($b, Vachr_Appointment_Util::text($provider, ''));
		$lines[] = trim($b['customer_name'] . ' ' . $b['customer_lastname']);
		$lines[] = (string) $b['customer_email'];
		if ($b['customer_phone'] !== '') $lines[] = (string) $b['customer_phone'];
		if ($b['note'] !== '') $lines[] = __('Customer note:', 'vachr-appointments') . ' ' . $b['note'];
		if (!empty($b['is_overtime'])) $lines[] = __('This is an overtime request and needs your approval.', 'vachr-appointments');
		$lines[] = '';
		$lines[] = __('Approve this request:', 'vachr-appointments') . ' ' . self::provider_decision_url($booking_id, $token, 'approve');
		$lines[] = __('Decline this request:', 'vachr-appointments') . ' ' . self::provider_decision_url($booking_id, $token, 'decline');
		return wp_mail($provider['email'], __('Appointment approval requested', 'vachr-appointments'), implode("\n", $lines));
	}

	/** Admin override for a provider approval request; online payments still begin only after approval. */
	public static function approve_from_admin($booking_id) {
		$b = self::reservation($booking_id);
		if (!$b || $b['status'] !== 'awaiting_provider') return false;
		$t = self::t();
		global $wpdb;
		$deposit = (float) ($b['deposit_amount'] ?? 0);
		$deadline = $deposit > 0 ? Vachr_Appointment_Deposit_Payments::deadline($b['appt_date'], $b['start_time'], (int) $b['deposit_hold_minutes']) : null;
		if ($deposit > 0 && (!$deadline || strtotime($deadline . ' UTC') <= time())) return false;
		if ($b['payment_method'] === 'online' && (float) $b['total_price'] > 0) {
			$checkout = self::create_checkout((int) $b['id'], $deposit > 0 ? $deposit : (float) $b['total_price'], $b['currency'], $b['customer_email'], home_url('/'), $b['language']);
			if (empty($checkout['url'])) return false;
			$updated = $wpdb->update($t['reservations'], ['status' => 'pending', 'payment_status' => 'pending', 'payment_ref' => $checkout['id'], 'approval_token_hash' => null, 'deposit_expires_at' => $deadline], ['id' => (int) $b['id'], 'status' => 'awaiting_provider']);
			if ($updated) {
				if ($deposit > 0) self::send_deposit_request((int) $b['id']);
				/* translators: 1: reservation number, 2: service name, 3: appointment date, 4: appointment time, 5: payment URL. */
				wp_mail($b['customer_email'], __('Your appointment was approved — payment required', 'vachr-appointments'), sprintf(__('The provider approved reservation #%1$d for %2$s on %3$s at %4$s. Complete payment here: %5$s', 'vachr-appointments'), $b['id'], $b['service_name'], $b['appt_date'], substr($b['start_time'], 0, 5), $checkout['url']));
			}
			return (bool) $updated;
		}
		if ($deposit > 0 && $b['payment_method'] === 'bank') {
			$updated = $wpdb->update($t['reservations'], ['status' => 'pending', 'payment_status' => 'pending', 'approval_token_hash' => null, 'deposit_expires_at' => $deadline], ['id' => (int) $b['id'], 'status' => 'awaiting_provider']);
			if ($updated) self::send_deposit_request((int) $b['id']);
			return (bool) $updated;
		}
		$updated = $wpdb->update($t['reservations'], ['status' => 'confirmed', 'payment_status' => (float) $b['total_price'] > 0 ? 'unpaid' : 'none', 'approval_token_hash' => null], ['id' => (int) $b['id'], 'status' => 'awaiting_provider']);
		if ($updated) {
			self::send_emails((int) $b['id']);
			Vachr_Appointment_Webhooks::fire('booking_confirmed', (int) $b['id']);
		}
		return (bool) $updated;
	}

	/** Provider links are bearer credentials. GET only displays a confirmation page; the POST performs the decision. */
	public static function handle_provider_decision() {
		$input = strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET'))) === 'POST' ? wp_unslash($_POST) : wp_unslash($_GET);
		$id = absint($input['id'] ?? 0);
		$token = sanitize_text_field($input['key'] ?? '');
		$decision = sanitize_key($input['decision'] ?? '');
		$b = self::reservation($id);
		$valid_token = $b && $b['status'] === 'awaiting_provider' && !empty($b['approval_token_hash'])
			&& preg_match('/^[a-f0-9]{64}$/', $token) && hash_equals((string) $b['approval_token_hash'], hash('sha256', $token));
		if (!$valid_token || !in_array($decision, ['approve', 'decline'], true)) {
			wp_die(esc_html__('This approval link is invalid or has already been used.', 'vachr-appointments'), 403);
		}
		if (strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET'))) !== 'POST') {
			$title = $decision === 'approve' ? __('Approve appointment request', 'vachr-appointments') : __('Decline appointment request', 'vachr-appointments');
			$button = $decision === 'approve' ? __('Approve appointment', 'vachr-appointments') : __('Decline appointment', 'vachr-appointments');
			$url = esc_url(self::provider_decision_url($id, $token, $decision));
			$nonce = wp_nonce_field('vachr_appointment_provider_decision_' . $id . '_' . $decision, '_wpnonce', false, false);
			$reservation_description = sprintf(
				/* translators: 1: reservation number, 2: service name, 3: appointment date, 4: appointment time. */
				__('Reservation #%1$d for %2$s on %3$s at %4$s.', 'vachr-appointments'),
				$id,
				$b['service_name'],
				$b['appt_date'],
				substr($b['start_time'], 0, 5)
			);
			$html = '<div style="max-width:620px;margin:40px auto;font:16px/1.5 sans-serif"><h1>' . esc_html($title) . '</h1><p>' . esc_html($reservation_description) . '</p><form method="post" action="' . $url . '"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="key" value="' . esc_attr($token) . '"><input type="hidden" name="decision" value="' . esc_attr($decision) . '">' . $nonce . '<button type="submit" style="padding:10px 18px">' . esc_html($button) . '</button></form></div>';
			$allowed_html = [
				'div' => ['style' => true],
				'h1' => [],
				'p' => [],
				'form' => ['method' => true, 'action' => true],
				'input' => ['type' => true, 'name' => true, 'value' => true],
				'button' => ['type' => true, 'style' => true],
			];
			wp_die(wp_kses($html, $allowed_html), esc_html($title), ['response' => 200]);
		}
		check_admin_referer('vachr_appointment_provider_decision_' . $id . '_' . $decision);

		global $wpdb;
		$t = self::t();
		$lock = 'vachr_appointment_' . (int) $b['provider_id'];
		if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) wp_die(esc_html__('Please try again in a moment.', 'vachr-appointments'), 503);
		$message = '';
		try {
			$b = self::reservation($id);
			if (!$b || $b['status'] !== 'awaiting_provider' || !hash_equals((string) $b['approval_token_hash'], hash('sha256', $token))) {
				wp_die(esc_html__('This approval link is invalid or has already been used.', 'vachr-appointments'), 403);
			}
			if ($decision === 'decline') {
				$wpdb->update($t['reservations'], ['status' => 'cancelled', 'approval_token_hash' => null], ['id' => $id, 'status' => 'awaiting_provider']);
				Vachr_Appointment_Waitlist::reservation_freed($b);
				Vachr_Appointment_Webhooks::fire('booking_declined', $id);
				/* translators: 1: reservation number, 2: service name, 3: appointment date, 4: appointment time. */
				wp_mail($b['customer_email'], __('Appointment request declined', 'vachr-appointments'), sprintf(__('The provider could not accept reservation #%1$d for %2$s on %3$s at %4$s. Please choose another time.', 'vachr-appointments'), $id, $b['service_name'], $b['appt_date'], substr($b['start_time'], 0, 5)));
				$message = __('The request was declined. The customer has been notified.', 'vachr-appointments');
			} elseif ($b['payment_method'] === 'online' && (float) $b['total_price'] > 0) {
				$deposit = (float) ($b['deposit_amount'] ?? 0);
				$deadline = $deposit > 0 ? Vachr_Appointment_Deposit_Payments::deadline($b['appt_date'], $b['start_time'], (int) $b['deposit_hold_minutes']) : null;
				if ($deposit > 0 && (!$deadline || strtotime($deadline . ' UTC') <= time())) wp_die(esc_html__('This appointment has already started. Please contact the customer.', 'vachr-appointments'), '', ['response' => 409]);
				$checkout = self::create_checkout($id, $deposit > 0 ? $deposit : (float) $b['total_price'], $b['currency'], $b['customer_email'], home_url('/'), $b['language']);
				if (empty($checkout['url'])) {
					$wpdb->update($t['reservations'], ['status' => 'cancelled', 'payment_status' => 'failed', 'approval_token_hash' => null], ['id' => $id, 'status' => 'awaiting_provider']);
					/* translators: %d: reservation number. */
					wp_mail($b['customer_email'], __('Payment link unavailable', 'vachr-appointments'), sprintf(__('Your appointment request #%d was approved, but the payment service could not create a payment link. Please contact us.', 'vachr-appointments'), $id));
					/* translators: %d: reservation number. */
					wp_mail(get_option('admin_email'), __('Appointment payment link could not be created', 'vachr-appointments'), sprintf(__('Reservation #%d was approved, but its checkout link could not be created.', 'vachr-appointments'), $id));
					$message = __('The request was approved, but the payment link could not be created. The site administrator has been notified.', 'vachr-appointments');
				} else {
					$wpdb->update($t['reservations'], ['status' => 'pending', 'payment_status' => 'pending', 'payment_ref' => $checkout['id'], 'approval_token_hash' => null, 'deposit_expires_at' => $deadline], ['id' => $id, 'status' => 'awaiting_provider']);
					if ($deposit > 0) self::send_deposit_request($id);
					/* translators: 1: reservation number, 2: service name, 3: appointment date, 4: appointment time, 5: payment URL. */
					wp_mail($b['customer_email'], __('Your appointment was approved — payment required', 'vachr-appointments'), sprintf(__('The provider approved reservation #%1$d for %2$s on %3$s at %4$s. Complete payment here: %5$s', 'vachr-appointments'), $id, $b['service_name'], $b['appt_date'], substr($b['start_time'], 0, 5), $checkout['url']));
					$message = __('The request was approved. The customer has been sent a payment link.', 'vachr-appointments');
				}
			} elseif ((float) ($b['deposit_amount'] ?? 0) > 0 && $b['payment_method'] === 'bank') {
				$deadline = Vachr_Appointment_Deposit_Payments::deadline($b['appt_date'], $b['start_time'], (int) $b['deposit_hold_minutes']);
				if (!$deadline || strtotime($deadline . ' UTC') <= time()) wp_die(esc_html__('This appointment has already started. Please contact the customer.', 'vachr-appointments'), '', ['response' => 409]);
				$wpdb->update($t['reservations'], ['status' => 'pending', 'payment_status' => 'pending', 'approval_token_hash' => null, 'deposit_expires_at' => $deadline], ['id' => $id, 'status' => 'awaiting_provider']);
				self::send_deposit_request($id);
				$message = __('The request was approved. The customer has been sent the deposit payment details.', 'vachr-appointments');
			} else {
				$wpdb->update($t['reservations'], ['status' => 'confirmed', 'payment_status' => (float) $b['total_price'] > 0 ? 'unpaid' : 'none', 'approval_token_hash' => null], ['id' => $id, 'status' => 'awaiting_provider']);
				self::send_emails($id);
				Vachr_Appointment_Webhooks::fire('booking_confirmed', $id);
				$message = __('The request was approved. The customer has been sent a confirmation.', 'vachr-appointments');
			}
		} finally {
			$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
		wp_die('<div style="max-width:620px;margin:40px auto;font:16px/1.5 sans-serif"><h1>' . esc_html__('Appointment request processed', 'vachr-appointments') . '</h1><p>' . esc_html($message) . '</p></div>', esc_html__('Appointment request processed', 'vachr-appointments'), ['response' => 200]);
	}

	/** Printable proforma invoice (unpaid) or receipt (paid). Access: signed link from the email, or an admin. */
	public static function handle_receipt() {
		$id = absint(wp_unslash($_GET['id'] ?? 0)); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- authorised by signed key below.
		$key = sanitize_text_field(wp_unslash($_GET['key'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if (!current_user_can('manage_options') && !hash_equals(hash_hmac('sha256', 'appt-receipt-' . $id, wp_salt('auth')), $key)) {
			wp_die(esc_html__('Permission denied.', 'vachr-appointments'), 403);
		}
		$b = self::reservation($id);
		$provider = $b ? Vachr_Appointment_Data::get_provider($b['provider_id']) : null;
		if (!$b || !$provider) wp_die(esc_html__('Reservation not found.', 'vachr-appointments'), 404);
		$document_language = Vachr_Appointment_Util::lang_code(get_option('vachr_appointment_invoice_language', '')) ?: $b['language'];
		Vachr_Appointment_Util::in_language($document_language, static function () use ($b, $provider) {
			self::render_receipt($b, $provider);
		});
		exit;
	}

	private static function render_receipt(array $b, array $provider) {
		$paid = $b['payment_status'] === 'paid';
		$prefix = sanitize_text_field((string) get_option('vachr_appointment_invoice_prefix', ''));
		$date = strtotime((string) ($b['created_at'] ?? '')) ?: current_time('timestamp');
		$format = sanitize_text_field((string) get_option('vachr_appointment_invoice_number_format', '{prefix}{id}'));
		if ($format === '') $format = '{prefix}{id}';
		$number = strtr($format, [
			'{prefix}' => $prefix,
			'{id}' => str_pad((string) $b['id'], 6, '0', STR_PAD_LEFT),
			'{yyyy}' => wp_date('Y', $date),
			'{yy}' => wp_date('y', $date),
			'{mm}' => wp_date('m', $date),
			'{dd}' => wp_date('d', $date),
		]);
		$title = $paid ? __('Receipt', 'vachr-appointments') : __('Proforma invoice', 'vachr-appointments');
		$supplier = array_filter([
			get_option('vachr_appointment_supplier_name', ''),
			get_option('vachr_appointment_supplier_street', ''),
			trim(get_option('vachr_appointment_supplier_zip', '') . ' ' . get_option('vachr_appointment_supplier_city', '')),
			get_option('vachr_appointment_supplier_country_name', ''),
			get_option('vachr_appointment_supplier_company_id', '') !== '' ? (get_option('vachr_appointment_supplier_company_id_label', '') ?: __('Company ID', 'vachr-appointments')) . ': ' . get_option('vachr_appointment_supplier_company_id', '') : '',
			get_option('vachr_appointment_supplier_vat_id', '') !== '' ? (get_option('vachr_appointment_supplier_vat_id_label', '') ?: __('VAT ID', 'vachr-appointments')) . ': ' . get_option('vachr_appointment_supplier_vat_id', '') : '',
			get_option('vachr_appointment_supplier_tax_note', ''),
		], 'strlen');
		$money = static function ($v) use ($b) { return number_format_i18n((float) $v, 2) . ' ' . $b['currency']; };
		$when = wp_date(get_option('date_format'), strtotime($b['appt_date'])) . ' ' . substr($b['start_time'], 0, 5) . '–' . substr($b['end_time'], 0, 5);

		nocache_headers();
		header('Content-Type: text/html; charset=utf-8');
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>' . esc_html($title . ' ' . $number) . '</title>';
		$receipt_css = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointment-receipt.css';
		$receipt_js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointment-receipt.js';
		wp_enqueue_style('vachr-appointments-receipt', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointment-receipt.css', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($receipt_css));
		wp_enqueue_script('vachr-appointments-receipt', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointment-receipt.js', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($receipt_js), true);
		wp_print_styles('vachr-appointments-receipt');
		echo '</head><body>';
		echo '<h1>' . esc_html($title . ' ' . $number) . '</h1>';
		echo '<div class="cols"><div><strong>' . esc_html__('Supplier', 'vachr-appointments') . '</strong><br />' . implode('<br />', array_map('esc_html', $supplier)) . '</div>';
		echo '<div><strong>' . esc_html__('Customer', 'vachr-appointments') . '</strong><br />' . esc_html(trim($b['customer_name'] . ' ' . $b['customer_lastname'])) . '<br />' . esc_html($b['customer_email']) . '</div></div>';
		echo '<p>' . esc_html($when) . ' – ' . esc_html(Vachr_Appointment_Util::text($provider, $b['language'])) . '</p>';
		echo '<table><thead><tr><th>' . esc_html__('Item', 'vachr-appointments') . '</th><th class="r">' . esc_html__('Amount', 'vachr-appointments') . '</th></tr></thead><tbody>';
		$overtime_fee = max(0, (float) ($b['overtime_fee'] ?? 0));
		$service_total = max(0, (float) $b['total_price'] - $overtime_fee);
		echo '<tr><td>' . esc_html($b['service_name']) . '</td><td class="r">' . esc_html($money($service_total)) . '</td></tr>';
		if ($overtime_fee > 0) echo '<tr><td>' . esc_html__('Overtime surcharge', 'vachr-appointments') . '</td><td class="r">' . esc_html($money($overtime_fee)) . '</td></tr>';
		echo '<tr><th class="r">' . esc_html__('Total', 'vachr-appointments') . '</th><th class="r">' . esc_html($money($b['total_price'])) . '</th></tr></tbody></table>';
		if ((float) ($b['deposit_amount'] ?? 0) > 0) {
			echo '<p>' . esc_html__('Deposit', 'vachr-appointments') . ': ' . esc_html($money($b['deposit_amount'])) . '<br>' . esc_html__('Amount paid', 'vachr-appointments') . ': ' . esc_html($money($b['amount_paid']));
			if ($b['status'] !== 'cancelled') echo '<br>' . esc_html__('Amount due', 'vachr-appointments') . ': ' . esc_html($money(Vachr_Appointment_Deposit_Payments::amount_due($b)));
			echo '</p>';
		}
		$payment_label = $paid ? __('Paid', 'vachr-appointments') : ((float) ($b['amount_paid'] ?? 0) > 0 ? __('Partially paid', 'vachr-appointments') : __('Unpaid', 'vachr-appointments'));
		echo '<p><strong>' . esc_html($payment_label) . '</strong></p>';
		$deposit_expired = (float) ($b['deposit_amount'] ?? 0) > 0 && $b['status'] === 'pending' && (!empty($b['deposit_expires_at']) && strtotime($b['deposit_expires_at'] . ' UTC') <= time());
		if (!$paid && $b['payment_method'] === 'bank' && $b['status'] !== 'cancelled' && !$deposit_expired) {
			$bank_amount = (float) ($b['deposit_amount'] ?? 0) > 0 ? Vachr_Appointment_Deposit_Payments::amount_due($b) : (float) $b['total_price'];
			$bank = self::bank_info((int) $b['id'], $b['language'], $b['currency'], $bank_amount);
			echo wp_kses_post($bank['instructions']) . '<p>' . esc_html__('Payment reference', 'vachr-appointments') . ': ' . esc_html($bank['reference']) . '</p>';
			if ($bank['qr'] !== '') {
				Vachr_Appointment_Payment_QR::render($bank['qr'], __('Bank transfer (QR)', 'vachr-appointments'));
				Vachr_Appointment_Payment_QR::render_assets();
			}
		}
		echo '<p class="noprint"><button type="button" class="vachr-appointment-print">' . esc_html__('Print', 'vachr-appointments') . '</button></p>';
		wp_print_footer_scripts();
		echo '</body></html>';
	}
}
// phpcs:enable

Vachr_Appointment_Booking::init();
