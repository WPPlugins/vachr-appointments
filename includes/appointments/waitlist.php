<?php
/**
 * Waiting list of the appointments module.
 *
 * A customer who finds a time (or all times) taken can wait for specific start times or for any time of a service.
 * When a reservation is cancelled or its hold expires, the freed start time is offered by email: either to everyone
 * waiting at once or to one person after another when the previous one does not confirm in time. The email link opens
 * a page where the customer confirms the time; the first confirmation wins, later ones are told the time is gone.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

// Custom tables, queried directly on purpose.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
class Vachr_Appointment_Waitlist {
	const CRON_HOOK = 'vachr_appointment_waitlist_tick';
	const LOCK = 'vachr_appointment_waitlist';
	const PAGE = 'vachr-appointment-waitlist';
	const HOLD_CHECK_OPTION = 'vachr_appointment_waitlist_hold_check';
	const URGENT_OFFER_MINUTES = 60;

	private static $lock_depth = 0;

	public static function init() {
		add_action('rest_api_init', [__CLASS__, 'register_routes']);
		add_action('admin_post_vachr_appointment_waitlist_offer', [__CLASS__, 'handle_offer']);
		add_action('admin_post_nopriv_vachr_appointment_waitlist_offer', [__CLASS__, 'handle_offer']);
		add_action('admin_post_vachr_appointment_waitlist_remove', [__CLASS__, 'handle_remove']);
		add_filter('cron_schedules', [__CLASS__, 'cron_schedules']);
		add_action(self::CRON_HOOK, [__CLASS__, 'tick']);
		add_action('init', [__CLASS__, 'schedule']);
	}

	private static function t() {
		return Vachr_Appointment_DB::tables();
	}

	/** Waiting list parameters with defaults and limits applied. */
	public static function settings() {
		return [
			'mode' => get_option('vachr_appointment_waitlist_mode', 'sequential') === 'simultaneous' ? 'simultaneous' : 'sequential',
			'offer_minutes' => max(1, (int) get_option('vachr_appointment_waitlist_offer_minutes', 30)),
			'max_notified' => max(0, (int) get_option('vachr_appointment_waitlist_max_notified', 0)),
			'entry_days' => max(1, (int) get_option('vachr_appointment_waitlist_entry_days', 30)),
			'max_slots' => max(1, (int) get_option('vachr_appointment_waitlist_max_slots', 10)),
		];
	}

	public static function cron_schedules($schedules) {
		$schedules['vachr_appointment_five_minutes'] = ['interval' => 5 * MINUTE_IN_SECONDS, 'display' => __('Every 5 minutes', 'vachr-appointments')];
		return $schedules;
	}

	public static function schedule() {
		if (!wp_next_scheduled(self::CRON_HOOK)) wp_schedule_event(time() + MINUTE_IN_SECONDS, 'vachr_appointment_five_minutes', self::CRON_HOOK);
	}

	public static function deactivate() {
		wp_clear_scheduled_hook(self::CRON_HOOK);
	}

	private static function lock() {
		global $wpdb;
		if (self::$lock_depth > 0) {
			self::$lock_depth++;
			return true;
		}
		if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', self::LOCK)) !== 1) return false;
		self::$lock_depth = 1;
		return true;
	}

	private static function unlock() {
		global $wpdb;
		if (--self::$lock_depth > 0) return;
		self::$lock_depth = 0;
		$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::LOCK));
	}

	/* ------------------------------------------------------------------
	 * Joining the list (public REST route)
	 * ---------------------------------------------------------------- */

	public static function register_routes() {
		register_rest_route('vachr-appointments/v1', '/appointments/waitlist', ['methods' => 'POST', 'callback' => [__CLASS__, 'rest_join'], 'permission_callback' => '__return_true']);
	}

	public static function rest_join($req) {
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
		$service = Vachr_Appointment_Data::get_service((int) ($data['service_id'] ?? 0));
		if (!$service || $service['status'] !== 'active' || !$service['waitlist_enabled']) return $fail('waitlist_unavailable', 404);
		$provider_id = (int) ($data['provider_id'] ?? 0);
		$provider_ids = Vachr_Appointment_Util::record_ids($data['provider_ids'] ?? []);
		$offers = Vachr_Appointment_Data::offers_for_service($service['id'], $provider_id, $provider_ids);
		if (!$offers) return $fail('service_not_found', 404);
		if ($provider_ids) $provider_ids = array_map(static function ($pair) { return (int) $pair[0]['id']; }, $offers);

		$name = $text('first_name');
		$lastname = $text('last_name');
		$email = sanitize_email((string) ($data['email'] ?? ''));
		if ($name === '' || $lastname === '' || !is_email($email)) return $fail('invalid_contact');
		$offers = Vachr_Appointment_Data::customer_offers($offers, $email);
		if (!$offers) return $fail('customer_sign_in_required', 403);
		$provider_ids = array_map(static function ($pair) { return (int) $pair[0]['id']; }, $offers);
		$registered_customer = Vachr_Appointment_Customer_Login::verified_email() === strtolower(trim($email)) ? 1 : 0;
		if (empty($data['consent'])) return $fail('consent_required');
		$phone = Vachr_Appointment_Countries::normalize_phone($text('phone', 64), $text('phone_prefix', 8));
		if ($phone === null) return $fail('invalid_phone');
		$language = Vachr_Appointment_Util::lang_code($text('language', 10));
		$custom = Vachr_Appointment_Booking::parse_custom_fields($data, $language);
		if ($custom['error'] !== '') return $fail($custom['error']);

		$settings = self::settings();
		$anytime = !empty($data['anytime']);
		$requested = is_array($data['slots'] ?? null) ? $data['slots'] : [];
		if (count($requested) > $settings['max_slots']) return $fail('too_many_slots');
		$slots = [];
		foreach ($requested as $slot) {
			$date = is_array($slot) ? sanitize_text_field((string) ($slot['date'] ?? '')) : '';
			$start = is_array($slot) ? sanitize_text_field((string) ($slot['start'] ?? '')) : '';
			if (!Vachr_Appointment_Util::valid_date($date) || !preg_match('/^\d{2}:\d{2}$/', $start)) return $fail('invalid_slot');
			$minute = Vachr_Appointment_Util::to_minutes($start);
			$exists = false;
			foreach ($offers as [$provider, $offer]) {
				if (!in_array($minute, Vachr_Appointment_Engine::day_starts($provider, $offer, $date, [], false), true)) continue;
				$busy_now = Vachr_Appointment_Engine::busy($provider['id'], $date, $date)[$date] ?? [];
				// Overtime that the fill mode has not opened yet cannot be waited for.
				if (in_array($minute, Vachr_Appointment_Engine::day_starts($provider, $offer, $date, $busy_now, false), true) && !in_array($minute, Vachr_Appointment_Engine::day_starts($provider, $offer, $date, $busy_now), true)) continue;
				$exists = true;
				$busy = Vachr_Appointment_Engine::busy($provider['id'], $date, $date)[$date] ?? [];
				// A time that someone can book right now needs no waiting.
				if (in_array($minute, Vachr_Appointment_Engine::day_starts($provider, $offer, $date, $busy), true)) return new WP_REST_Response(['error' => 'slot_free', 'date' => $date, 'start' => $start], 409);
			}
			if (!$exists) return $fail('invalid_slot');
			$slots[$date . ' ' . $start] = [$date, Vachr_Appointment_Util::minutes_to_time($minute)];
		}
		if (!$slots && !$anytime) return $fail('no_slots');

		global $wpdb;
		$t = self::t();
		$saved = $wpdb->query($wpdb->prepare(
			"INSERT INTO {$t['waitlist']} (service_id, provider_id, provider_ids, registered_customer, anytime, first_name, last_name, email, phone, country, street, customer_language, note, custom_fields, language, return_url, status, expires_at)
			 VALUES (%d, %d, %s, %d, %d, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, 'waiting', DATE_ADD(NOW(), INTERVAL %d DAY))",
			$service['id'], $provider_id, implode(',', $provider_ids), $registered_customer, $anytime ? 1 : 0, $name, $lastname, $email, $phone,
			Vachr_Appointment_Countries::sanitize($text('country', 2)), $text('street', 190), Vachr_Appointment_Util::lang_code($text('customer_language', 10)),
			mb_substr(sanitize_textarea_field((string) ($data['note'] ?? '')), 0, 2000), $custom['json'], $language,
			mb_substr(wp_validate_redirect((string) $req->get_header('referer'), home_url('/')), 0, 500), $settings['entry_days']
		));
		$id = (int) $wpdb->insert_id;
		if (!$saved || !$id) return $fail('save_failed', 500);
		foreach ($slots as [$date, $time]) {
			$wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$t['waitlist_slots']} (waitlist_id, appt_date, start_time) VALUES (%d, %s, %s)", $id, $date, $time));
		}
		self::send_joined_email($id);
		return new WP_REST_Response(['ok' => true, 'waitlist_id' => $id], 200);
	}

	private static function entry($id) {
		global $wpdb;
		$t = self::t();
		return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['waitlist']} WHERE id = %d", (int) $id), ARRAY_A) ?: null;
	}

	private static function when_text($date, $time) {
		return wp_date(get_option('date_format'), strtotime($date)) . ' ' . substr((string) $time, 0, 5);
	}

	private static function send_joined_email($id) {
		global $wpdb;
		$t = self::t();
		$w = self::entry($id);
		$service = $w ? Vachr_Appointment_Data::get_service($w['service_id']) : null;
		if (!$w || !$service) return;
		$slots = $wpdb->get_results($wpdb->prepare("SELECT appt_date, start_time FROM {$t['waitlist_slots']} WHERE waitlist_id = %d ORDER BY appt_date, start_time", $id), ARRAY_A) ?: [];
		$settings = self::settings();
		[$subject, $body] = Vachr_Appointment_Util::in_language($w['language'], static function () use ($w, $service, $slots, $settings) {
			$lines = [
				__('You are on the waiting list.', 'vachr-appointments'),
				/* translators: %s: service name */
				sprintf(__('Service: %s', 'vachr-appointments'), Vachr_Appointment_Util::text($service, $w['language'])),
			];
			if (!empty($w['anytime'])) $lines[] = __('You are waiting for: any free time of this service', 'vachr-appointments');
			if ($slots) {
				$lines[] = __('You are waiting for these times:', 'vachr-appointments');
				foreach ($slots as $s) $lines[] = '- ' . self::when_text($s['appt_date'], $s['start_time']);
			}
			$lines[] = '';
			$lines[] = __('If one of these times becomes free, we will send you an email with a link to confirm the reservation.', 'vachr-appointments');
			/* translators: %d: number of days */
			$lines[] = sprintf(__('Your waiting list entry stays active for %d days.', 'vachr-appointments'), $settings['entry_days']);
			/* translators: %s: service name */
			return [sprintf(__('Waiting list: %s', 'vachr-appointments'), Vachr_Appointment_Util::text($service, $w['language'])), implode("\n", $lines)];
		});
		wp_mail($w['email'], $subject, $body);
	}

	/* ------------------------------------------------------------------
	 * Offering freed times
	 * ---------------------------------------------------------------- */

	/** Call when a reservation stopped occupying its time (cancelled, declined, moved away, deleted). */
	public static function reservation_freed($b) {
		if (!is_array($b) || empty($b['provider_id']) || empty($b['appt_date'])) return;
		self::process_day((int) $b['provider_id'], $b['appt_date'], Vachr_Appointment_Util::to_minutes($b['start_time']), Vachr_Appointment_Util::to_minutes($b['end_time']) + (int) $b['buffer_minutes']);
	}

	/** A customer who got a reservation of a service no longer waits for it: close their waiting entries and pass their open offers on. */
	public static function reservation_booked($email, $service_id) {
		global $wpdb;
		$t = self::t();
		$entries = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$t['waitlist']} WHERE status = 'waiting' AND email = %s AND service_id = %d", (string) $email, (int) $service_id));
		if (!$entries) return;
		$ids = implode(',', array_map('intval', $entries));
		$open = $wpdb->get_results("SELECT provider_id, appt_date, start_time FROM {$t['waitlist_offers']} WHERE waitlist_id IN ({$ids}) AND status = 'sent'", ARRAY_A) ?: [];
		$wpdb->query("UPDATE {$t['waitlist']} SET status = 'cancelled' WHERE id IN ({$ids}) AND status = 'waiting'");
		$wpdb->query("UPDATE {$t['waitlist_offers']} SET status = 'closed' WHERE waitlist_id IN ({$ids}) AND status = 'sent'");
		foreach ($open as $o) self::retry_slot((int) $service_id, (int) $o['provider_id'], $o['appt_date'], Vachr_Appointment_Util::to_minutes($o['start_time']));
	}

	/** Offer the free start times of a provider on a day that overlap the freed interval [from, to) in minutes. */
	public static function process_day($provider_id, $date, $from = null, $to = null) {
		global $wpdb;
		$t = self::t();
		$service_ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT service_id FROM {$t['waitlist']} WHERE status = 'waiting' AND expires_at > NOW() AND provider_id IN (0, %d)", (int) $provider_id));
		if (!$service_ids) return;
		$provider = Vachr_Appointment_Data::get_provider($provider_id);
		if (!$provider || $provider['status'] !== 'active' || !self::lock()) return;
		try {
			$busy = Vachr_Appointment_Engine::busy($provider_id, $date, $date)[$date] ?? [];
			foreach ($service_ids as $service_id) {
				$service = Vachr_Appointment_Data::get_service((int) $service_id);
				$offer = $service && $service['status'] === 'active' && $service['waitlist_enabled'] ? Vachr_Appointment_Data::offer($provider, $service) : null;
				if (!$offer) continue;
				$block = Vachr_Appointment_Engine::block_minutes($provider, $offer);
				foreach (Vachr_Appointment_Engine::day_starts($provider, $offer, $date, $busy) as $start) {
					if ($from !== null && !($start < $to && $from < $start + $block)) continue;
					self::offer_slot($service, $provider, $date, $start);
				}
			}
		} finally {
			self::unlock();
		}
	}

	/** Offer one free start time again, e.g. when the previous offer expired or was declined. */
	private static function retry_slot($service_id, $provider_id, $date, $start) {
		$service = Vachr_Appointment_Data::get_service((int) $service_id);
		$provider = Vachr_Appointment_Data::get_provider((int) $provider_id);
		if (!$service || !$provider || $provider['status'] !== 'active' || !$service['waitlist_enabled']) return;
		$offer = Vachr_Appointment_Data::offer($provider, $service);
		if (!$offer || !self::slot_is_free($provider, $offer, $date, $start) || !self::lock()) return;
		try {
			self::offer_slot($service, $provider, $date, $start);
		} finally {
			self::unlock();
		}
	}

	private static function slot_is_free(array $provider, array $offer, $date, $start) {
		$busy = Vachr_Appointment_Engine::busy($provider['id'], $date, $date)[$date] ?? [];
		return in_array((int) $start, Vachr_Appointment_Engine::day_starts($provider, $offer, $date, $busy), true);
	}

	/** Send the offers of a free start time to the waiting people allowed by the mode. Call with the lock held. */
	private static function offer_slot(array $service, array $provider, $date, $start) {
		global $wpdb;
		$t = self::t();
		$settings = self::settings();
		$offer = Vachr_Appointment_Data::offer($provider, $service);
		if (!$offer) return;
		$block = Vachr_Appointment_Engine::block_minutes($provider, $offer);
		$time = Vachr_Appointment_Util::minutes_to_time($start);
		$active = (int) $wpdb->get_var($wpdb->prepare(
			"SELECT COUNT(*) FROM {$t['waitlist_offers']} WHERE provider_id = %d AND appt_date = %s AND start_time = %s AND status = 'sent' AND expires_at > NOW()",
			$provider['id'], $date, $time
		));
		$entries = $wpdb->get_results($wpdb->prepare(
			"SELECT w.*, COALESCE(c.urgent_patient, 0) AS is_urgent FROM {$t['waitlist']} w
			 LEFT JOIN {$t['customers']} c ON LOWER(c.email) = LOWER(w.email) AND c.archived_at IS NULL
			 WHERE w.status = 'waiting' AND w.expires_at > NOW() AND w.service_id = %d AND w.provider_id IN (0, %d)
			 AND (w.anytime = 1 OR EXISTS (SELECT 1 FROM {$t['waitlist_slots']} s WHERE s.waitlist_id = w.id AND s.appt_date = %s AND s.start_time = %s))
			 AND NOT EXISTS (SELECT 1 FROM {$t['waitlist_offers']} o WHERE o.waitlist_id = w.id AND o.provider_id = %d AND o.appt_date = %s AND o.start_time = %s AND o.status <> 'closed')
			 AND NOT EXISTS (SELECT 1 FROM {$t['waitlist_offers']} o WHERE o.waitlist_id = w.id AND o.provider_id = %d AND o.appt_date = %s AND o.status = 'sent' AND o.expires_at > NOW()
				 AND TIME_TO_SEC(o.start_time) < TIME_TO_SEC(%s) + (%d * 60) AND TIME_TO_SEC(%s) < TIME_TO_SEC(o.start_time) + (%d * 60))
			 ORDER BY is_urgent DESC, w.created_at, w.id",
			$service['id'], $provider['id'], $date, $time, $provider['id'], $date, $time,
			$provider['id'], $date, $time, $block, $time, $block
		), ARRAY_A) ?: [];
		$entries = array_values(array_filter($entries, static function ($entry) use ($provider, $service) {
			if ((!empty($provider['registered_only']) || !empty($service['registered_only'])) && empty($entry['registered_customer'])) return false;
			$ids = Vachr_Appointment_Util::record_ids($entry['provider_ids'] ?? '');
			return !$ids || in_array((int) $provider['id'], $ids, true);
		}));
		if (!$entries) return;
		$active_urgent = (int) $wpdb->get_var($wpdb->prepare(
			"SELECT COUNT(*) FROM {$t['waitlist_offers']} o
			 JOIN {$t['waitlist']} w ON w.id = o.waitlist_id
			 JOIN {$t['customers']} c ON LOWER(c.email) = LOWER(w.email) AND c.archived_at IS NULL
			 WHERE o.provider_id = %d AND o.appt_date = %s AND o.start_time = %s AND o.status = 'sent' AND o.expires_at > NOW() AND c.urgent_patient = 1",
			$provider['id'], $date, $time
		));
		// Keep the slot for an already-notified urgent patient, even if regular entries arrive later.
		if ($active_urgent > 0) return;
		$urgent_entries = array_values(array_filter($entries, static function ($entry) { return !empty($entry['is_urgent']); }));
		$normal_entries = array_values(array_filter($entries, static function ($entry) { return empty($entry['is_urgent']); }));
		if ($urgent_entries) {
			// An urgent patient who is waiting takes precedence over regular offers already sent for this slot.
			if ($active > 0) {
				$wpdb->query($wpdb->prepare(
					"UPDATE {$t['waitlist_offers']} o
					 JOIN {$t['waitlist']} w ON w.id = o.waitlist_id
					 LEFT JOIN {$t['customers']} c ON LOWER(c.email) = LOWER(w.email) AND c.archived_at IS NULL
					 SET o.status = 'closed'
					 WHERE o.provider_id = %d AND o.appt_date = %s AND o.start_time = %s AND o.status = 'sent' AND w.service_id = %d AND COALESCE(c.urgent_patient, 0) = 0",
					$provider['id'], $date, $time, $service['id']
				));
			}
			foreach ($urgent_entries as $entry) {
				$urgent_minutes = max(self::URGENT_OFFER_MINUTES, $settings['offer_minutes'] + 1);
				if (self::send_offer($entry, $service, $provider, $date, $time, $urgent_minutes)) return;
			}
			// If urgent mail could not be sent, do not leave the slot without a normal offer.
			$wpdb->query($wpdb->prepare(
				"UPDATE {$t['waitlist_offers']} o
				 JOIN {$t['waitlist']} w ON w.id = o.waitlist_id
				 LEFT JOIN {$t['customers']} c ON LOWER(c.email) = LOWER(w.email) AND c.archived_at IS NULL
				 SET o.status = 'sent'
				 WHERE o.provider_id = %d AND o.appt_date = %s AND o.start_time = %s AND o.status = 'closed' AND o.expires_at > NOW()
				 AND w.status = 'waiting' AND w.service_id = %d AND COALESCE(c.urgent_patient, 0) = 0",
				$provider['id'], $date, $time, $service['id']
			));
			$active = (int) $wpdb->get_var($wpdb->prepare(
				"SELECT COUNT(*) FROM {$t['waitlist_offers']} WHERE provider_id = %d AND appt_date = %s AND start_time = %s AND status = 'sent' AND expires_at > NOW()",
				$provider['id'], $date, $time
			));
			$entries = $normal_entries;
		}
		if (!$entries) return;
		if ($settings['mode'] === 'sequential') {
			$room = $active > 0 ? 0 : 1;
		} else {
			$room = $settings['max_notified'] > 0 ? max(0, $settings['max_notified'] - $active) : PHP_INT_MAX;
		}
		if ($room < 1) return;
		foreach ($entries as $entry) {
			if ($room < 1) break;
			if (self::send_offer($entry, $service, $provider, $date, $time, $settings['offer_minutes'])) $room--;
		}
	}

	private static function offer_url($offer_id, $token) {
		return add_query_arg(['action' => 'vachr_appointment_waitlist_offer', 'id' => (int) $offer_id, 'key' => (string) $token], admin_url('admin-post.php'));
	}

	private static function send_offer(array $entry, array $service, array $provider, $date, $time, $minutes) {
		global $wpdb;
		$t = self::t();
		$token = bin2hex(random_bytes(32));
		$reopened = $wpdb->query($wpdb->prepare(
			"UPDATE {$t['waitlist_offers']} SET token_hash = %s, status = 'sent', sent_at = NOW(), expires_at = DATE_ADD(NOW(), INTERVAL %d MINUTE)
			 WHERE waitlist_id = %d AND provider_id = %d AND appt_date = %s AND start_time = %s AND status = 'closed'",
			hash('sha256', $token), $minutes, $entry['id'], $provider['id'], $date, $time
		));
		$offer_id = $reopened ? (int) $wpdb->get_var($wpdb->prepare(
			"SELECT id FROM {$t['waitlist_offers']} WHERE waitlist_id = %d AND provider_id = %d AND appt_date = %s AND start_time = %s",
			$entry['id'], $provider['id'], $date, $time
		)) : 0;
		$inserted = $offer_id ? 1 : $wpdb->query($wpdb->prepare(
			"INSERT IGNORE INTO {$t['waitlist_offers']} (waitlist_id, provider_id, appt_date, start_time, token_hash, status, expires_at)
			 VALUES (%d, %d, %s, %s, %s, 'sent', DATE_ADD(NOW(), INTERVAL %d MINUTE))",
			$entry['id'], $provider['id'], $date, $time, hash('sha256', $token), $minutes
		));
		if (!$inserted) return false;
		if (!$offer_id) $offer_id = (int) $wpdb->insert_id;
		$url = self::offer_url($offer_id, $token);
		[$subject, $body] = Vachr_Appointment_Util::in_language($entry['language'], static function () use ($entry, $service, $provider, $date, $time, $minutes, $url) {
			$name = Vachr_Appointment_Util::text($service, $entry['language']);
			$lines = [
				__('Good news! A time you were waiting for is available.', 'vachr-appointments'),
				/* translators: %s: service name */
				sprintf(__('Service: %s', 'vachr-appointments'), $name),
				/* translators: %s: name of the person performing the service */
				sprintf(__('Provider: %s', 'vachr-appointments'), Vachr_Appointment_Util::text($provider, $entry['language'])),
				/* translators: %s: date and time */
				sprintf(__('Date and time: %s', 'vachr-appointments'), self::when_text($date, $time)),
				'',
				__('Open this link and confirm the reservation:', 'vachr-appointments'),
				$url,
				'',
				/* translators: %d: number of minutes */
				sprintf(__('The link is valid for %d minutes. The time goes to the first person who confirms it, so it may already be gone when you open the link.', 'vachr-appointments'), $minutes),
			];
			/* translators: %s: service name */
			return [sprintf(__('A time is available: %s', 'vachr-appointments'), $name), implode("\n", $lines)];
		});
		if (wp_mail($entry['email'], $subject, $body)) return true;
		$wpdb->update($t['waitlist_offers'], ['status' => 'declined'], ['id' => $offer_id]);
		return false;
	}

	/** Cron: advance expired offers, notice expired online payment holds and close old entries. */
	public static function tick() {
		global $wpdb;
		$t = self::t();
		if (!self::lock()) return;
		try {
			$expired = $wpdb->get_results("SELECT o.id, o.provider_id, o.appt_date, o.start_time, w.service_id FROM {$t['waitlist_offers']} o JOIN {$t['waitlist']} w ON w.id = o.waitlist_id WHERE o.status = 'sent' AND o.expires_at <= NOW()", ARRAY_A) ?: [];
			if ($expired) {
				$wpdb->query("UPDATE {$t['waitlist_offers']} SET status = 'expired' WHERE id IN (" . implode(',', array_map('intval', array_column($expired, 'id'))) . ") AND status = 'sent'");
				$done = [];
				foreach ($expired as $o) {
					$key = $o['service_id'] . '|' . $o['provider_id'] . '|' . $o['appt_date'] . '|' . $o['start_time'];
					if (isset($done[$key])) continue;
					$done[$key] = true;
					self::retry_slot((int) $o['service_id'], (int) $o['provider_id'], $o['appt_date'], Vachr_Appointment_Util::to_minutes($o['start_time']));
				}
			}

			// Unpaid online reservations free their time silently when the hold ends.
			$now = (string) $wpdb->get_var('SELECT NOW()');
			$last = (string) get_option(self::HOLD_CHECK_OPTION, '');
			if ($last === '') $last = $now;
			$held = $wpdb->get_results($wpdb->prepare(
				"SELECT * FROM {$t['reservations']} WHERE status = 'pending' AND payment_method = 'online' AND deposit_amount = 0
				 AND created_at < DATE_SUB(%s, INTERVAL %d SECOND) AND created_at >= DATE_SUB(%s, INTERVAL %d SECOND)",
				$now, Vachr_Appointment_Engine::HOLD_SECONDS, $last, Vachr_Appointment_Engine::HOLD_SECONDS
			), ARRAY_A) ?: [];
			update_option(self::HOLD_CHECK_OPTION, $now, false);
			foreach ($held as $b) self::reservation_freed($b);

			$wpdb->query("UPDATE {$t['waitlist']} SET status = 'expired' WHERE status = 'waiting' AND (expires_at <= NOW()
				OR (anytime = 0 AND NOT EXISTS (SELECT 1 FROM {$t['waitlist_slots']} s WHERE s.waitlist_id = {$t['waitlist']}.id AND s.appt_date >= CURDATE())))");
		} finally {
			self::unlock();
		}
	}

	/* ------------------------------------------------------------------
	 * Confirmation page (link from the email)
	 * ---------------------------------------------------------------- */

	private static function page($title, $html, $status = 200) {
		wp_die('<div style="max-width:620px;margin:40px auto;font:16px/1.5 sans-serif"><h1>' . esc_html($title) . '</h1>' . wp_kses_post($html) . '</div>', esc_html($title), ['response' => absint($status)]);
	}

	private static function unavailable_page() {
		self::page(__('Sorry, this time is no longer available', 'vachr-appointments'), '<p>' . esc_html__('Sorry, the time was already taken or the confirmation link has expired. You stay on the waiting list for your other times and we will let you know if another one becomes free.', 'vachr-appointments') . '</p>');
	}

	/** Price and currency of an offer at a time, including the overtime surcharge. */
	private static function quote(array $provider, array $offer, $date, $start) {
		$currency = Vachr_Appointment_Data::resolve_currency($offer, '');
		$overtime = Vachr_Appointment_Engine::is_overtime_start($provider, $date, $start, (int) $offer['duration']);
		$busy = Vachr_Appointment_Engine::busy($provider['id'], $date, $date)[$date] ?? [];
		$fee = $overtime ? Vachr_Appointment_Data::overtime_surcharge($provider, $offer, $currency, $date, $start, $busy) : 0;
		return [$currency, round((float) ($offer['prices'][$currency] ?? 0) + $fee, 2)];
	}

	public static function handle_offer() {
		global $wpdb;
		$t = self::t();
		$is_post = strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET'))) === 'POST';
		$input = $is_post ? wp_unslash($_POST) : wp_unslash($_GET); // phpcs:ignore WordPress.Security.NonceVerification -- authorised by the secret link key.
		$id = absint($input['id'] ?? 0);
		$token = sanitize_text_field($input['key'] ?? '');
		$offer = $wpdb->get_row($wpdb->prepare("SELECT *, (expires_at > NOW()) AS is_live FROM {$t['waitlist_offers']} WHERE id = %d", $id), ARRAY_A);
		if (!$offer || !preg_match('/^[a-f0-9]{64}$/', $token) || !hash_equals((string) $offer['token_hash'], hash('sha256', $token))) {
			wp_die(esc_html__('This link is invalid.', 'vachr-appointments'), 403);
		}
		$entry = self::entry($offer['waitlist_id']);
		$service = $entry ? Vachr_Appointment_Data::get_service($entry['service_id']) : null;
		$provider = Vachr_Appointment_Data::get_provider($offer['provider_id']);
		$link_offer = $service && $provider ? Vachr_Appointment_Data::offer($provider, $service) : null;
		if (!$entry || !$link_offer) self::unavailable_page();

		$language = $entry['language'];
		$date = $offer['appt_date'];
		$start = Vachr_Appointment_Util::to_minutes($offer['start_time']);
		Vachr_Appointment_Util::in_language($language, static function () use ($offer, $entry, $service, $provider, $link_offer, $date, $start, $is_post, $input, $token, $id) {
			if ($offer['status'] === 'confirmed') {
				self::page(__('Reservation confirmed', 'vachr-appointments'), '<p>' . esc_html__('This time is already reserved for you. Check your email for the confirmation.', 'vachr-appointments') . '</p>');
			}
			if ($offer['status'] !== 'sent' || !(int) $offer['is_live'] || $entry['status'] !== 'waiting') self::unavailable_page();
			if (!self::slot_is_free($provider, $link_offer, $date, $start)) {
				self::close_slot_offers($provider['id'], $date, $offer['start_time']);
				self::unavailable_page();
			}
			$decision = sanitize_key($input['decision'] ?? '');
			if (!$is_post || !in_array($decision, ['confirm', 'decline', 'leave'], true)) {
				self::render_offer_form($offer, $entry, $service, $provider, $link_offer, $token, $id, '');
			}
			if ($decision === 'decline' || $decision === 'leave') {
				self::decline($offer, $entry, $decision === 'leave');
			}
			self::confirm($offer, $entry, $service, $provider, $link_offer, $token, $id, sanitize_key($input['payment_method'] ?? ''));
		});
		exit;
	}

	private static function render_offer_form(array $offer, array $entry, array $service, array $provider, array $link_offer, $token, $id, $error) {
		[$currency, $total] = self::quote($provider, $link_offer, $offer['appt_date'], Vachr_Appointment_Util::to_minutes($offer['start_time']));
		$language = $entry['language'];
		$html = '';
		if ($error !== '') $html .= '<p style="color:#b32d2e"><strong>' . esc_html($error) . '</strong></p>';
		$html .= '<p>' . esc_html(Vachr_Appointment_Util::text($service, $language)) . '<br>' . esc_html(Vachr_Appointment_Util::text($provider, $language)) . '<br><strong>' . esc_html(self::when_text($offer['appt_date'], $offer['start_time'])) . '</strong>';
		if ($total > 0) $html .= '<br>' . esc_html(sprintf(/* translators: %s: formatted price */ __('Total: %s', 'vachr-appointments'), number_format_i18n($total, 2) . ' ' . $currency));
		$html .= '</p><p>' . esc_html__('The time goes to the first person who confirms it.', 'vachr-appointments') . '</p>';
		$html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vachr_appointment_waitlist_offer"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="key" value="' . esc_attr($token) . '">';
		$methods = $total > 0 ? Vachr_Appointment_Data::payment_methods($provider) : [];
		if (!Vachr_Appointment_Payment_QR::account_for($currency, (int) $provider['id'])) $methods = array_values(array_diff($methods, ['bank']));
		if ($methods) {
			$labels = ['online' => __('Pay online by card', 'vachr-appointments'), 'bank' => __('Bank transfer', 'vachr-appointments'), 'cash' => __('Cash on the spot', 'vachr-appointments')];
			$html .= '<fieldset style="margin:12px 0"><legend><strong>' . esc_html__('Payment method', 'vachr-appointments') . '</strong></legend>';
			foreach ($methods as $i => $m) $html .= '<label style="display:block"><input type="radio" name="payment_method" value="' . esc_attr($m) . '"' . ($i === 0 ? ' checked' : '') . '> ' . esc_html($labels[$m] ?? $m) . '</label>';
			$html .= '</fieldset>';
		}
		$html .= '<p><button type="submit" name="decision" value="confirm" style="padding:10px 18px">' . esc_html__('Confirm reservation', 'vachr-appointments') . '</button> ';
		$html .= '<button type="submit" name="decision" value="decline" style="padding:10px 18px">' . esc_html__('No, thanks', 'vachr-appointments') . '</button></p>';
		$html .= '<p><button type="submit" name="decision" value="leave" style="padding:4px 10px">' . esc_html__('Remove me from the waiting list', 'vachr-appointments') . '</button></p></form>';
		self::page(__('Confirm your reservation', 'vachr-appointments'), $html);
	}

	/** Everyone else's pending offers of a time that is no longer free. */
	private static function close_slot_offers($provider_id, $date, $time, $except_offer_id = 0) {
		global $wpdb;
		$t = self::t();
		$wpdb->query($wpdb->prepare(
			"UPDATE {$t['waitlist_offers']} SET status = 'taken' WHERE provider_id = %d AND appt_date = %s AND start_time = %s AND status = 'sent' AND id <> %d",
			(int) $provider_id, $date, $time, (int) $except_offer_id
		));
	}

	private static function decline(array $offer, array $entry, $leave) {
		global $wpdb;
		$t = self::t();
		$wpdb->update($t['waitlist_offers'], ['status' => 'declined'], ['id' => (int) $offer['id'], 'status' => 'sent']);
		$slots = [[$entry['service_id'], $offer['provider_id'], $offer['appt_date'], $offer['start_time']]];
		if ($leave) {
			$open = $wpdb->get_results($wpdb->prepare("SELECT provider_id, appt_date, start_time FROM {$t['waitlist_offers']} WHERE waitlist_id = %d AND status = 'sent'", (int) $entry['id']), ARRAY_A) ?: [];
			foreach ($open as $o) $slots[] = [$entry['service_id'], $o['provider_id'], $o['appt_date'], $o['start_time']];
			$wpdb->update($t['waitlist'], ['status' => 'cancelled'], ['id' => (int) $entry['id']]);
			$wpdb->update($t['waitlist_offers'], ['status' => 'declined'], ['waitlist_id' => (int) $entry['id'], 'status' => 'sent']);
		}
		foreach ($slots as [$service_id, $provider_id, $date, $time]) self::retry_slot((int) $service_id, (int) $provider_id, $date, Vachr_Appointment_Util::to_minutes($time));
		self::page($leave ? __('You were removed from the waiting list', 'vachr-appointments') : __('Thank you for letting us know', 'vachr-appointments'), '<p>' . esc_html($leave ? __('We will not send you any more offers for this entry.', 'vachr-appointments') : __('The time was passed on. You stay on the waiting list for your other times.', 'vachr-appointments')) . '</p>');
	}

	private static function confirm(array $offer, array $entry, array $service, array $provider, array $link_offer, $token, $id, $method) {
		global $wpdb;
		$t = self::t();
		// Claim the offer first so a double click or two tabs cannot book twice.
		$claimed = $wpdb->query($wpdb->prepare("UPDATE {$t['waitlist_offers']} SET status = 'confirmed' WHERE id = %d AND status = 'sent' AND expires_at > NOW()", (int) $offer['id']));
		if (!$claimed) self::unavailable_page();
		$result = Vachr_Appointment_Booking::book_slot(
			[[$provider, $link_offer]],
			$offer['appt_date'],
			Vachr_Appointment_Util::to_minutes($offer['start_time']),
			['name' => $entry['first_name'], 'lastname' => $entry['last_name'], 'email' => $entry['email'], 'phone' => $entry['phone'], 'country' => $entry['country'], 'street' => $entry['street'], 'customer_language' => $entry['customer_language'], 'note' => (string) $entry['note'], 'verified_waitlist' => true, 'registered_waitlist' => !empty($entry['registered_customer'])],
			$entry['language'],
			'',
			$method,
			(string) ($entry['custom_fields'] ?? '') !== '' ? $entry['custom_fields'] : '[]',
			$entry['return_url']
		);
		if (empty($result['body']['booking_id'])) {
			$error = (string) ($result['body']['error'] ?? '');
			if ($error === 'slot_taken') {
				$wpdb->update($t['waitlist_offers'], ['status' => 'taken'], ['id' => (int) $offer['id']]);
				self::close_slot_offers($provider['id'], $offer['appt_date'], $offer['start_time']);
				self::unavailable_page();
			}
			$wpdb->update($t['waitlist_offers'], ['status' => 'sent'], ['id' => (int) $offer['id']]);
			$messages = ['invalid_payment' => __('Please choose a payment method.', 'vachr-appointments'), 'payment_failed' => __('The payment gateway could not be reached. Please try again or choose another payment method.', 'vachr-appointments')];
			self::render_offer_form($offer, $entry, $service, $provider, $link_offer, $token, $id, $messages[$error] ?? __('The reservation could not be saved. Please try again.', 'vachr-appointments'));
		}
		$body = $result['body'];
		$wpdb->update($t['waitlist'], ['status' => 'booked', 'reservation_id' => (int) $body['booking_id']], ['id' => (int) $entry['id']]);
		$wpdb->query($wpdb->prepare("UPDATE {$t['waitlist_offers']} SET status = 'closed' WHERE waitlist_id = %d AND status = 'sent'", (int) $entry['id']));
		self::close_slot_offers($provider['id'], $offer['appt_date'], $offer['start_time'], (int) $offer['id']);
		if (!empty($body['redirect_url'])) {
			wp_redirect($body['redirect_url']); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- hosted checkout of the payment provider.
			exit;
		}
		$html = '<p>' . esc_html(!empty($body['awaiting_provider_approval']) ? __('Your reservation request was sent to the provider. You will receive an email after it is reviewed.', 'vachr-appointments') : __('Thank you! Your reservation is confirmed. A confirmation was sent to your email.', 'vachr-appointments')) . '</p>';
		if (!empty($body['bank'])) {
			$html .= '<p>' . esc_html__('Please pay by bank transfer:', 'vachr-appointments') . '</p>' . wp_kses_post($body['bank']['instructions']) . '<p>' . esc_html__('Payment reference', 'vachr-appointments') . ': ' . esc_html($body['bank']['reference']) . '</p>';
			$html .= '<p><a href="' . esc_url(Vachr_Appointment_Portal::url((int) $body['booking_id'])) . '">' . esc_html__('Your reservation page', 'vachr-appointments') . '</a></p>';
		}
		self::page(__('Reservation confirmed', 'vachr-appointments'), $html);
	}

	/* ------------------------------------------------------------------
	 * Admin overview
	 * ---------------------------------------------------------------- */

	public static function handle_remove() {
		$id = absint($_GET['entry_id'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		if (!current_user_can('manage_options')) wp_die(esc_html__('Permission denied.', 'vachr-appointments'), 403);
		check_admin_referer('vachr_appointment_waitlist_remove_' . $id);
		global $wpdb;
		$t = self::t();
		$wpdb->delete($t['waitlist_offers'], ['waitlist_id' => $id]);
		$wpdb->delete($t['waitlist_slots'], ['waitlist_id' => $id]);
		$wpdb->delete($t['waitlist'], ['id' => $id]);
		wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'removed' => 1], admin_url('admin.php')));
		exit;
	}

	public static function page_admin() {
		if (!current_user_can('manage_options')) return;
		global $wpdb;
		$t = self::t();
		$rows = $wpdb->get_results("SELECT w.*, (SELECT COUNT(*) FROM {$t['waitlist_offers']} o WHERE o.waitlist_id = w.id) AS offers_sent FROM {$t['waitlist']} w ORDER BY (w.status = 'waiting') DESC, w.created_at DESC, w.id DESC LIMIT 500", ARRAY_A) ?: [];
		$services = Vachr_Appointment_Data::services(false);
		$providers = Vachr_Appointment_Data::providers(false);
		$labels = ['waiting' => __('Waiting', 'vachr-appointments'), 'booked' => __('Booked', 'vachr-appointments'), 'cancelled' => __('Cancelled', 'vachr-appointments'), 'expired' => __('Expired', 'vachr-appointments')];
		echo '<div class="wrap"><h1>' . esc_html__('Waiting list', 'vachr-appointments') . '</h1>';
		if (isset($_GET['removed'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Entry removed.', 'vachr-appointments') . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if (!$rows) {
			echo '<p>' . esc_html__('Nobody is waiting yet.', 'vachr-appointments') . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>#</th><th>' . esc_html__('Customer', 'vachr-appointments') . '</th><th>' . esc_html__('Service', 'vachr-appointments') . '</th><th>' . esc_html__('Provider', 'vachr-appointments') . '</th><th>' . esc_html__('Waiting for', 'vachr-appointments') . '</th><th>' . esc_html__('Status', 'vachr-appointments') . '</th><th>' . esc_html__('Offers sent', 'vachr-appointments') . '</th><th>' . esc_html__('Created', 'vachr-appointments') . '</th><th></th></tr></thead><tbody>';
		foreach ($rows as $w) {
			$slots = $wpdb->get_results($wpdb->prepare("SELECT appt_date, start_time FROM {$t['waitlist_slots']} WHERE waitlist_id = %d ORDER BY appt_date, start_time", (int) $w['id']), ARRAY_A) ?: [];
			$wanted = [];
			if (!empty($w['anytime'])) $wanted[] = esc_html__('Any time', 'vachr-appointments');
			foreach ($slots as $s) $wanted[] = esc_html($s['appt_date'] . ' ' . substr($s['start_time'], 0, 5));
			$remove = wp_nonce_url(admin_url('admin-post.php?action=vachr_appointment_waitlist_remove&entry_id=' . (int) $w['id']), 'vachr_appointment_waitlist_remove_' . (int) $w['id']);
			echo '<tr><td>' . (int) $w['id'] . '</td><td>' . esc_html(trim($w['first_name'] . ' ' . $w['last_name'])) . '<br><small>' . esc_html($w['email'] . ($w['phone'] !== '' ? ' · ' . $w['phone'] : '')) . '</small></td>';
			$provider_ids = (int) $w['provider_id'] ? [(int) $w['provider_id']] : Vachr_Appointment_Util::record_ids($w['provider_ids'] ?? '');
			$provider_names = array_map(static function ($id) use ($providers) { return $providers[$id]['name'] ?? '#' . $id; }, $provider_ids);
			echo '<td>' . esc_html($services[(int) $w['service_id']]['name'] ?? '#' . (int) $w['service_id']) . '</td><td>' . esc_html($provider_names ? implode(', ', $provider_names) : __('Anyone', 'vachr-appointments')) . '</td>';
			echo '<td>' . wp_kses_post(implode('<br>', $wanted)) . '</td><td>' . esc_html($labels[$w['status']] ?? $w['status']) . '</td><td>' . (int) $w['offers_sent'] . '</td><td>' . esc_html($w['created_at']) . '</td>';
			echo '<td><a class="submitdelete" href="' . esc_url($remove) . '" onclick="return confirm(\'' . esc_js(__('Remove this waiting list entry?', 'vachr-appointments')) . '\');">' . esc_html__('Remove', 'vachr-appointments') . '</a></td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
// phpcs:enable

Vachr_Appointment_Waitlist::init();
