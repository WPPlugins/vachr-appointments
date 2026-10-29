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
		return ['fee_percent' => $percent, 'fee' => $fee, 'refund' => round($total - $fee, 2)];
	}

	/** Cancels on behalf of the customer. Returns the quote that was applied, or null when cancelling is not allowed. */
	public static function cancel(array $b) {
		global $wpdb;
		$quote = self::quote($b);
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
		Vachr_Appointment_Waitlist::reservation_freed($b);
		self::notify($b, $quote);
		return $quote;
	}

	/** Text describing the money side of a cancellation, in the active plugin language. */
	public static function outcome_text(array $b, array $quote) {
		$money = static function ($v) use ($b) { return number_format_i18n((float) $v, 2) . ' ' . $b['currency']; };
		$paid = $b['payment_status'] === 'paid';
		if ((float) $b['total_price'] <= 0) return '';
		if ($quote['fee'] <= 0) {
			return $paid ? __('The full amount paid will be refunded.', 'vachr-appointments') : __('No cancellation fee applies.', 'vachr-appointments');
		}
		/* translators: 1: cancellation fee amount, 2: percentage of the total */
		$fee = sprintf(__('Cancellation fee: %1$s (%2$s %% of the total).', 'vachr-appointments'), $money($quote['fee']), number_format_i18n($quote['fee_percent'], 2));
		if ($paid) {
			/* translators: %s: refunded amount */
			return $fee . ' ' . ($quote['refund'] > 0 ? sprintf(__('The remaining %s will be refunded.', 'vachr-appointments'), $money($quote['refund'])) : __('The payment is not refunded.', 'vachr-appointments'));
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
			if ($b['payment_status'] === 'paid' && $quote['refund'] > 0) {
				/* translators: %s: amount and currency */
				$lines[] = sprintf(__('Refund to the customer: %s', 'vachr-appointments'), number_format_i18n($quote['refund'], 2) . ' ' . $b['currency']);
			} elseif ($b['payment_status'] !== 'paid' && $quote['fee'] > 0) {
				/* translators: %s: amount and currency */
				$lines[] = sprintf(__('Fee to collect from the customer: %s', 'vachr-appointments'), number_format_i18n($quote['fee'], 2) . ' ' . $b['currency']);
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
