<?php
/**
 * Private reservation page for customers ("guest portal"): the link sent in the confirmation e-mail.
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Portal {
	const VIEW_ACTION = 'vachr_appointment_portal';
	const PAY_ACTION = 'vachr_appointment_portal_pay';
	const CANCEL_ACTION = 'vachr_appointment_portal_cancel';

	public static function init() {
		foreach ([self::VIEW_ACTION => 'handle_view', self::PAY_ACTION => 'handle_pay', self::CANCEL_ACTION => 'handle_cancel'] as $action => $method) {
			add_action('admin_post_' . $action, [__CLASS__, $method]);
			add_action('admin_post_nopriv_' . $action, [__CLASS__, $method]);
		}
	}

	private static function key($id) {
		return hash_hmac('sha256', 'appt-portal-' . (int) $id, wp_salt('auth'));
	}

	public static function url($id) {
		return add_query_arg(['action' => self::VIEW_ACTION, 'id' => (int) $id, 'key' => self::key($id)], admin_url('admin-post.php'));
	}

	/** Loads the reservation when the signed key (or an admin session) allows it. */
	private static function authorized_reservation($id, $key) {
		if (!current_user_can('manage_options') && !hash_equals(self::key($id), $key)) {
			wp_die(esc_html__('This reservation page link is invalid.', 'vachr-appointments'), 403);
		}
		$b = Vachr_Appointment_Booking::reservation($id);
		$provider = $b ? Vachr_Appointment_Data::get_provider($b['provider_id']) : null;
		if (!$b || !$provider) wp_die(esc_html__('Reservation not found.', 'vachr-appointments'), 404);
		return [$b, $provider];
	}

	public static function handle_view() {
		$id = absint(wp_unslash($_GET['id'] ?? 0)); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- authorised by signed key below.
		$key = sanitize_text_field(wp_unslash($_GET['key'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		[$b, $provider] = self::authorized_reservation($id, $key);
		Vachr_Appointment_Util::in_language($b['language'], static function () use ($b, $provider) {
			self::render($b, $provider);
		});
		exit;
	}

	/** Methods the customer may still pay with on this reservation. */
	private static function payable_methods(array $b, array $provider) {
		if (!in_array($b['status'], ['pending', 'confirmed'], true) || $b['payment_status'] === 'paid' || (float) $b['total_price'] <= 0) return [];
		$methods = Vachr_Appointment_Booking::allowed_methods($provider, false, $b['currency']);
		if ((float) ($b['deposit_amount'] ?? 0) > 0 && $b['status'] === 'pending') {
			if (empty($b['deposit_expires_at']) || strtotime($b['deposit_expires_at'] . ' UTC') <= time()) return [];
			$methods = array_values(array_intersect($methods, ['online', 'bank']));
		}
		return $methods;
	}

	/** Saves the chosen payment method and, for online payment, sends the customer to the hosted checkout. */
	public static function handle_pay() {
		$id = absint(wp_unslash($_POST['id'] ?? 0)); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorised by signed key below.
		$key = sanitize_text_field(wp_unslash($_POST['key'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$method = sanitize_key(wp_unslash($_POST['method'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		[$b, $provider] = self::authorized_reservation($id, $key);
		$portal = self::url($id);
		if (!in_array($method, self::payable_methods($b, $provider), true)) {
			wp_safe_redirect(add_query_arg('vachr_portal_error', '1', $portal));
			exit;
		}
		if ($method !== $b['payment_method']) {
			global $wpdb;
			$wpdb->update(Vachr_Appointment_DB::tables()['reservations'], ['payment_method' => $method], ['id' => $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$b['payment_method'] = $method;
		}
		if ($method === 'online') {
			$checkout = Vachr_Appointment_Booking::portal_checkout($b, $portal);
			if (empty($checkout['url'])) {
				wp_safe_redirect(add_query_arg('vachr_portal_error', '1', $portal));
				exit;
			}
			wp_redirect($checkout['url'], 303); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- hosted checkout of the payment provider.
			exit;
		}
		wp_safe_redirect(add_query_arg('vachr_portal_method', '1', $portal));
		exit;
	}

	/** Cancels the reservation for the customer under the configured cancellation policy. */
	public static function handle_cancel() {
		$id = absint(wp_unslash($_POST['id'] ?? 0)); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorised by signed key below.
		$key = sanitize_text_field(wp_unslash($_POST['key'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		[$b] = self::authorized_reservation($id, $key);
		$result = Vachr_Appointment_Cancellation::cancel($b);
		wp_safe_redirect(add_query_arg($result ? 'vachr_portal_cancelled' : 'vachr_portal_cancel_error', '1', self::url($id)));
		exit;
	}

	/** Cancellation box: the fee levels, what cancelling costs right now, and a confirmed button. */
	private static function render_cancellation(array $b) {
		$quote = Vachr_Appointment_Cancellation::quote($b);
		if (!$quote) {
			if (Vachr_Appointment_Cancellation::settings()['enabled'] && in_array($b['status'], ['awaiting_provider', 'pending', 'confirmed'], true)) {
				echo '<section><h2>' . esc_html__('Cancel reservation', 'vachr-appointments') . '</h2><p>' . esc_html__('It is no longer possible to cancel this reservation online. Please contact us.', 'vachr-appointments') . '</p></section>';
			}
			return;
		}
		$id = (int) $b['id'];
		$settings = Vachr_Appointment_Cancellation::settings();
		$percent = static function ($v) { return number_format_i18n((float) $v, 2) . ' %'; };
		echo '<section><h2>' . esc_html__('Cancel reservation', 'vachr-appointments') . '</h2>';
		if (isset($_GET['vachr_portal_cancel_error'])) echo '<p class="notice bad" role="alert">' . esc_html__('The reservation could not be cancelled online. Please contact us.', 'vachr-appointments') . '</p>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		if ((float) $b['total_price'] > 0 && $settings['tiers']) {
			echo '<p>' . esc_html__('Cancellation fees:', 'vachr-appointments') . '</p><table><tbody>';
			foreach ($settings['tiers'] as $tier) {
				/* translators: %d: number of hours */
				echo '<tr><th>' . esc_html(sprintf(__('Cancelled at least %d h before the start', 'vachr-appointments'), $tier['hours'])) . '</th><td>' . esc_html($percent($tier['fee'])) . '</td></tr>';
			}
			if ($settings['late_allowed']) echo '<tr><th>' . esc_html__('Later', 'vachr-appointments') . '</th><td>' . esc_html($percent($settings['late_fee'])) . '</td></tr>';
			echo '</tbody></table>';
		}
		echo '<details class="cancel"><summary class="button secondary">' . esc_html__('Cancel this reservation', 'vachr-appointments') . '</summary>';
		if ((float) $b['total_price'] > 0) {
			$text = Vachr_Appointment_Cancellation::outcome_text($b, $quote);
			if ($text !== '') echo '<p class="notice ' . ($quote['fee'] > 0 ? 'bad' : 'ok') . '">' . esc_html__('If you cancel now:', 'vachr-appointments') . ' ' . esc_html($text) . '</p>';
		}
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::CANCEL_ACTION) . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="key" value="' . esc_attr(self::key($id)) . '"><button type="submit" class="button danger">' . esc_html__('Yes, cancel the reservation', 'vachr-appointments') . '</button></form></details></section>';
	}

	private static function render(array $b, array $provider) {
		$id = (int) $b['id'];
		$language = $b['language'];
		$status = (string) $b['status'];
		$paid = $b['payment_status'] === 'paid';
		$total = (float) $b['total_price'];
		$money = static function ($v) use ($b) { return number_format_i18n((float) $v, 2) . ' ' . $b['currency']; };
		$when = wp_date(get_option('date_format'), strtotime($b['appt_date'])) . ' ' . substr($b['start_time'], 0, 5) . '–' . substr($b['end_time'], 0, 5);
		$status_labels = [
			'awaiting_provider' => __('Waiting for the provider to confirm', 'vachr-appointments'),
			'pending' => __('Waiting for payment', 'vachr-appointments'),
			'confirmed' => __('Confirmed', 'vachr-appointments'),
			'restore_pending' => __('Waiting for your confirmation', 'vachr-appointments'),
			'cancelled' => __('Cancelled', 'vachr-appointments'),
		];
		$status_class = $status === 'confirmed' ? 'ok' : ($status === 'cancelled' ? 'bad' : 'warn');
		$active = in_array($status, ['awaiting_provider', 'pending', 'confirmed'], true);
		$provider_name = Vachr_Appointment_Util::text($provider, $language);
		$title = sprintf(/* translators: %d: reservation number */ __('Your reservation #%d', 'vachr-appointments'), $id);

		nocache_headers();
		header('Content-Type: text/html; charset=utf-8');
		header('X-Robots-Tag: noindex, nofollow');
		$css = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointment-portal.css';
		wp_enqueue_style('vachr-appointments-portal', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointment-portal.css', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($css));
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . esc_html($title) . '</title>';
		wp_print_styles('vachr-appointments-portal');
		echo '</head><body><main class="vap-portal">';
		echo '<h1>' . esc_html($title) . '</h1><p class="lead">' . esc_html(get_bloginfo('name')) . '</p>';
		if ($status === 'cancelled' && !empty($b['cancelled_at'])) {
			$total_price = max(0, (float) $b['total_price']);
			$fee = (float) $b['cancel_fee'];
			$paid_amount = (float) ($b['deposit_amount'] ?? 0) > 0 ? max(0, (float) $b['amount_paid']) : ($b['payment_status'] === 'paid' ? $total_price : 0);
			$outcome = Vachr_Appointment_Cancellation::outcome_text($b, ['fee' => $fee, 'fee_percent' => $total_price > 0 ? round($fee / $total_price * 100, 2) : 0, 'refund' => round(max(0, $paid_amount - $fee), 2)]);
			echo '<p class="notice ok" role="status">' . esc_html(trim(__('This reservation has been cancelled.', 'vachr-appointments') . ' ' . $outcome)) . '</p>';
		}

		$late = Vachr_Appointment_Delay::late_for($provider, $b);
		if ($late > 0) {
			$start = Vachr_Appointment_Util::to_minutes($b['start_time']);
			$new = ($start + $late) % 1440;
			/* translators: 1: provider name, 2: delay in minutes, 3: original start time, 4: expected start time */
			echo '<p class="notice warn" role="status">' . esc_html(sprintf(__('%1$s is running about %2$d minutes late. Your appointment at %3$s will probably start around %4$s.', 'vachr-appointments'), $provider_name, $late, substr($b['start_time'], 0, 5), sprintf('%02d:%02d', intdiv($new, 60), $new % 60))) . '</p>';
		}

		echo '<section><h2>' . esc_html__('Appointment', 'vachr-appointments') . '</h2><dl>';
		echo '<div><dt>' . esc_html__('Status', 'vachr-appointments') . '</dt><dd><span class="badge ' . esc_attr($status_class) . '">' . esc_html($status_labels[$status] ?? $status) . '</span></dd></div>';
		echo '<div><dt>' . esc_html__('Service', 'vachr-appointments') . '</dt><dd>' . esc_html($b['service_name']) . '</dd></div>';
		echo '<div><dt>' . esc_html__('Provider', 'vachr-appointments') . '</dt><dd>' . esc_html($provider_name) . '</dd></div>';
		echo '<div><dt>' . esc_html__('Date and time', 'vachr-appointments') . '</dt><dd>' . esc_html($when) . '</dd></div>';
		echo '<div><dt>' . esc_html__('Customer', 'vachr-appointments') . '</dt><dd>' . esc_html(trim($b['customer_name'] . ' ' . $b['customer_lastname'])) . '<br><small>' . esc_html($b['customer_email']) . '</small></dd></div>';
		echo '</dl>';
		if (trim((string) $b['note']) !== '') echo '<p class="note"><strong>' . esc_html__('Your note', 'vachr-appointments') . ':</strong> ' . esc_html($b['note']) . '</p>';
		echo '</section>';

		if ($total > 0) {
			$overtime_fee = max(0, (float) ($b['overtime_fee'] ?? 0));
			$payment_label = $paid ? __('Paid', 'vachr-appointments') : ((float) ($b['amount_paid'] ?? 0) > 0 ? __('Partially paid', 'vachr-appointments') : __('Unpaid', 'vachr-appointments'));
			echo '<section><h2>' . esc_html__('Payment', 'vachr-appointments') . ' <span class="badge ' . ($paid ? 'ok' : 'warn') . '">' . esc_html($payment_label) . '</span></h2>';
			echo '<table><tbody><tr><th>' . esc_html($b['service_name']) . '</th><td>' . esc_html($money(max(0, $total - $overtime_fee))) . '</td></tr>';
			if ($overtime_fee > 0) echo '<tr><th>' . esc_html__('Overtime surcharge', 'vachr-appointments') . '</th><td>' . esc_html($money($overtime_fee)) . '</td></tr>';
			echo '<tr class="total"><th>' . esc_html__('Total', 'vachr-appointments') . '</th><td>' . esc_html($money($total)) . '</td></tr></tbody></table>';
			if ((float) ($b['deposit_amount'] ?? 0) > 0) {
				echo '<p>' . esc_html__('Deposit', 'vachr-appointments') . ': <strong>' . esc_html($money($b['deposit_amount'])) . '</strong><br>' . esc_html__('Amount paid', 'vachr-appointments') . ': <strong>' . esc_html($money($b['amount_paid'])) . '</strong>';
				if ($status !== 'cancelled') echo '<br>' . esc_html__('Amount due', 'vachr-appointments') . ': <strong>' . esc_html($money(Vachr_Appointment_Deposit_Payments::amount_due($b))) . '</strong>';
				echo '</p>';
				if ($status === 'pending' && !empty($b['deposit_expires_at'])) echo '<p>' . esc_html__('Deposit payment deadline', 'vachr-appointments') . ': <strong>' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), strtotime($b['deposit_expires_at'] . ' UTC'), wp_timezone())) . '</strong></p>';
			}
			if ($paid && !empty($b['paid_at'])) {
				echo '<p class="notice ok">' . esc_html(sprintf(/* translators: %s: payment date */ __('Payment received on %s. Thank you!', 'vachr-appointments'), wp_date(get_option('date_format'), strtotime($b['paid_at'])))) . '</p>';
			} elseif ($active) {
				self::render_payment_options($b, $provider);
			}
			echo '<p><a class="button secondary" href="' . esc_url(Vachr_Appointment_Booking::receipt_url($id)) . '" target="_blank" rel="noopener">' . esc_html($paid ? __('Receipt', 'vachr-appointments') : __('Proforma invoice', 'vachr-appointments')) . '</a></p>';
			echo '</section>';
		}

		self::render_cancellation($b);

		$contact = array_filter([
			is_email($provider['email'] ?? '') ? '<a href="mailto:' . esc_attr($provider['email']) . '">' . esc_html($provider['email']) . '</a>' : '',
			trim((string) ($provider['phone'] ?? '')) !== '' ? '<a href="tel:' . esc_attr(preg_replace('/[^\d+]/', '', $provider['phone'])) . '">' . esc_html($provider['phone']) . '</a>' : '',
		]);
		if ($contact) echo '<section><h2>' . esc_html__('Contact', 'vachr-appointments') . '</h2><p>' . esc_html($provider_name) . '<br>' . implode('<br>', $contact) . '</p></section>';

		echo '</main></body></html>';
	}

	private static function render_payment_options(array $b, array $provider) {
		$id = (int) $b['id'];
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flags from redirects.
		if (isset($_GET['vachr_portal_error'])) echo '<p class="notice bad" role="alert">' . esc_html__('We could not start the payment. Please try again or contact us.', 'vachr-appointments') . '</p>';
		if (isset($_GET['vachr_portal_method'])) echo '<p class="notice ok" role="status">' . esc_html__('Payment method updated. Follow the instructions below to complete your payment.', 'vachr-appointments') . '</p>';
		if (isset($_GET['vachr_appointment_payment']) && sanitize_key(wp_unslash($_GET['vachr_appointment_payment'])) === 'success') echo '<p class="notice ok" role="status">' . esc_html__('Thank you! We are waiting for the payment confirmation; reload this page in a moment.', 'vachr-appointments') . '</p>';
		// phpcs:enable
		if ($b['status'] === 'awaiting_provider') {
			echo '<p>' . esc_html__('Payment details will be sent to you once the provider confirms your request.', 'vachr-appointments') . '</p>';
			return;
		}
		$methods = self::payable_methods($b, $provider);
		$labels = [
			'online' => __('Payment card (online)', 'vachr-appointments'),
			'bank' => __('Bank transfer', 'vachr-appointments'),
			'cash' => __('Cash on the spot', 'vachr-appointments'),
		];
		$current = in_array($b['payment_method'], $methods, true) ? $b['payment_method'] : '';
		if ($current === 'bank') {
			$bank_amount = (float) ($b['deposit_amount'] ?? 0) > 0 ? Vachr_Appointment_Deposit_Payments::amount_due($b) : (float) $b['total_price'];
			$bank = Vachr_Appointment_Booking::bank_info($id, $b['language'], $b['currency'], $bank_amount);
			echo '<div class="box"><h3>' . esc_html__('Bank transfer', 'vachr-appointments') . '</h3>' . wp_kses_post($bank['instructions']) . '<p>' . esc_html__('Payment reference', 'vachr-appointments') . ': <strong>' . esc_html($bank['reference']) . '</strong></p>';
			if ($bank['qr'] !== '') {
				Vachr_Appointment_Payment_QR::render($bank['qr'], __('Bank transfer (QR)', 'vachr-appointments'));
				Vachr_Appointment_Payment_QR::render_assets();
			}
			echo '</div>';
		} elseif ($current === 'cash') {
			echo '<p>' . esc_html__('Payment in cash on the spot.', 'vachr-appointments') . '</p>';
		}
		if (!$methods) {
			echo '<p class="notice bad">' . esc_html__('No payment method is available for this reservation. Please contact us.', 'vachr-appointments') . '</p>';
			return;
		}
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::PAY_ACTION) . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="key" value="' . esc_attr(self::key($id)) . '"><fieldset><legend>' . esc_html($current === '' || $current === 'online' ? __('Choose a payment method', 'vachr-appointments') : __('Pay another way', 'vachr-appointments')) . '</legend>';
		foreach ($methods as $i => $method) {
			echo '<label class="method"><input type="radio" name="method" value="' . esc_attr($method) . '" ' . checked($current === $method || ($current === '' && $i === 0), true, false) . '> <span>' . esc_html($labels[$method] ?? $method) . '</span></label>';
		}
		$online_first = $current === 'online' || $current === '';
		echo '</fieldset><button type="submit" class="button">' . esc_html($online_first && in_array('online', $methods, true) ? __('Continue to payment', 'vachr-appointments') : __('Use this payment method', 'vachr-appointments')) . '</button></form>';
	}
}

Vachr_Appointment_Portal::init();
