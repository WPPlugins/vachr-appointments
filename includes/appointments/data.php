<?php
/**
 * Loading of providers, services and offers (a provider performing a service) for the appointments module.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

// Custom tables, queried directly on purpose.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
class Vachr_Appointment_Data {
	private static function t() {
		return Vachr_Appointment_DB::tables();
	}

	private static function decode_field_keys($json) {
		if ($json === null || $json === '') return null;
		$keys = json_decode((string) $json, true);
		return is_array($keys) ? array_values(array_filter(array_map('sanitize_key', array_filter($keys, 'is_scalar')))) : null;
	}

	public static function complexity_labels() {
		return ['simple' => __('Simple', 'vachr-appointments'), 'medium' => __('Medium', 'vachr-appointments'), 'complex' => __('Complex', 'vachr-appointments')];
	}

	public static function complexity($value) {
		return in_array($value, ['simple', 'medium', 'complex'], true) ? $value : 'medium';
	}

	/** Ignore legacy break steps; patterns that contained only breaks do not restrict bookings. */
	public static function service_patterns($patterns) {
		if (!is_array($patterns)) return [];
		$result = [];
		foreach ($patterns as $pattern) {
			if (!is_array($pattern)) continue;
			$levels = array_values(array_filter($pattern, static function ($level) { return in_array($level, ['simple', 'medium', 'complex'], true); }));
			if ($levels) $result[] = $levels;
		}
		return $result;
	}

	/** @return array|null Service with translations and per-currency prices; time window in minutes (or null). */
	public static function get_service($id) {
		$all = self::services(false);
		return $all[(int) $id] ?? null;
	}

	/** Services keyed by id. */
	public static function services($active_only = true) {
		global $wpdb;
		$t = self::t();
		$rows = $wpdb->get_results("SELECT * FROM {$t['services']} " . ($active_only ? "WHERE status = 'active' " : '') . 'ORDER BY sort_order, name, id', ARRAY_A) ?: [];
		$prices = [];
		foreach ($wpdb->get_results("SELECT * FROM {$t['service_prices']} ORDER BY currency", ARRAY_A) ?: [] as $r) {
			$prices[(int) $r['service_id']][$r['currency']] = (float) $r['price'];
		}
		$out = [];
		foreach ($rows as $r) {
			$out[(int) $r['id']] = [
				'id' => (int) $r['id'],
				'name' => $r['name'],
				'description' => (string) $r['description'],
				'complexity' => self::complexity($r['complexity'] ?? 'medium'),
				'duration' => max(1, (int) $r['duration']),
				'buffer_after' => (int) $r['buffer_after'],
				'time_from' => $r['time_from'] === null ? null : Vachr_Appointment_Util::to_minutes($r['time_from']),
				'time_to' => $r['time_to'] === null ? null : Vachr_Appointment_Util::to_minutes($r['time_to']),
				'status' => $r['status'],
				'registered_only' => !empty($r['registered_only']),
				'waitlist_enabled' => isset($r['waitlist_enabled']) && !empty($r['waitlist_enabled']),
				// null = every custom field (services saved before fields were assignable); array = only the listed field keys.
				'custom_field_keys' => self::decode_field_keys($r['custom_field_keys'] ?? null),
				'i18n' => Vachr_Appointment_Util::decode_i18n($r['i18n']),
				'prices' => $prices[(int) $r['id']] ?? [],
			];
		}
		return $out;
	}

	/** Provider with weekly schedule, offers and translations; null when it does not exist. */
	public static function get_provider($id) {
		$all = self::providers(false, (int) $id);
		return $all[(int) $id] ?? null;
	}

	/** Providers keyed by id, in display order. $only restricts the result to one id. */
	public static function providers($active_only = true, $only = 0) {
		global $wpdb;
		$t = self::t();
		$where = [];
		if ($active_only) $where[] = "status = 'active'";
		if ($only) $where[] = $wpdb->prepare('id = %d', $only);
		$rows = $wpdb->get_results("SELECT * FROM {$t['providers']}" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY sort_order, name, id', ARRAY_A) ?: [];
		if (!$rows) return [];
		$ids = implode(',', array_map('intval', array_column($rows, 'id')));

		$ranges = [];
		$starts = [];
		foreach ($wpdb->get_results("SELECT * FROM {$t['hours']} WHERE provider_id IN ({$ids}) ORDER BY weekday, start_time", ARRAY_A) ?: [] as $h) {
			$s = Vachr_Appointment_Util::to_minutes($h['start_time']);
			if ($h['kind'] === 'start') {
				$starts[(int) $h['provider_id']][(int) $h['weekday']][] = $s;
			} elseif ($h['end_time'] !== null) {
				$has_break = !empty($h['break_start']) && !empty($h['break_end']);
				$ranges[(int) $h['provider_id']][(int) $h['weekday']][] = [
					$s,
					Vachr_Appointment_Util::to_minutes($h['end_time']),
					$has_break ? Vachr_Appointment_Util::to_minutes($h['break_start']) : null,
					$has_break ? Vachr_Appointment_Util::to_minutes($h['break_end']) : null,
				];
			}
		}

		$prices = [];
		foreach ($wpdb->get_results("SELECT * FROM {$t['provider_service_prices']} WHERE provider_id IN ({$ids})", ARRAY_A) ?: [] as $r) {
			$prices[(int) $r['provider_id']][(int) $r['service_id']][$r['currency']] = (float) $r['price'];
		}
		$offers = [];
		foreach ($wpdb->get_results("SELECT * FROM {$t['provider_services']} WHERE provider_id IN ({$ids})", ARRAY_A) ?: [] as $r) {
			$offers[(int) $r['provider_id']][(int) $r['service_id']] = [
				'duration' => $r['duration'] === null ? null : max(1, (int) $r['duration']),
				'time_from' => $r['time_from'] === null ? null : Vachr_Appointment_Util::to_minutes($r['time_from']),
				'time_to' => $r['time_to'] === null ? null : Vachr_Appointment_Util::to_minutes($r['time_to']),
				'weekdays' => Vachr_Appointment_Util::csv_ints($r['weekdays'], 1, 7),
				'prices' => $prices[(int) $r['provider_id']][(int) $r['service_id']] ?? [],
			];
		}

		$out = [];
		foreach ($rows as $r) {
			$pid = (int) $r['id'];
			$overtime_fees = json_decode((string) ($r['overtime_fees'] ?? ''), true);
			$patterns = json_decode((string) ($r['complexity_patterns'] ?? ''), true);
			$out[$pid] = [
				'id' => $pid,
				'name' => $r['name'],
				'bio' => (string) $r['bio'],
				'photo_url' => $r['photo_url'],
				'link_url' => (string) ($r['link_url'] ?? ''),
				'email' => $r['email'],
				'phone' => (string) ($r['phone'] ?? ''),
				'status' => $r['status'],
				'registered_only' => !empty($r['registered_only']),
				'complexity_patterns' => self::service_patterns($patterns),
				'mode' => $r['mode'] === 'fixed' ? 'fixed' : 'free',
				'step_minutes' => max(1, (int) $r['step_minutes']),
				'gap_minutes' => (int) $r['gap_minutes'],
				'min_notice_hours' => (int) $r['min_notice_hours'],
				'max_advance_days' => (int) $r['max_advance_days'],
				'closed_dates' => (string) $r['closed_dates'],				'require_confirmation' => !empty($r['require_confirmation']),
				'overtime_enabled' => !empty($r['overtime_enabled']),
				'overtime_slots' => (string) ($r['overtime_slots'] ?? ''),
				'overtime_fees' => is_array($overtime_fees) ? $overtime_fees : [],
				'overtime_mode' => in_array(($r['overtime_mode'] ?? 'standard'), ['standard', 'fill', 'paid_gaps'], true) ? $r['overtime_mode'] : 'standard',
				'overtime_max_gap' => max(0, min(240, (int) ($r['overtime_max_gap'] ?? 30))),
				'payment_methods' => (string) $r['payment_methods'],
				'bank_accounts' => is_array($bank_accounts = json_decode((string) ($r['bank_accounts'] ?? ''), true)) ? $bank_accounts : [],
				'online_payment' => is_array($online_payment = json_decode((string) ($r['online_payment'] ?? ''), true)) ? $online_payment : [],
				'i18n' => Vachr_Appointment_Util::decode_i18n($r['i18n']),
				'ranges' => $ranges[$pid] ?? [],
				'starts' => $starts[$pid] ?? [],
				'offers' => $offers[$pid] ?? [],
			];
		}
		return $out;
	}

	/**
	 * Effective settings of a provider performing a service: duration, cleanup buffer, time-of-day window,
	 * allowed weekdays and prices per currency (the provider's own price wins over the service price). Null when not offered.
	 */
	public static function offer(array $provider, array $service) {
		$link = $provider['offers'][$service['id']] ?? null;
		if ($link === null || $service['status'] !== 'active') return null;
		return [
			'service_id' => $service['id'],
			'provider_id' => $provider['id'],
			'complexity' => self::complexity($service['complexity'] ?? 'medium'),
			'duration' => $link['duration'] ?? $service['duration'],
			'buffer' => $service['buffer_after'],
			'time_from' => $link['time_from'] ?? $service['time_from'],
			'time_to' => $link['time_to'] ?? $service['time_to'],
			'weekdays' => $link['weekdays'],
			'prices' => $link['prices'] + $service['prices'],
		];
	}

	/** Offers of a service by active providers, optionally restricted to one provider and/or a list of IDs. */
	public static function offers_for_service($service_id, $provider_id = 0, $provider_ids = []) {
		$service = self::get_service($service_id);
		if (!$service || $service['status'] !== 'active') return [];
		$provider_ids = Vachr_Appointment_Util::record_ids($provider_ids);
		$out = [];
		foreach (self::providers(true, (int) $provider_id) as $provider) {
			if ($provider_ids && !in_array($provider['id'], $provider_ids, true)) continue;
			$offer = self::offer($provider, $service);
			if ($offer) $out[] = [$provider, $offer];
		}
		return $out;
	}

	/** Filter public offers against a verified customer session. */
	public static function customer_offers(array $offers, $email = null) {
		$verified = Vachr_Appointment_Customer_Login::verified_email();
		$allowed = $verified !== '' && ($email === null || strtolower(trim((string) $email)) === $verified);
		return array_values(array_filter($offers, static function ($pair) use ($allowed) {
			$service = Vachr_Appointment_Data::get_service($pair[1]['service_id']);
			return $service && ($allowed || (empty($service['registered_only']) && empty($pair[0]['registered_only'])));
		}));
	}

	/** Currency to use for an offer: the requested one if it has a price, else base currency, else the first priced one. */
	public static function resolve_currency(array $offer, $requested) {
		$all = array_keys($offer['prices']);
		if (!$all) return Vachr_Appointment_Util::base_currency();
		$requested = strtoupper((string) $requested);
		if (in_array($requested, $all, true)) return $requested;
		$base = Vachr_Appointment_Util::base_currency();
		return in_array($base, $all, true) ? $base : $all[0];
	}

	/** Per-started-half-hour surcharge for an overtime appointment in its selected currency. */
	public static function overtime_surcharge(array $provider, array $offer, $currency, $date = '', $start = null, array $busy = []) {
		$rate = max(0, (float) ($provider['overtime_fees'][strtoupper((string) $currency)] ?? 0));
		$duration = max(0, (int) ($offer['duration'] ?? 0));
		if ($duration <= 0 || $rate <= 0) return 0.0;
		$blocks = ceil($duration / 30);
		if (($provider['overtime_mode'] ?? 'standard') === 'paid_gaps' && $date !== '' && $start !== null) {
			$gap_blocks = 0;
			foreach (Vachr_Appointment_Engine::overtime_intervals($provider, $date) as [$from, $to]) {
				$until = min((int) $start, $to);
				if ($until <= $from) continue;
				$cursor = $from;
				$intervals = array_values($busy);
				usort($intervals, static function ($a, $b) { return (int) $a[0] <=> (int) $b[0]; });
				foreach ($intervals as [$busy_from, $busy_to]) {
					if ($busy_to <= $cursor || $busy_from >= $until) continue;
					$gap_end = min($until, max($cursor, $busy_from));
					if ($gap_end > $cursor) $gap_blocks += (int) ceil(($gap_end - $cursor) / 30);
					$cursor = max($cursor, min($until, $busy_to));
					if ($cursor >= $until) break;
				}
				if ($cursor < $until) $gap_blocks += (int) ceil(($until - $cursor) / 30);
			}
			$blocks += $gap_blocks;
		}
		return round($rate * $blocks, 2);
	}

	/** Payment methods the visitor may choose with this provider, limited to what the site has configured. */
	public static function payment_methods(array $provider) {
		$allowed = array_map('trim', explode(',', $provider['payment_methods']));
		$out = [];
		if (in_array('online', $allowed, true) && Vachr_Appointment_Util::online_provider((int) $provider['id']) !== '') $out[] = 'online';
		if (in_array('bank', $allowed, true) && Vachr_Appointment_Payment_QR::has_accounts((int) $provider['id'])) $out[] = 'bank';
		if (in_array('cash', $allowed, true)) $out[] = 'cash';
		return $out;
	}
}
// phpcs:enable
