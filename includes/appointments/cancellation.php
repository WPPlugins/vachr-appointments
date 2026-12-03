<?php
/**
 * Customer self-service cancellation: the policy (how long before the appointment, which cancellation fee) and the cancellation itself.
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Cancellation {
	const OPTION = 'vachr_appointment_cancellation';
	const RESTORE_ACTION = 'vachr_appointment_restore';

	public static function init() {
		add_action('admin_post_' . self::RESTORE_ACTION, [__CLASS__, 'handle_restore']);
		add_action('admin_post_nopriv_' . self::RESTORE_ACTION, [__CLASS__, 'handle_restore']);
		add_action(Vachr_Appointment_Waitlist::CRON_HOOK, [__CLASS__, 'expire_restores'], 5);
	}

	public static function defaults() {
		return ['enabled' => 0, 'tiers' => [['hours' => 48, 'fee' => 0], ['hours' => 24, 'fee' => 50]], 'late_allowed' => 0, 'late_fee' => 100];
	}

	/**
	 * A tier reads "cancelled at least <hours> hours before the start: fee <fee> % of the total". Tiers are stored with the
	 * longest notice first. Cancelling later than every tier is refused, or charged late_fee when late_allowed is set.
	 */
	public static function sanitize($value) {
		$value = is_array($value) ? $value : [];
		$tiers = [];
		foreach (is_array($value['tiers'] ?? null) ? array_slice($value['tiers'], 0, 20) : [] as $tier) {
			if (!is_array($tier) || !isset($tier['hours']) || trim((string) $tier['hours']) === '') continue;
			$tiers[max(0, min(8760, (int) $tier['hours']))] = round(max(0, min(100, (float) str_replace(',', '.', (string) ($tier['fee'] ?? 0)))), 2);
		}
		krsort($tiers);
		$clean_tiers = [];
		foreach ($tiers as $hours => $fee) $clean_tiers[] = ['hours' => $hours, 'fee' => $fee];
		return [
			'enabled' => empty($value['enabled']) ? 0 : 1,
			'tiers' => $clean_tiers,
			'late_allowed' => empty($value['late_allowed']) ? 0 : 1,
			'late_fee' => round(max(0, min(100, (float) str_replace(',', '.', (string) ($value['late_fee'] ?? 100)))), 2),
		];
	}

	public static function settings() {
		$stored = get_option(self::OPTION, null);
		return self::sanitize(is_array($stored) ? $stored : self::defaults());
	}

	/** Hours left until the appointment starts (negative once it has started). */
	private static function hours_left(array $b) {
		try {
			$start = new DateTimeImmutable($b['appt_date'] . ' ' . $b['start_time'], wp_timezone());
		} catch (Exception $e) {
			return -1.0;
		}
		return ($start->getTimestamp() - time()) / HOUR_IN_SECONDS;
	}

	/**
	 * What cancelling the reservation now would cost: ['fee_percent' => float, 'fee' => amount, 'refund' => amount of the total
	 * that is not kept], or null when the customer may not cancel it online.
	 */
	public static function quote(array $b) {
		$settings = self::settings();
		if (!$settings['enabled'] || !in_array($b['status'], ['awaiting_provider', 'pending', 'confirmed'], true)) return null;
		$left = self::hours_left($b);
		if ($left <= 0) return null;
		$percent = null;
		foreach ($settings['tiers'] as $tier) {
			if ($left >= $tier['hours']) { $percent = (float) $tier['fee']; break; }
		}
		if ($percent === null) {
			if (!$settings['late_allowed']) return null;
			$percent = (float) $settings['late_fee'];
		}
		$total = max(0, (float) $b['total_price']);
		$fee = round($total * $percent / 100, 2);
		$paid = (float) ($b['deposit_amount'] ?? 0) > 0 ? max(0, (float) $b['amount_paid']) : ($b['payment_status'] === 'paid' ? $total : 0);
		return ['fee_percent' => $percent, 'fee' => $fee, 'refund' => round(max(0, $paid - $fee), 2)];
	}

	/** Cancels on behalf of the customer. Returns the quote that was applied, or null when cancelling is not allowed. */
	public static function cancel(array $b) {
		global $wpdb;
		$lock = 'vachr_appointment_' . (int) $b['provider_id'];
		if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) return null;
		try {
		$b = Vachr_Appointment_Booking::reservation((int) $b['id']);
		$quote = $b ? self::quote($b) : null;
		if (!$quote) return null;
		$table = Vachr_Appointment_DB::tables()['reservations'];
		// Only the request that really flips the status goes on, so a double submit cannot notify twice.
		$updated = $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"UPDATE {$table} SET status = 'cancelled', approval_token_hash = NULL, cancelled_at = %s, cancel_fee = %f WHERE id = %d AND status IN ('awaiting_provider', 'pending', 'confirmed')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			current_time('mysql'),
			$quote['fee'],
			(int) $b['id']
		));
		if (!$updated) return null;
		} finally {
			$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
		Vachr_Appointment_Waitlist::reservation_freed($b);
		self::notify($b, $quote);
		Vachr_Appointment_Webhooks::fire('booking_cancelled', (int) $b['id']);
		return $quote;
	}

	/**
	 * Provider-side cancellation of every open reservation of a provider between two dates (e.g. the provider is ill).
	 * Today only the reservations that have not ended yet are touched. No fee is charged. The days are also added to the
	 * provider's closed dates, so nothing can be booked and the waiting list offers nothing (it only offers free times
	 * that day_starts() reports). The previous status is kept in restore_status so reopen() can offer the time back. $message is an optional explanation added to the customer email.
	 * Returns ['cancelled', 'emailed', 'no_email'].
	 */
	public static function cancel_range(array $provider, $from, $to, $message, $send) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$now = new DateTimeImmutable('now', wp_timezone());
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT * FROM {$t['reservations']} WHERE provider_id = %d AND appt_date BETWEEN %s AND %s AND status IN ('awaiting_provider', 'pending', 'confirmed')
			 AND NOT (status = 'pending' AND ((deposit_amount > 0 AND deposit_expires_at IS NOT NULL AND deposit_expires_at <= UTC_TIMESTAMP()) OR (deposit_amount = 0 AND payment_method = 'online' AND created_at < (NOW() - INTERVAL %d SECOND)))) ORDER BY appt_date, start_time, id",
			(int) $provider['id'], $from, $to, Vachr_Appointment_Engine::HOLD_SECONDS
		), ARRAY_A) ?: [];
		$result = ['cancelled' => 0, 'emailed' => 0, 'no_email' => 0];
		// Close the calendar first so nobody can book (or be offered) the freed times while we cancel.
		$line = $from === $to ? $from : $from . '..' . $to;
		$closed = preg_split('/\R/', (string) $provider['closed_dates'], -1, PREG_SPLIT_NO_EMPTY);
		if (!in_array($line, array_map('trim', $closed), true)) {
			$closed[] = $line;
			$wpdb->update($t['providers'], ['closed_dates' => implode("\n", $closed)], ['id' => (int) $provider['id']]);
		}
		foreach ($rows as $b) {
			if ($b['appt_date'] === $now->format('Y-m-d') && Vachr_Appointment_Util::to_minutes($b['end_time']) <= (int) $now->format('G') * 60 + (int) $now->format('i')) continue;
			$updated = $wpdb->query($wpdb->prepare(
				"UPDATE {$t['reservations']} SET restore_status = status, status = 'cancelled', approval_token_hash = NULL, cancelled_at = %s, cancel_fee = 0 WHERE id = %d AND status IN ('awaiting_provider', 'pending', 'confirmed')",
				current_time('mysql'), (int) $b['id']
			));
			if (!$updated) continue;
			$result['cancelled']++;
			Vachr_Appointment_Webhooks::fire('booking_cancelled', (int) $b['id']);
			if (!is_email($b['customer_email'])) { $result['no_email']++; continue; }
			if (!$send) continue;
			[$subject, $body] = Vachr_Appointment_Util::in_language($b['language'], static function () use ($b, $message) {
				$when = wp_date(get_option('date_format'), strtotime($b['appt_date'])) . ' ' . substr($b['start_time'], 0, 5);
				$lines = [
					/* translators: 1: reservation number, 2: service name, 3: appointment date and time */
					sprintf(__('We are sorry, your reservation #%1$d (%2$s, %3$s) has been cancelled by the provider.', 'vachr-appointments'), $b['id'], $b['service_name'], $when),
				];
				if ($message !== '') $lines[] = $message;
				if (($b['payment_status'] === 'paid' || (float) ($b['amount_paid'] ?? 0) > 0) && (float) $b['total_price'] > 0) $lines[] = __('The full amount paid will be refunded.', 'vachr-appointments');
				$lines[] = __('Please book a new time. We apologise for the inconvenience.', 'vachr-appointments');
				/* translators: %d: reservation number */
				return [sprintf(__('Reservation #%d cancelled', 'vachr-appointments'), $b['id']), implode("\n\n", $lines)];
			});
			if (wp_mail($b['customer_email'], $subject, $body)) $result['emailed']++;
		}
		return $result;
	}

	/** Whole-day closures of a provider that have not ended yet: [['line' => stored line, 'from' => ymd, 'to' => ymd], ...]. Part-day lines are left out. */
	public static function closed_ranges(array $provider) {
		$today = (new DateTimeImmutable('now', wp_timezone()))->format('Y-m-d');
		$out = [];
		foreach (preg_split('/\R/', (string) $provider['closed_dates'], -1, PREG_SPLIT_NO_EMPTY) as $line) {
			$line = trim($line);
			if (!preg_match('/^(\d{4}-\d{2}-\d{2})(?:\s*(?:\.\.|–|—)\s*(\d{4}-\d{2}-\d{2}))?$/u', $line, $m)) continue;
			$to = $m[2] ?? $m[1];
			if ($to >= $today) $out[] = ['line' => $line, 'from' => $m[1], 'to' => $to];
		}
		return $out;
	}

	/**
	 * Removes one stored whole-day closure line from the provider's closed dates (reopens the calendar). Returns false when the
	 * line was not found, otherwise ['offered', 'no_email', 'released'].
	 *
	 * Reservations the provider cancelled in that period are either offered back ($hours > 0: status restore_pending, the time
	 * stays held and the customer gets a link to confirm until the deadline) or released for good. Times that are released (and,
	 * later, offers that expire) go to the waiting list. Reservations that cannot be offered back (no email, already started,
	 * unpaid online payment, awaiting approval, time taken meanwhile) are released at once.
	 */
	public static function reopen(array $provider, $line, $hours = 0) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$lines = preg_split('/\R/', (string) $provider['closed_dates'], -1, PREG_SPLIT_NO_EMPTY);
		$kept = array_values(array_filter($lines, static function ($l) use ($line) { return trim($l) !== $line; }));
		if (count($kept) === count($lines)) return false;
		$wpdb->update($t['providers'], ['closed_dates' => implode("\n", $kept)], ['id' => (int) $provider['id']]);

		$result = ['offered' => 0, 'no_email' => 0, 'released' => 0];
		if (!preg_match('/^(\d{4}-\d{2}-\d{2})(?:\s*(?:\.\.|–|—)\s*(\d{4}-\d{2}-\d{2}))?$/u', $line, $m)) return $result;
		$from = $m[1];
		$to = $m[2] ?? $m[1];
		$hours = max(0, min(720, (int) $hours));
		$tz = wp_timezone();
		$now = new DateTimeImmutable('now', $tz);
		$expires = $now->modify('+' . $hours . ' hours')->format('Y-m-d H:i:s');
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT * FROM {$t['reservations']} WHERE provider_id = %d AND appt_date BETWEEN %s AND %s AND status = 'cancelled' AND restore_status IS NOT NULL ORDER BY appt_date, start_time, id",
			(int) $provider['id'], $from, $to
		), ARRAY_A) ?: [];
		$release_days = [];
		foreach ($rows as $b) {
			$start = Vachr_Appointment_Util::to_minutes($b['start_time']);
			$end = Vachr_Appointment_Util::to_minutes($b['end_time']) + (int) $b['buffer_minutes'];
			$offerable = $hours > 0 && in_array($b['restore_status'], ['pending', 'confirmed'], true)
				&& !($b['restore_status'] === 'pending' && ($b['payment_method'] === 'online' || (float) ($b['deposit_amount'] ?? 0) > 0))
				&& is_email($b['customer_email'])
				&& new DateTimeImmutable($b['appt_date'] . ' ' . $b['start_time'], $tz) > $now;
			if ($offerable) {
				$busy = Vachr_Appointment_Engine::busy((int) $provider['id'], $b['appt_date'], $b['appt_date'], (int) $b['id'])[$b['appt_date']] ?? [];
				foreach ($busy as [$bs, $be]) {
					if ($start < $be && $bs < $end) { $offerable = false; break; }
				}
				$service = Vachr_Appointment_Data::get_service((int) $b['service_id']);
				if ($service && !Vachr_Appointment_Engine::sequence_allowed($provider, ['complexity' => $service['complexity']], $start, $busy)) $offerable = false;
			}
			if ($offerable) {
				$held = $wpdb->query($wpdb->prepare(
					"UPDATE {$t['reservations']} SET status = 'restore_pending', restore_expires_at = %s WHERE id = %d AND status = 'cancelled' AND restore_status IS NOT NULL",
					$expires, (int) $b['id']
				));
				if ($held) {
					$result['offered']++;
					self::send_restore_offer($b, $expires);
					continue;
				}
			}
			if (!is_email($b['customer_email'])) $result['no_email']++;
			$wpdb->update($t['reservations'], ['restore_status' => null, 'restore_expires_at' => null], ['id' => (int) $b['id']]);
			$result['released']++;
			$release_days[$b['appt_date']] = true;
		}
		foreach (array_keys($release_days) as $day) Vachr_Appointment_Waitlist::process_day((int) $provider['id'], $day);
		return $result;
	}

	/** Signed key of the "restore my reservation" link. */
	private static function restore_key($id) {
		return hash_hmac('sha256', 'appt-restore-' . (int) $id, wp_salt('auth'));
	}

	private static function send_restore_offer(array $b, $expires) {
		$url = add_query_arg(['action' => self::RESTORE_ACTION, 'id' => (int) $b['id'], 'key' => self::restore_key($b['id'])], admin_url('admin-post.php'));
		[$subject, $body] = Vachr_Appointment_Util::in_language($b['language'], static function () use ($b, $expires, $url) {
			$when = wp_date(get_option('date_format'), strtotime($b['appt_date'])) . ' ' . substr($b['start_time'], 0, 5);
			$until = wp_date(get_option('date_format') . ' ' . get_option('time_format'), strtotime($expires));
			return [
				/* translators: %d: reservation number */
				sprintf(__('Reservation #%d: please confirm your time', 'vachr-appointments'), $b['id']),
				implode("\n\n", [
					/* translators: 1: reservation number, 2: service name, 3: appointment date and time */
					sprintf(__('Good news: the time of your cancelled reservation #%1$d (%2$s, %3$s) is available again and we are holding it for you.', 'vachr-appointments'), $b['id'], $b['service_name'], $when),
					/* translators: %s: date and time */
					sprintf(__('If you still want it, please confirm by %s:', 'vachr-appointments'), $until),
					$url,
					__('If you do not confirm, the reservation stays cancelled and the time is released to other people.', 'vachr-appointments'),
				]),
			];
		});
		wp_mail($b['customer_email'], $subject, $body);
	}

	private static function restore_page($title, $html, $status = 200) {
		wp_die('<div style="max-width:620px;margin:40px auto;font:16px/1.5 sans-serif"><h1>' . esc_html($title) . '</h1>' . $html . '</div>', esc_html($title), ['response' => absint($status)]);  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part of $html is escaped where it is built.
	}

	/** Confirmation page of the link in the offer email: GET shows the question, POST confirms or declines. */
	public static function handle_restore() {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$is_post = strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET'))) === 'POST';
		$input = $is_post ? wp_unslash($_POST) : wp_unslash($_GET); // phpcs:ignore WordPress.Security.NonceVerification -- authorised by the signed link key.
		$id = absint($input['id'] ?? 0);
		$key = sanitize_text_field($input['key'] ?? '');
		$b = ($id && hash_equals(self::restore_key($id), $key)) ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['reservations']} WHERE id = %d", $id), ARRAY_A) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if (!$b) wp_die(esc_html__('This link is invalid.', 'vachr-appointments'), 403);
		Vachr_Appointment_Util::in_language($b['language'], static function () use ($b, $id, $key, $is_post, $input, $wpdb, $t) {
			$gone = static function () {
				self::restore_page(__('Sorry, this time is no longer available', 'vachr-appointments'), '<p>' . esc_html__('The time for confirming has passed, so the reservation stays cancelled. Please book a new time.', 'vachr-appointments') . '</p>');
			};
			if (in_array($b['status'], ['pending', 'confirmed'], true)) {
				self::restore_page(__('Reservation restored', 'vachr-appointments'), '<p>' . esc_html__('Your reservation is confirmed again.', 'vachr-appointments') . '</p>');
			}
			if ($b['status'] !== 'restore_pending' || $b['restore_expires_at'] <= current_time('mysql')) $gone();
			$decision = sanitize_key($input['decision'] ?? '');
			if ($is_post && $decision === 'decline') {
				$wpdb->query($wpdb->prepare("UPDATE {$t['reservations']} SET status = 'cancelled', restore_status = NULL, restore_expires_at = NULL WHERE id = %d AND status = 'restore_pending'", $id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Vachr_Appointment_Waitlist::reservation_freed($b);
				self::restore_page(__('Reservation cancelled', 'vachr-appointments'), '<p>' . esc_html__('The reservation stays cancelled. Thank you for letting us know.', 'vachr-appointments') . '</p>');
			}
			if ($is_post && $decision === 'confirm') {
				$ok = $wpdb->query($wpdb->prepare("UPDATE {$t['reservations']} SET status = restore_status, restore_status = NULL, restore_expires_at = NULL, cancelled_at = NULL WHERE id = %d AND status = 'restore_pending' AND restore_expires_at > %s", $id, current_time('mysql'))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if (!$ok) $gone();
				self::restore_page(__('Reservation restored', 'vachr-appointments'), '<p>' . esc_html__('Your reservation is confirmed again. See you then!', 'vachr-appointments') . '</p><p><a href="' . esc_url(Vachr_Appointment_Portal::url($id)) . '">' . esc_html__('Your reservation page', 'vachr-appointments') . '</a></p>');
			}
			$when = wp_date(get_option('date_format'), strtotime($b['appt_date'])) . ' ' . substr($b['start_time'], 0, 5) . '–' . substr($b['end_time'], 0, 5);
			$until = wp_date(get_option('date_format') . ' ' . get_option('time_format'), strtotime($b['restore_expires_at']));
			$html = '<p>' . esc_html($b['service_name']) . '<br><strong>' . esc_html($when) . '</strong></p>';
			/* translators: %s: date and time */
			$html .= '<p>' . esc_html(sprintf(__('We are holding this time for you until %s. Do you still want it?', 'vachr-appointments'), $until)) . '</p>';
			$html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php?action=' . self::RESTORE_ACTION)) . '"><input type="hidden" name="action" value="' . esc_attr(self::RESTORE_ACTION) . '"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="key" value="' . esc_attr($key) . '">';
			$html .= '<button type="submit" name="decision" value="confirm" style="padding:10px 18px">' . esc_html__('Yes, keep my reservation', 'vachr-appointments') . '</button> ';
			$html .= '<button type="submit" name="decision" value="decline" style="padding:10px 18px">' . esc_html__('No, thanks', 'vachr-appointments') . '</button></form>';
			self::restore_page(__('Confirm your reservation', 'vachr-appointments'), $html);
		});
		exit;
	}

	/** Cron: offers that were not confirmed in time are cancelled for good and the freed times go to the waiting list. */
	public static function expire_restores() {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t['reservations']} WHERE status = 'restore_pending' AND restore_expires_at <= %s", current_time('mysql')), ARRAY_A) ?: []; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ($rows as $b) {
			$done = $wpdb->query($wpdb->prepare("UPDATE {$t['reservations']} SET status = 'cancelled', restore_status = NULL, restore_expires_at = NULL WHERE id = %d AND status = 'restore_pending'", (int) $b['id'])); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ($done) Vachr_Appointment_Waitlist::reservation_freed($b);
		}
	}

	/** Text describing the money side of a cancellation, in the active plugin language. */
	public static function outcome_text(array $b, array $quote) {
		$money = static function ($v) use ($b) { return number_format_i18n((float) $v, 2) . ' ' . $b['currency']; };
		$paid_amount = (float) ($b['deposit_amount'] ?? 0) > 0 ? (float) ($b['amount_paid'] ?? 0) : ($b['payment_status'] === 'paid' ? (float) $b['total_price'] : 0);
		$paid = $paid_amount > 0;
		if ((float) $b['total_price'] <= 0) return '';
		if ($quote['fee'] <= 0) {
			return $paid ? __('The full amount paid will be refunded.', 'vachr-appointments') : __('No cancellation fee applies.', 'vachr-appointments');
		}
		/* translators: 1: cancellation fee amount, 2: percentage of the total */
		$fee = sprintf(__('Cancellation fee: %1$s (%2$s %% of the total).', 'vachr-appointments'), $money($quote['fee']), number_format_i18n($quote['fee_percent'], 2));
		if ($paid) {
			/* translators: %s: refunded amount */
			$message = $fee . ' ' . ($quote['refund'] > 0 ? sprintf(__('The remaining %s will be refunded.', 'vachr-appointments'), $money($quote['refund'])) : __('The payment is not refunded.', 'vachr-appointments'));
			if ($paid_amount < $quote['fee']) $message .= ' ' . __('We will contact you about paying the remaining fee.', 'vachr-appointments');
			return $message;
		}
		return $fee . ' ' . __('We will contact you about paying the fee.', 'vachr-appointments');
	}

	private static function notify(array $b, array $quote) {
		$provider = Vachr_Appointment_Data::get_provider($b['provider_id']);
		if (is_email($b['customer_email'])) {
			[$subject, $message] = Vachr_Appointment_Util::in_language($b['language'], static function () use ($b, $quote) {
				$when = wp_date(get_option('date_format'), strtotime($b['appt_date'])) . ' ' . substr($b['start_time'], 0, 5);
				return [
					/* translators: %d: reservation number */
					sprintf(__('Reservation #%d cancelled', 'vachr-appointments'), $b['id']),
					/* translators: 1: reservation number, 2: service name, 3: appointment date and time */
					trim(sprintf(__('Your reservation #%1$d (%2$s, %3$s) has been cancelled.', 'vachr-appointments'), $b['id'], $b['service_name'], $when) . "\n\n" . self::outcome_text($b, $quote)),
				];
			});
			wp_mail($b['customer_email'], $subject, $message);
		}
		// The site owner and the provider get the message in the site language and see what to refund or collect.
		$when = wp_date(get_option('date_format'), strtotime($b['appt_date'])) . ' ' . substr($b['start_time'], 0, 5);
		$lines = [
			/* translators: 1: reservation number, 2: service name, 3: appointment date and time */
			sprintf(__('The customer cancelled reservation #%1$d (%2$s, %3$s).', 'vachr-appointments'), $b['id'], $b['service_name'], $when),
			trim($b['customer_name'] . ' ' . $b['customer_lastname']) . ' ' . $b['customer_email'],
		];
		if ((float) $b['total_price'] > 0) {
			$lines[] = self::outcome_text($b, $quote);
			$paid_amount = (float) ($b['deposit_amount'] ?? 0) > 0 ? (float) ($b['amount_paid'] ?? 0) : ($b['payment_status'] === 'paid' ? (float) $b['total_price'] : 0);
			if ($quote['refund'] > 0) {
				/* translators: %s: amount and currency */
				$lines[] = sprintf(__('Refund to the customer: %s', 'vachr-appointments'), number_format_i18n($quote['refund'], 2) . ' ' . $b['currency']);
			} elseif ($quote['fee'] > $paid_amount) {
				/* translators: %s: amount and currency */
				$lines[] = sprintf(__('Fee to collect from the customer: %s', 'vachr-appointments'), number_format_i18n($quote['fee'] - $paid_amount, 2) . ' ' . $b['currency']);
			}
		}
		$lines[] = admin_url('admin.php?page=' . Vachr_Appointment_Admin::BOOKINGS_PAGE);
		/* translators: %d: reservation number */
		$subject = sprintf(__('Customer cancelled reservation #%d', 'vachr-appointments'), $b['id']);
		wp_mail(get_option('admin_email'), $subject, implode("\n", $lines));
		if ($provider && is_email($provider['email']) && $provider['email'] !== get_option('admin_email')) wp_mail($provider['email'], $subject, implode("\n", $lines));
	}

	/** Settings tab. */
	public static function render_settings() {
		$s = self::settings();
		$name = self::OPTION;
		$row = static function (array $tier, $index) use ($name) {
			?>
			<fieldset class="vap-repeater__item vap-cancel-tier">
				<div class="vap-repeater__grid">
					<label><span><?php esc_html_e('Cancelled at least (hours before the start)', 'vachr-appointments'); ?></span><input type="number" min="0" max="8760" class="small-text" name="<?php echo esc_attr($name); ?>[tiers][<?php echo esc_attr((string) $index); ?>][hours]" value="<?php echo esc_attr((string) $tier['hours']); ?>"></label>
					<label><span><?php esc_html_e('Cancellation fee (% of the total)', 'vachr-appointments'); ?></span><input type="number" min="0" max="100" step="0.01" class="small-text" name="<?php echo esc_attr($name); ?>[tiers][<?php echo esc_attr((string) $index); ?>][fee]" value="<?php echo esc_attr((string) $tier['fee']); ?>"></label>
					<button type="button" class="button-link button-link-delete" data-vap-repeater-remove><?php esc_html_e('Remove', 'vachr-appointments'); ?></button>
				</div>
			</fieldset>
			<?php
		};
		?>
		<h2><?php esc_html_e('Cancellation', 'vachr-appointments'); ?></h2>
		<p><?php esc_html_e('Lets customers cancel a reservation themselves from their reservation page. The longer before the appointment they cancel, the lower the fee can be.', 'vachr-appointments'); ?></p>
		<table class="form-table" role="presentation"><tbody>
			<tr><th scope="row"><?php esc_html_e('Customer cancellation', 'vachr-appointments'); ?></th><td>
				<input type="hidden" name="<?php echo esc_attr($name); ?>[enabled]" value="0"><label><input type="checkbox" name="<?php echo esc_attr($name); ?>[enabled]" value="1" <?php checked($s['enabled'], 1); ?>> <?php esc_html_e('Allow customers to cancel their reservation', 'vachr-appointments'); ?></label>
			</td></tr>
			<tr><th scope="row"><?php esc_html_e('Fee levels', 'vachr-appointments'); ?></th><td>
				<p class="description"><?php esc_html_e('The level with the longest notice that the customer still meets applies. For example: at least 48 hours before = 0 %, at least 24 hours before = 50 %. Fees are a share of the reservation total.', 'vachr-appointments'); ?></p>
				<div class="vap-repeater" data-vap-repeater data-next-index="<?php echo esc_attr((string) count($s['tiers'])); ?>">
					<?php foreach (array_values($s['tiers']) as $index => $tier) $row($tier, $index); ?>
				</div>
				<template data-vap-repeater-template><?php $row(['hours' => 24, 'fee' => 0], '__INDEX__'); ?></template>
				<p><button type="button" class="button" data-vap-repeater-add><?php esc_html_e('Add fee level', 'vachr-appointments'); ?></button></p>
			</td></tr>
			<tr><th scope="row"><?php esc_html_e('Shorter notice', 'vachr-appointments'); ?></th><td>
				<input type="hidden" name="<?php echo esc_attr($name); ?>[late_allowed]" value="0"><label><input type="checkbox" name="<?php echo esc_attr($name); ?>[late_allowed]" value="1" <?php checked($s['late_allowed'], 1); ?>> <?php esc_html_e('Still allow cancelling with shorter notice than the lowest level, for a fee of', 'vachr-appointments'); ?></label>
				<input type="number" min="0" max="100" step="0.01" class="small-text" name="<?php echo esc_attr($name); ?>[late_fee]" value="<?php echo esc_attr((string) $s['late_fee']); ?>"> %
				<p class="description"><?php esc_html_e('When this is off, customers cannot cancel online once the shortest notice has passed and have to contact you. Customers can never cancel after the appointment has started.', 'vachr-appointments'); ?></p>
			</td></tr>
		</tbody></table>
		<p class="description"><?php esc_html_e('Cancelling frees the time. Refunds and fees are not moved automatically: you get an email with the amount to refund or to collect.', 'vachr-appointments'); ?></p>
		<?php
	}
}
add_action('init', ['Vachr_Appointment_Cancellation', 'init']);
