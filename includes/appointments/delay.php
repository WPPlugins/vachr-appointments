<?php
/**
 * Provider delay: "I am running N minutes late today".
 *
 * Setting a delay (from the reception desk)
 *  - blocks the next N minutes of the provider's calendar, so nobody books a time they would have to wait for,
 *  - works out which of the following reservations of the day are really pushed back (a free gap in the calendar
 *    absorbs the delay, and then nobody after it is affected) and optionally emails those customers.
 * Reservations are never moved: the customer is only told about the expected later start.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

// Custom tables, queried directly on purpose.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
class Vachr_Appointment_Delay {
	const MAX_MINUTES = 240;

	private static function today() {
		return new DateTimeImmutable('now', wp_timezone());
	}

	/** Today's delay of a provider: ['minutes' => int, 'from' => minute of day it was set] or null. */
	public static function current($provider_id) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$row = $wpdb->get_row($wpdb->prepare(
			"SELECT minutes, from_minute FROM {$t['delays']} WHERE provider_id = %d AND appt_date = %s AND minutes > 0 ORDER BY id DESC LIMIT 1",
			(int) $provider_id, self::today()->format('Y-m-d')
		), ARRAY_A);
		return $row ? ['minutes' => (int) $row['minutes'], 'from' => (int) $row['from_minute']] : null;
	}

	/** Blocked intervals per date for Vachr_Appointment_Engine::busy(): [ymd => [[from, to], ...]] in minutes. */
	public static function blocks($provider_id, $from, $to) {
		$today = self::today()->format('Y-m-d');
		if ($today < $from || $today > $to) return [];
		$delay = self::current($provider_id);
		return $delay ? [$today => [[$delay['from'], min(1440, $delay['from'] + $delay['minutes'])]]] : [];
	}

	/**
	 * Reservations of the rest of today that start later because of a delay of $minutes beginning now.
	 * Returns [[reservation row, minutes late], ...] in time order; it ends at the first reservation the delay no longer reaches.
	 */
	public static function plan(array $provider, $minutes, $now_minute) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT id, start_time, end_time, buffer_minutes, service_name, customer_name, customer_email, language
			 FROM {$t['reservations']}
			 WHERE provider_id = %d AND appt_date = %s AND status IN ('confirmed', 'pending')
			 AND NOT (status = 'pending' AND ((deposit_amount > 0 AND deposit_expires_at IS NOT NULL AND deposit_expires_at <= UTC_TIMESTAMP()) OR (deposit_amount = 0 AND payment_method = 'online' AND created_at < (NOW() - INTERVAL %d SECOND))))
			 ORDER BY start_time, id",
			(int) $provider['id'], self::today()->format('Y-m-d'), Vachr_Appointment_Engine::HOLD_SECONDS
		), ARRAY_A) ?: [];
		$gap = (int) $provider['gap_minutes'];
		$free_at = $now_minute;
		$upcoming = [];
		foreach ($rows as $r) {
			$start = Vachr_Appointment_Util::to_minutes($r['start_time']);
			$busy_end = Vachr_Appointment_Util::to_minutes($r['end_time']) + (int) $r['buffer_minutes'] + $gap;
			if ($start <= $now_minute) $free_at = max($free_at, $busy_end);
			else $upcoming[] = [$r, $start, $busy_end];
		}
		$free_at += $minutes;
		$out = [];
		foreach ($upcoming as [$r, $start, $busy_end]) {
			$late = $free_at - $start;
			if ($late <= 0) break;
			$out[] = [$r, $late];
			$free_at = $busy_end + $late;
		}
		return $out;
	}

	/** Minutes a reservation of today is expected to start late because of the provider's delay (0 = on time or not today). */
	public static function late_for(array $provider, array $b) {
		$now = self::today();
		if (($b['appt_date'] ?? '') !== $now->format('Y-m-d') || !in_array($b['status'], ['pending', 'confirmed'], true)) return 0;
		$delay = self::current($provider['id']);
		if (!$delay) return 0;
		foreach (self::plan($provider, $delay['minutes'], (int) $now->format('G') * 60 + (int) $now->format('i')) as [$r, $late]) {
			if ((int) $r['id'] === (int) $b['id']) return $late;
		}
		return 0;
	}

	/**
	 * Public waiting room status of a provider: today's delay and the remaining reservations that start later (no personal data).
	 * Returns ['minutes' => int, 'upcoming' => [['time' => 'HH:MM', 'expected' => 'HH:MM'], ...]].
	 */
	public static function status(array $provider) {
		$now = self::today();
		$delay = self::current($provider['id']);
		$out = ['minutes' => $delay ? $delay['minutes'] : 0, 'upcoming' => []];
		if (!$delay) return $out;
		foreach (self::plan($provider, $delay['minutes'], (int) $now->format('G') * 60 + (int) $now->format('i')) as [$r, $late]) {
			$start = Vachr_Appointment_Util::to_minutes($r['start_time']);
			$new = ($start + $late) % 1440;
			$out['upcoming'][] = ['time' => substr($r['start_time'], 0, 5), 'expected' => sprintf('%02d:%02d', intdiv($new, 60), $new % 60), 'late' => $late];
		}
		return $out;
	}

	/**
	 * Sets (or with 0 minutes clears) today's delay of a provider.
	 * $limit: how many of the affected following reservations to notify (0 = all); $send: email them.
	 * Returns ['minutes', 'affected', 'emailed', 'no_email'].
	 */
	public static function set(array $provider, $minutes, $limit, $send) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$now = self::today();
		$minutes = max(0, min(self::MAX_MINUTES, (int) $minutes));
		$now_minute = (int) $now->format('G') * 60 + (int) $now->format('i');
		$wpdb->delete($t['delays'], ['provider_id' => (int) $provider['id'], 'appt_date' => $now->format('Y-m-d')]);
		$result = ['minutes' => $minutes, 'affected' => 0, 'emailed' => 0, 'no_email' => 0];
		if ($minutes <= 0) return $result;
		$saved = $wpdb->insert($t['delays'], ['provider_id' => (int) $provider['id'], 'appt_date' => $now->format('Y-m-d'), 'from_minute' => $now_minute, 'minutes' => $minutes]);
		if ($saved === false) {
			error_log('Vachr delay not saved: ' . $wpdb->last_error); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$result['error'] = 'db';
			return $result;
		}

		$plan = self::plan($provider, $minutes, $now_minute);
		if ($limit > 0) $plan = array_slice($plan, 0, $limit);
		$result['affected'] = count($plan);
		foreach ($plan as [$r, $late]) {
			if ($send) {
				$start = Vachr_Appointment_Util::to_minutes($r['start_time']);
				Vachr_Appointment_Webhooks::fire('delay_notice', $r, ['delay_minutes' => $late, 'delay_expected_time' => sprintf('%02d:%02d', intdiv(($start + $late) % 1440, 60), ($start + $late) % 60)]);
			}
			if (!is_email($r['customer_email'])) { $result['no_email']++; continue; }
			if ($send && self::notify($provider, $r, $late)) $result['emailed']++;
		}
		return $result;
	}

	private static function notify(array $provider, array $r, $late) {
		$start = Vachr_Appointment_Util::to_minutes($r['start_time']);
		[$subject, $body] = Vachr_Appointment_Util::in_language($r['language'], static function () use ($provider, $r, $late, $start) {
			$lang = Vachr_Appointment_Util::lang_code($r['language']);
			$who = Vachr_Appointment_Util::text($provider, $lang);
			$time = substr($r['start_time'], 0, 5);
			$new = sprintf('%02d:%02d', intdiv(($start + $late) % 1440, 60), ($start + $late) % 60);
			return [
				/* translators: %s: original start time, e.g. 10:30 */
				sprintf(__('Delay: your appointment at %s', 'vachr-appointments'), $time),
				trim(
					/* translators: 1: provider name, 2: delay in minutes */
					sprintf(__('%1$s is running about %2$d minutes late.', 'vachr-appointments'), $who, $late) . "\n" .
					/* translators: 1: service name, 2: original time, 3: expected new time */
					sprintf(__('Your appointment (%1$s) at %2$s will probably start around %3$s. We apologise for the delay.', 'vachr-appointments'), $r['service_name'], $time, $new) . "\n\n" .
						/* translators: %s: URL of the customer reservation page */
						sprintf(__('Follow the status on your reservation page: %s', 'vachr-appointments'), Vachr_Appointment_Portal::url((int) $r['id']))
				),
			];
		});
		return (bool) wp_mail($r['customer_email'], $subject, $body);
	}
}
// phpcs:enable
