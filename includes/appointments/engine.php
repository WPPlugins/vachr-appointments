<?php
/**
 * Availability engine of the appointments module.
 *
 * A start time of a provider is bookable when, for the chosen service,
 *  - it is a listed start (fixed mode) or on the step grid of a working range (free mode),
 *  - the whole service fits into the working range and into the time-of-day window of the service,
 *  - it does not touch a time off of the provider,
 *  - it respects minimum notice and how far ahead one may book,
 *  - and the occupied time [start, end + cleanup + provider gap) overlaps no other reservation of the provider,
 *    so there is always at least the provider's minimum pause between two reservations.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

// Custom tables, queried directly on purpose.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
class Vachr_Appointment_Engine {
	const HOLD_SECONDS = 1800; // unpaid online reservations hold their time this long

	/**
	 * Occupied intervals of a provider per date: [ymd => [[start, end_with_buffer], ...]] in minutes.
	 * Cancelled reservations and expired online payment holds are ignored.
	 * A provider's delay of today is added as a blocked interval unless $with_delay is false.
	 */
	public static function busy($provider_id, $from, $to, $exclude_id = 0, $with_delay = true) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT appt_date, start_time, end_time, buffer_minutes FROM {$t['reservations']}
			 WHERE provider_id = %d AND appt_date BETWEEN %s AND %s AND status <> 'cancelled' AND id <> %d
			 AND NOT (status = 'pending' AND payment_method = 'online' AND created_at < (NOW() - INTERVAL %d SECOND))",
			(int) $provider_id, $from, $to, (int) $exclude_id, self::HOLD_SECONDS
		), ARRAY_A) ?: [];
		$out = [];
		foreach ($rows as $r) {
			$out[$r['appt_date']][] = [Vachr_Appointment_Util::to_minutes($r['start_time']), Vachr_Appointment_Util::to_minutes($r['end_time']) + (int) $r['buffer_minutes']];
		}
		// A delay of the provider blocks the next minutes of today for new bookings.
		if ($with_delay) {
			foreach (Vachr_Appointment_Delay::blocks($provider_id, $from, $to) as $ymd => $blocks) {
				foreach ($blocks as $block) $out[$ymd][] = $block;
			}
		}
		// Events imported from an external calendar block the provider as well.
		if ($with_delay) {
			foreach (Vachr_Appointment_ICS::external_blocks($provider_id, $from, $to) as $ymd => $blocks) {
				foreach ($blocks as $block) $out[$ymd][] = $block;
			}
		}
		return $out;
	}

	/**
	 * Time off of a provider on a day, from lines "YYYY-MM-DD", "YYYY-MM-DD..YYYY-MM-DD" (whole days)
	 * and "YYYY-MM-DD HH:MM-HH:MM" (part of a day). Returns [whole_day, [[from, to], ...]].
	 */
	public static function time_off($closed_dates, $ymd) {
		$parts = [];
		foreach (preg_split('/\R/', (string) $closed_dates) as $line) {
			$line = trim($line);
			if ($line === '') continue;
			if (preg_match('/^(\d{4}-\d{2}-\d{2})\s+(\d{1,2}:\d{2})\s*[-–—]\s*(\d{1,2}:\d{2})$/u', $line, $m)) {
				if ($m[1] === $ymd) $parts[] = [Vachr_Appointment_Util::to_minutes($m[2]), Vachr_Appointment_Util::to_minutes($m[3])];
				continue;
			}
			$range = preg_split('/\s*(?:\.\.|–|—)\s*/u', $line);
			$from = $range[0];
			$to = $range[1] ?? $range[0];
			if ($ymd >= $from && $ymd <= $to) return [true, []];
		}
		return [false, $parts];
	}

	/**
	 * Bookable start times (minutes from midnight) of a provider on a day for an offer.
	 * $busy is the provider's occupied intervals of that day; pass [] and $apply_fill = false to list every possible start.
	 */
	public static function day_starts(array $provider, array $offer, $ymd, array $busy, $apply_fill = true, $ignore_notice = false) {
		$day = Vachr_Appointment_Util::valid_date($ymd);
		if (!$day) return [];
		$tz = wp_timezone();
		$now = new DateTimeImmutable('now', $tz);
		$today = $now->setTime(0, 0);
		if ($day < $today) return [];
		if ($provider['max_advance_days'] > 0 && $day > $today->modify('+' . (int) $provider['max_advance_days'] . ' days')) return [];
		$weekday = (int) $day->format('N');
		if ($offer['weekdays'] && !in_array($weekday, $offer['weekdays'], true)) return [];
		[$closed, $off] = self::time_off($provider['closed_dates'], $ymd);
		if ($closed) return [];

		$duration = (int) $offer['duration'];
		$candidates = [];
		if ($provider['mode'] === 'fixed') {
			foreach ($provider['starts'][$weekday] ?? [] as $s) $candidates[$s] = true;
		} else {
			$step = max(1, (int) $provider['step_minutes']);
			foreach ($provider['ranges'][$weekday] ?? [] as [$from, $to, $break_from, $break_to]) {
				for ($s = $from; $s + $duration <= $to; $s += $step) {
					if ($break_from !== null && $s < $break_to && $break_from < $s + $duration) continue;
					$candidates[$s] = true;
				}
			}
		}
		if (!empty($provider['overtime_enabled'])) {
			$overtime_block = $duration + (int) $offer['buffer'] + (int) $provider['gap_minutes'];
			foreach (self::overtime_intervals($provider, $ymd) as [$from, $to]) {
				for ($s = $from; $s + $overtime_block <= $to; $s += max(1, (int) $provider['step_minutes'])) $candidates[$s] = true;
			}
		}
		ksort($candidates);

		$earliest = $now->modify('+' . (int) $provider['min_notice_hours'] . ' hours');
		$block = $duration + (int) $offer['buffer'] + (int) $provider['gap_minutes'];
		$out = [];
		foreach (array_keys($candidates) as $s) {
			$e = $s + $duration;
			if ($e > 1440) continue;
			if ($offer['time_from'] !== null && $s < $offer['time_from']) continue;
			if ($offer['time_to'] !== null && $e > $offer['time_to']) continue;
			foreach ($off as [$a, $b]) {
				if ($s < $b && $a < $e) continue 2;
			}
			if (!$ignore_notice && $day->modify('+' . $s . ' minutes') <= $earliest) continue;
			foreach ($busy as [$bs, $be]) {
				if ($s < $be && $bs < $s + $block) continue 2;
			}
			$out[] = $s;
		}
		if ($apply_fill && ($provider['overtime_mode'] ?? 'standard') === 'fill' && self::has_paid_overtime($provider)) {
			$out = self::filter_overtime_fill($provider, $ymd, $out, $busy);
		}
		return $out;
	}

	private static function has_paid_overtime(array $provider) {
		foreach (($provider['overtime_fees'] ?? []) as $fee) if ((float) $fee > 0) return true;
		return false;
	}

	/** Keep paid overtime starts within the configured gap from the earliest unfilled overtime frontier. */
	private static function filter_overtime_fill(array $provider, $ymd, array $starts, array $busy) {
		$max_gap = max(0, min(240, (int) ($provider['overtime_max_gap'] ?? 30)));
		$overtime = self::overtime_intervals($provider, $ymd);
		$busy = array_values($busy);
		usort($busy, static function ($a, $b) { return (int) $a[0] <=> (int) $b[0]; });
		$out = [];
		foreach ($starts as $start) {
			if (!self::is_overtime_start($provider, $ymd, $start, 1)) {
				$out[] = $start;
				continue;
			}
			foreach ($overtime as [$from, $to]) {
				if ($start < $from || $start >= $to) continue;
				$frontier = $from;
				foreach ($busy as [$busy_from, $busy_to]) {
					if ($busy_to <= $frontier) continue;
					if ($busy_from > $frontier + $max_gap) break;
					$frontier = max($frontier, min($to, $busy_to));
					if ($frontier >= $to) break;
				}
				if ($start <= min($to, $frontier + $max_gap)) $out[] = $start;
				break;
			}
		}
		return $out;
	}

	/** One-off overtime as minutes before/after a date, plus support for older explicit time windows. */
	public static function overtime_intervals(array $provider, $ymd) {
		$out = [];
		foreach (preg_split('/\\R/', (string) ($provider['overtime_slots'] ?? '')) as $line) {
			$line = trim($line);
			if (preg_match('/^(\\d{4}-\\d{2}-\\d{2})\\s+\\+(\\d{1,4})\\s+\\+(\\d{1,4})$/', $line, $m) && $m[1] === $ymd) {
				$before = min(720, (int) $m[2]);
				$after = min(720, (int) $m[3]);
				$day = Vachr_Appointment_Util::valid_date($ymd);
				if (!$day) continue;
				$weekday = (int) $day->format('N');
				if (($provider['mode'] ?? 'free') === 'fixed') {
					$starts = array_map('intval', $provider['starts'][$weekday] ?? []);
					if (!$starts) continue;
					sort($starts);
					$first = reset($starts);
					$last = end($starts);
					$step = max(1, (int) ($provider['step_minutes'] ?? 15));
					if ($before > 0 && $first > 0) $out[] = [max(0, $first - $before), $first];
					if ($after > 0 && $last + $step < 1440) $out[] = [$last + $step, min(1440, $last + $step + $after)];
				} else {
					$ranges = $provider['ranges'][$weekday] ?? [];
					if (!$ranges) continue;
					usort($ranges, static function ($a, $b) { return (int) $a[0] <=> (int) $b[0]; });
					$first = (int) $ranges[0][0];
					$last_range = end($ranges);
					$last = (int) $last_range[1];
					if ($before > 0 && $first > 0) $out[] = [max(0, $first - $before), $first];
					if ($after > 0 && $last < 1440) $out[] = [$last, min(1440, $last + $after)];
				}
				continue;
			}
			if (!preg_match('/^(\\d{4}-\\d{2}-\\d{2})\\s+(\\d{1,2}:\\d{2})\\s*[-–—]\\s*(\\d{1,2}:\\d{2})$/u', $line, $m) || $m[1] !== $ymd) continue;
			$from = Vachr_Appointment_Util::to_minutes($m[2]);
			$to = Vachr_Appointment_Util::to_minutes($m[3]);
			if ($to > $from && $to <= 1440) $out[] = [$from, $to];
		}
		return $out;
	}

	public static function is_overtime_start(array $provider, $ymd, $start, $duration) {
		if (empty($provider['overtime_enabled'])) return false;
		$day = Vachr_Appointment_Util::valid_date($ymd);
		if (!$day) return false;
		$weekday = (int) $day->format('N');
		if ($provider['mode'] === 'fixed') {
			if (in_array((int) $start, $provider['starts'][$weekday] ?? [], true)) return false;
		} else {
			foreach ($provider['ranges'][$weekday] ?? [] as [$from, $to]) {
				if ($start >= $from && $start + $duration <= $to) return false;
			}
		}
		foreach (self::overtime_intervals($provider, $ymd) as [$from, $to]) {
			if ($start >= $from && $start + $duration <= $to) return true;
		}
		return false;
	}

	/** Occupied minutes after the start for an offer of a provider (service + cleanup + provider gap). */
	public static function block_minutes(array $provider, array $offer) {
		return (int) $offer['duration'] + (int) $offer['buffer'] + (int) $provider['gap_minutes'];
	}
}
// phpcs:enable
