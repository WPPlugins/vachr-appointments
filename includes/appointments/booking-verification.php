<?php
/** Email ownership verification for public reservations. */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Booking_Verification {
	const OPTION = 'vachr_appointment_verify_booking_email';
	const TTL = 900;

	public static function init() {
		add_action('rest_api_init', [__CLASS__, 'routes']);
	}
	public static function enabled() { return (bool) get_option(self::OPTION, 1); }
	public static function routes() {
		foreach (['request' => 'request_code', 'verify' => 'verify_code'] as $path => $callback) {
			register_rest_route('vachr-appointments/v1', '/appointments/email/' . $path, ['methods' => 'POST', 'callback' => [__CLASS__, $callback], 'permission_callback' => '__return_true']);
		}
	}
	private static function response($data, $status = 200) {
		$r = new WP_REST_Response($data, $status);
		$r->header('Cache-Control', 'private, no-store, max-age=0');
		return $r;
	}
	private static function email($value) { return strtolower(trim(sanitize_email((string) $value))); }
	private static function lock($key) {
		global $wpdb;
		return (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $key)) === 1;
	}
	private static function unlock($key) {
		global $wpdb;
		$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
	}
	public static function request_code($req) {
		if (!self::enabled()) return self::response(['error' => 'verification_disabled'], 400);
		$data = $req->get_json_params();
		if (!is_array($data)) $data = [];
		$email = self::email($data['email'] ?? '');
		if (!is_email($email) || strlen($email) > 190 || !empty($data['hp'])) return self::response(['error' => 'invalid_contact'], 400);
		if (!Vachr_Appointment_Captcha::verify((string) ($data['captcha_token'] ?? ''), (string) ($data['captcha'] ?? ''))) return self::response(['error' => 'captcha_invalid'], 400);
		$ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));
		$email_limit = 'vap_book_verify_' . hash_hmac('sha256', 'email:' . $email, wp_salt('nonce'));
		$ip_limit = 'vap_book_verify_' . hash_hmac('sha256', 'ip:' . $ip, wp_salt('nonce'));
		// Serialize limit updates, including requests for the same address from different IPs.
		$lock = 'vap_booking_verify_requests';
		if (!self::lock($lock)) return self::response(['error' => 'rate_limited'], 429);
		try {
			$count = (int) get_transient($ip_limit);
			if (get_transient($email_limit) || $count >= 20) return self::response(['error' => 'rate_limited'], 429);
			set_transient($email_limit, 1, 60);
			set_transient($ip_limit, $count + 1, 900);
		} finally { self::unlock($lock); }
		$challenge = bin2hex(random_bytes(32));
		$pin = sprintf('%06d', random_int(0, 999999));
		$key = 'vap_booking_challenge_' . hash('sha256', $challenge);
		$payload = ['email' => $email, 'pin_hash' => hash_hmac('sha256', $challenge . '|' . $pin, wp_salt('auth')), 'attempts' => 0, 'expires' => time() + self::TTL];
		if (!set_transient($key, $payload, self::TTL)) { delete_transient($email_limit); return self::response(['error' => 'mail_unavailable'], 503); }
		$lang = Vachr_Appointment_Util::lang_code((string) ($data['language'] ?? ''));
		$sent = Vachr_Appointment_Util::in_language($lang, static function () use ($email, $pin) {
			$subject = __('Confirm your email for the reservation', 'vachr-appointments');
			$body = __('Enter this code in the booking form to verify your email:', 'vachr-appointments') . ' ' . $pin . "\n\n" . __('The code expires in 15 minutes. If you did not request it, ignore this email.', 'vachr-appointments');
			return wp_mail($email, $subject, $body);
		});
		if (!$sent) { delete_transient($key); delete_transient($email_limit); return self::response(['error' => 'mail_unavailable'], 503); }
		return self::response(['ok' => true, 'challenge' => $challenge]);
	}
	public static function verify_code($req) {
		if (!self::enabled()) return self::response(['error' => 'verification_disabled'], 400);
		$data = $req->get_json_params();
		if (!is_array($data)) $data = [];
		$challenge = (string) ($data['challenge'] ?? '');
		$pin = (string) ($data['pin'] ?? '');
		if (!preg_match('/^[a-f0-9]{64}$/D', $challenge) || !preg_match('/^\d{6}$/D', $pin)) return self::response(['error' => 'invalid_pin'], 400);
		$lock = 'vap_bv_' . substr(hash('sha256', $challenge), 0, 48);
		if (!self::lock($lock)) return self::response(['error' => 'invalid_pin'], 400);
		try {
			$key = 'vap_booking_challenge_' . hash('sha256', $challenge);
			$entry = get_transient($key);
			if (!is_array($entry) || (int) ($entry['expires'] ?? 0) <= time() || (int) ($entry['attempts'] ?? 0) >= 5) return self::response(['error' => 'invalid_pin'], 400);
			if (!hash_equals($entry['pin_hash'], hash_hmac('sha256', $challenge . '|' . $pin, wp_salt('auth')))) {
				$entry['attempts']++;
				if ($entry['attempts'] >= 5 || !set_transient($key, $entry, max(1, $entry['expires'] - time()))) delete_transient($key);
				return self::response(['error' => 'invalid_pin'], 400);
			}
			$proof = bin2hex(random_bytes(32));
			if (!set_transient('vap_booking_proof_' . hash('sha256', $proof), ['email' => $entry['email']], max(1, $entry['expires'] - time()))) return self::response(['error' => 'generic'], 503);
			delete_transient($key);
			return self::response(['ok' => true, 'proof' => $proof]);
		} finally { self::unlock($lock); }
	}
	/** Accept only a verified customer session for this exact email, or consume a one-use proof. */
	public static function verified($email, $proof) {
		global $wpdb;
		$email = self::email($email);
		if (Vachr_Appointment_Customer_Login::verified_email() === $email) return true;
		if (!preg_match('/^[a-f0-9]{64}$/D', (string) $proof)) return false;
		$key = 'vap_booking_proof_' . hash('sha256', $proof);
		$entry = get_transient($key);
		if (!is_array($entry) || !hash_equals((string) $entry['email'], $email)) return false;
		$used = 'vap_booking_used_' . hash('sha256', $proof);
		$inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $used, (string) time())); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ($inserted !== 1) return false;
		wp_schedule_single_event(time() + 1800, 'vachr_customer_login_cleanup', [$used]);
		delete_transient($key);
		return true;
	}
}
Vachr_Appointment_Booking_Verification::init();
