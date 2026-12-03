<?php
/** Deposit reservation expiry and payment accounting. */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Deposit_Payments {
	/** The amount needed now: first the deposit, then any outstanding balance. */
	public static function amount_due(array $booking) {
		$total = max(0, (float) ($booking['total_price'] ?? 0));
		$paid = max(0, (float) ($booking['amount_paid'] ?? 0));
		$deposit = max(0, min($total, (float) ($booking['deposit_amount'] ?? 0)));
		if ($deposit > 0 && ($booking['status'] ?? '') === 'pending' && $paid < $deposit) return round($deposit - $paid, 2);
		return round(max(0, $total - $paid), 2);
	}

	/** Store the deadline in UTC and never hold a slot beyond its appointment start. */
	public static function deadline($date, $start_time, $minutes) {
		$start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' ' . $start_time, wp_timezone());
		if (!$start) return null;
		$until = min(time() + max(1, (int) $minutes) * 60, $start->getTimestamp());
		return gmdate('Y-m-d H:i:s', $until);
	}
	/** Run on the existing five-minute appointment cron; availability also checks the deadline directly. */
	public static function init() {
		add_action(Vachr_Appointment_Waitlist::CRON_HOOK, [__CLASS__, 'expire_due'], 4);
	}

	/** Record one verified transaction exactly once and apply it to a deposit reservation. */
	public static function settle($booking_id, $amount, $currency, $reference, $settle_remaining = false) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$b = Vachr_Appointment_Booking::reservation($booking_id);
		$reference = trim((string) $reference);
		if (!$b || (float) $b['deposit_amount'] <= 0 || !is_numeric($amount) || (float) $amount <= 0 || $reference === '' || strtoupper((string) $currency) !== strtoupper($b['currency'])) return 'invalid';
		$lock = 'vachr_appointment_' . (int) $b['provider_id'];
		$locked_provider = (int) $b['provider_id'];
		if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) return 'error';
		$confirmed = false;
		$cancelled_now = false;
		$late = false;
		$overpaid = false;
		$fully_paid = false;
		$result = 'error';
		try {
			$b = Vachr_Appointment_Booking::reservation($booking_id);
			if (!$b || !in_array($b['status'], ['pending', 'confirmed', 'cancelled'], true) || strtoupper((string) $currency) !== strtoupper($b['currency'])) return 'invalid';
			$amount = round((float) $amount, 2);
			if ($amount <= 0) return 'invalid';
			if ($wpdb->query('START TRANSACTION') === false) return 'error';
			$b = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['reservations']} WHERE id = %d FOR UPDATE", (int) $booking_id), ARRAY_A);
			if (!$b || (int) $b['provider_id'] !== $locked_provider || !in_array($b['status'], ['pending', 'confirmed', 'cancelled'], true) || strtoupper((string) $currency) !== strtoupper($b['currency'])) {
				$wpdb->query('ROLLBACK');
				return 'invalid';
			}
			if ($settle_remaining) {
				$amount = round(max(0, (float) $b['total_price'] - (float) $b['amount_paid']), 2);
				if ($amount <= 0) { $wpdb->query('ROLLBACK'); return 'duplicate'; }
				$reference .= ':' . number_format((float) $b['amount_paid'], 2, '.', '');
			}
			$key = hash('sha256', $reference);
			$inserted = $wpdb->query($wpdb->prepare(
				"INSERT IGNORE INTO {$t['payment_transactions']} (reservation_id, transaction_key, amount, currency, reference) VALUES (%d, %s, %f, %s, %s)",
				(int) $booking_id, $key, $amount, strtoupper((string) $currency), mb_substr($reference, 0, 190)
			));
			if ($inserted !== 1) {
				$existing = $inserted === 0 ? $wpdb->get_row($wpdb->prepare("SELECT reservation_id, amount, currency FROM {$t['payment_transactions']} WHERE transaction_key = %s", $key), ARRAY_A) : null;
				$wpdb->query('ROLLBACK');
				if ($existing && (int) $existing['reservation_id'] === (int) $booking_id && abs((float) $existing['amount'] - $amount) < 0.001 && strtoupper((string) $existing['currency']) === strtoupper((string) $currency)) return 'duplicate';
				return $inserted === 0 ? 'invalid' : 'error';
			}
			$paid = round((float) $b['amount_paid'] + $amount, 2);
			$late = $b['status'] === 'cancelled' || ($b['status'] === 'pending' && !empty($b['deposit_expires_at']) && strtotime($b['deposit_expires_at'] . ' UTC') <= time());
			$cancelled_now = $late && $b['status'] === 'pending';
			$confirmed = !$late && $b['status'] === 'pending' && $paid >= (float) $b['deposit_amount'] - 0.001;
			$overpaid = $paid > (float) $b['total_price'] + 0.001;
			$fields = ['amount_paid' => $paid, 'payment_status' => $paid >= (float) $b['total_price'] - 0.001 ? 'paid' : 'partial', 'payment_ref' => mb_substr($reference, 0, 190)];
			$fully_paid = $fields['payment_status'] === 'paid' && $b['payment_status'] !== 'paid';
			if ($fields['payment_status'] === 'paid') $fields['paid_at'] = current_time('mysql');
			if ($confirmed) $fields['status'] = 'confirmed';
			if ($cancelled_now) { $fields['status'] = 'cancelled'; $fields['cancelled_at'] = current_time('mysql'); $fields['deposit_expired'] = 1; }
			if ($wpdb->update($t['reservations'], $fields, ['id' => (int) $booking_id]) === false || $wpdb->query('COMMIT') === false) {
				$wpdb->query('ROLLBACK');
				return 'error';
			}
			$result = 'recorded';
		} finally {
			$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
		if ($late || $overpaid) {
			wp_mail(get_option('admin_email'), sprintf(/* translators: %d: reservation number */ __('Payment requires review: reservation #%d', 'vachr-appointments'), (int) $booking_id), sprintf(/* translators: %d: reservation number */ __('A payment for reservation #%d arrived after cancellation or exceeded the total price. Please review and arrange any refund.', 'vachr-appointments'), (int) $booking_id) . "\n" . admin_url('admin.php?page=' . Vachr_Appointment_Admin::BOOKINGS_PAGE));
		}
		if ($cancelled_now) {
			self::notify_expired($b);
			Vachr_Appointment_Webhooks::fire('booking_cancelled', (int) $booking_id);
			Vachr_Appointment_Waitlist::reservation_freed($b);
		}
		if ($confirmed) {
			Vachr_Appointment_Booking::send_emails((int) $booking_id);
			Vachr_Appointment_Webhooks::fire('booking_confirmed', (int) $booking_id);
		}
		if (!$late && $fully_paid) Vachr_Appointment_Webhooks::fire('booking_paid', (int) $booking_id);
		return $result;
	}

	/** Expire only unpaid deposit holds, serialized with booking and payment for the same provider. */
	public static function expire_due() {
		global $wpdb;
		$table = Vachr_Appointment_DB::tables()['reservations'];
		$rows = $wpdb->get_results("SELECT id, provider_id FROM {$table} WHERE status = 'pending' AND deposit_amount > 0 AND deposit_expires_at IS NOT NULL AND deposit_expires_at <= UTC_TIMESTAMP() ORDER BY deposit_expires_at LIMIT 100", ARRAY_A) ?: [];
		foreach ($rows as $row) {
			$lock = 'vachr_appointment_' . (int) $row['provider_id'];
			if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) continue;
			$cancelled = false;
			try {
				$b = Vachr_Appointment_Booking::reservation((int) $row['id']);
				if (!$b) continue;
				$cancelled = $wpdb->query($wpdb->prepare(
					"UPDATE {$table} SET status = 'cancelled', payment_status = IF(amount_paid > 0, 'partial', 'unpaid'), deposit_expired = 1, cancelled_at = %s WHERE id = %d AND status = 'pending' AND deposit_amount > 0 AND amount_paid < deposit_amount AND deposit_expires_at IS NOT NULL AND deposit_expires_at <= UTC_TIMESTAMP()",
					current_time('mysql'), (int) $row['id']
				)) === 1;
			} finally {
				$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
			}
			if (!$cancelled) continue;
			self::notify_expired($b);
			if ((float) ($b['amount_paid'] ?? 0) > 0) {
				wp_mail(get_option('admin_email'), sprintf(/* translators: %d: reservation number */ __('Payment requires review: reservation #%d', 'vachr-appointments'), (int) $b['id']), sprintf(/* translators: %d: reservation number */ __('Reservation #%d expired with a partial payment. Please review and arrange any refund.', 'vachr-appointments'), (int) $b['id']) . "\n" . admin_url('admin.php?page=' . Vachr_Appointment_Admin::BOOKINGS_PAGE));
			}
			Vachr_Appointment_Webhooks::fire('booking_cancelled', (int) $b['id']);
			Vachr_Appointment_Waitlist::reservation_freed($b);
		}
	}

	private static function notify_expired(array $booking) {
		if (!is_email($booking['customer_email'])) return;
		Vachr_Appointment_Util::in_language($booking['language'], static function () use ($booking) {
			wp_mail($booking['customer_email'], __('Appointment cancelled: deposit not received', 'vachr-appointments'), sprintf(/* translators: %d: reservation number */ __('Reservation #%d was cancelled because the required deposit was not fully received before the deadline. Please contact the provider if you have already paid.', 'vachr-appointments'), (int) $booking['id']));
		});
	}
}
