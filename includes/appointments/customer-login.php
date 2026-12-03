<?php
/** Email-verified access for returning appointment customers. */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Customer_Login {
	const COOKIE = 'vachr_appointment_customer';
	const TTL = 604800;
	const OPTION = 'vachr_appointment_customer_login_enabled';

	public static function enabled() {
		return (bool) get_option(self::OPTION, 1);
	}

	public static function init() {
		add_action('rest_api_init', [__CLASS__, 'routes']);
		add_action('vachr_customer_login_cleanup', 'delete_option');
		foreach (['vachr_customer_verify' => 'verify', 'vachr_customer_confirm' => 'confirm'] as $action => $method) {
			add_action('admin_post_' . $action, [__CLASS__, $method]);
			add_action('admin_post_nopriv_' . $action, [__CLASS__, $method]);
		}
	}

	public static function routes() {
		foreach (['request' => 'request_link', 'pin' => 'verify_pin', 'profile' => 'profile', 'logout' => 'logout'] as $path => $callback) {
			register_rest_route('vachr-appointments/v1', '/customer/' . $path, ['methods' => $path === 'profile' ? 'GET' : 'POST', 'callback' => [__CLASS__, $callback], 'permission_callback' => '__return_true']);
		}
	}

	private static function response($data, $status = 200) {
		$r = new WP_REST_Response($data, $status);
		$r->header('Cache-Control', 'private, no-store, max-age=0');
		return $r;
	}

	private static function customer_by_email($email) {
		global $wpdb;
		$table = Vachr_Appointment_DB::tables()['customers'];
		return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE email = %s AND archived_at IS NULL", $email), ARRAY_A);
	}

	private static function pin_key($email) {
		return 'vap_pin_' . hash_hmac('sha256', $email, wp_salt('nonce'));
	}

	public static function request_link($req) {
		if (!self::enabled()) return self::response(['ok' => false, 'error' => 'disabled'], 403);
		$data = $req->get_json_params();
		if (!is_array($data)) $data = [];
		$email = strtolower(trim(sanitize_email((string) ($data['email'] ?? ''))));
		// Limits apply both to an address and to the requesting IP. The same response is returned for unknown addresses.
		$ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));
		$email_limit = 'vap_login_limit_' . hash_hmac('sha256', 'email:' . $email, wp_salt('nonce'));
		$limits = [];
		foreach (['email:' . $email => [1, 60], 'ip:' . $ip => [20, 900]] as $key => $rule) {
			$limit = 'vap_login_limit_' . hash_hmac('sha256', $key, wp_salt('nonce'));
			$count = (int) get_transient($limit);
			if ($count >= $rule[0]) return self::response(['ok' => false, 'error' => 'rate_limited'], 429);
			$limits[] = [$limit, $count + 1, $rule[1]];
		}
		foreach ($limits as $limit) set_transient($limit[0], $limit[1], $limit[2]);
		$customer = is_email($email) ? self::customer_by_email($email) : null;
		if ($customer) {
			$token = bin2hex(random_bytes(32));
			$pin = sprintf('%06d', random_int(0, 999999));
			$key = 'vap_login_' . hash('sha256', $token);
			$return = wp_validate_redirect(esc_url_raw((string) ($data['return_url'] ?? '')), home_url('/'));
			if (!set_transient($key, ['email' => $email, 'return' => $return, 'pin_hash' => hash_hmac('sha256', $token . '|' . $pin, wp_salt('auth'))], 15 * MINUTE_IN_SECONDS) || !set_transient(self::pin_key($email), ['token' => $token, 'attempts' => 0], 15 * MINUTE_IN_SECONDS)) {
				delete_transient($key);
				delete_transient($email_limit);
				return self::response(['ok' => false, 'error' => 'mail_unavailable'], 503);
			}
			$url = add_query_arg(['action' => 'vachr_customer_verify', 'token' => $token], admin_url('admin-post.php'));
			$sent = Vachr_Appointment_Util::in_language($customer['language'], static function () use ($email, $url, $pin) {
				$subject = __('Your sign-in code and link', 'vachr-appointments');
				$message = __('Your sign-in PIN:', 'vachr-appointments') . ' ' . $pin . "\n\n" . __('Or use this link to sign in. Both expire in 15 minutes:', 'vachr-appointments') . "\n\n" . $url . "\n\n" . __('If you did not request this link, you can ignore this email.', 'vachr-appointments');
				return wp_mail($email, $subject, $message);
			});
			if (!$sent) {
				delete_transient($key);
				delete_transient(self::pin_key($email));
				delete_transient($email_limit);
				return self::response(['ok' => false, 'error' => 'mail_unavailable'], 503);
			}
		}
		return self::response(['ok' => true]);
	}

	private static function valid_token($token) {
		if (!preg_match('/^[a-f0-9]{64}$/', $token)) return false;
		return get_transient('vap_login_' . hash('sha256', $token));
	}

	/** Consume a link/PIN only once, even if both are submitted simultaneously. */
	private static function consume($token, array $data) {
		global $wpdb;
		if (!self::customer_by_email($data['email'])) return false;
		$used_key = 'vap_used_' . hash('sha256', $token);
		// A direct INSERT IGNORE relies on the unique option_name index, even with a persistent object cache.
		$inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $used_key, (string) time())); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ($inserted !== 1) return false;
		wp_cache_delete($used_key, 'options');
		wp_schedule_single_event(time() + 1800, 'vachr_customer_login_cleanup', [$used_key]);
		delete_transient('vap_login_' . hash('sha256', $token));
		$pin_key = self::pin_key($data['email']);
		$pin_data = get_transient($pin_key);
		if (is_array($pin_data) && ($pin_data['token'] ?? '') === $token) delete_transient($pin_key);
		$session = bin2hex(random_bytes(32));
		if (!set_transient('vap_session_' . hash('sha256', $session), ['email' => $data['email'], 'csrf' => bin2hex(random_bytes(32))], self::TTL)) return false;
		return setcookie(self::COOKIE, $session, ['expires' => time() + self::TTL, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
	}

	public static function verify_pin($req) {
		if (!self::enabled()) return self::response(['ok' => false, 'error' => 'disabled'], 403);
		global $wpdb;
		$data = $req->get_json_params();
		if (!is_array($data)) $data = [];
		$email = strtolower(trim(sanitize_email((string) ($data['email'] ?? ''))));
		$pin = (string) ($data['pin'] ?? '');
		if (!is_email($email) || !preg_match('/^\d{6}$/D', $pin)) return self::response(['ok' => false, 'error' => 'invalid_pin'], 400);
		// Database advisory lock keeps the five-attempt limit effective for concurrent requests.
		$lock = 'vap_pin_' . substr(hash_hmac('sha256', $email, wp_salt('nonce')), 0, 48);
		if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) return self::response(['ok' => false, 'error' => 'invalid_pin'], 400);
		try {
			$key = self::pin_key($email);
			$challenge = get_transient($key);
			if (!is_array($challenge) || (int) ($challenge['attempts'] ?? 0) >= 5) return self::response(['ok' => false, 'error' => 'invalid_pin'], 400);
			$token = (string) ($challenge['token'] ?? '');
			$login = self::valid_token($token);
			$valid = is_array($login) && isset($login['pin_hash']) && hash_equals($login['pin_hash'], hash_hmac('sha256', $token . '|' . $pin, wp_salt('auth')));
			if (!$valid) {
				$challenge['attempts'] = (int) $challenge['attempts'] + 1;
				if ($challenge['attempts'] >= 5) delete_transient($key);
				elseif (!set_transient($key, $challenge, 15 * MINUTE_IN_SECONDS)) delete_transient($key);
				return self::response(['ok' => false, 'error' => 'invalid_pin'], 400);
			}
			if (!self::consume($token, $login)) return self::response(['ok' => false, 'error' => 'invalid_pin'], 400);
			return self::response(['ok' => true]);
		} finally {
			$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
	}

	public static function verify() {
		if (!self::enabled()) wp_die(esc_html__('This sign-in link has expired or is invalid.', 'vachr-appointments'), '', ['response' => 403]);
		$token = sanitize_text_field(wp_unslash($_GET['token'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- bearer link.
		nocache_headers();
		header('Referrer-Policy: no-referrer');
		header('X-Robots-Tag: noindex, nofollow');
		if (!self::valid_token($token)) wp_die(esc_html__('This sign-in link has expired or is invalid.', 'vachr-appointments'), '', ['response' => 403]);
		setcookie('vachr_customer_verify', hash_hmac('sha256', $token, wp_salt('nonce')), ['expires' => time() + 900, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Strict']);
		// A confirmation POST prevents email security scanners from consuming the link.
		$css = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointment-portal.css';
		wp_enqueue_style('vachr-appointments-portal', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointment-portal.css', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($css));
		echo '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>' . esc_html__('Sign in', 'vachr-appointments') . '</title>';
		wp_print_styles('vachr-appointments-portal');
		echo '</head><body><main class="vap-portal"><h1>' . esc_html__('Sign in', 'vachr-appointments') . '</h1><p class="lead">' . esc_html(get_bloginfo('name')) . '</p><section><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vachr_customer_confirm"><input type="hidden" name="token" value="' . esc_attr($token) . '"><button class="button" type="submit">' . esc_html__('Continue to your account', 'vachr-appointments') . '</button></form></section></main></body></html>';
		exit;
	}

	public static function confirm() {
		if (!self::enabled()) wp_die(esc_html__('This sign-in link has expired or is invalid.', 'vachr-appointments'), '', ['response' => 403]);
		$token = sanitize_text_field(wp_unslash($_POST['token'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- one-time bearer token.
		$data = self::valid_token($token);
		$verify_cookie = sanitize_text_field(wp_unslash($_COOKIE['vachr_customer_verify'] ?? ''));
		if (!$data || !hash_equals(hash_hmac('sha256', $token, wp_salt('nonce')), $verify_cookie) || !self::customer_by_email($data['email'])) wp_die(esc_html__('This sign-in link has expired or is invalid.', 'vachr-appointments'), '', ['response' => 403]);
		if (!self::consume($token, $data)) wp_die(esc_html__('This sign-in link has expired or is invalid.', 'vachr-appointments'), '', ['response' => 403]);
		nocache_headers();
		wp_safe_redirect(wp_validate_redirect($data['return'], home_url('/')), 303);
		exit;
	}

	private static function session() {
		$token = sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE] ?? ''));
		if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
		$data = get_transient('vap_session_' . hash('sha256', $token));
		return is_array($data) && self::customer_by_email($data['email']) ? $data : null;
	}

	/** Verified email for the current customer session, or an empty string. */
	public static function verified_email() {
		if (!self::enabled()) return '';
		$session = self::session();
		return $session ? strtolower(trim((string) $session['email'])) : '';
	}

	public static function profile() {
		global $wpdb;
		if (!self::enabled()) return self::response(['enabled' => false, 'signed_in' => false]);
		$session = self::session();
		if (!$session) return self::response(['signed_in' => false]);
		$c = self::customer_by_email($session['email']);
		$table = Vachr_Appointment_DB::tables()['reservations'];
		$rows = $wpdb->get_results($wpdb->prepare("SELECT id, service_name, appt_date, start_time FROM {$table} WHERE customer_email = %s ORDER BY appt_date DESC, start_time DESC LIMIT 100", $session['email']), ARRAY_A) ?: [];
		foreach ($rows as &$row) $row['url'] = Vachr_Appointment_Portal::url((int) $row['id']);
		unset($row);
		return self::response(['signed_in' => true, 'csrf' => $session['csrf'], 'customer' => array_intersect_key($c, array_flip(['first_name', 'last_name', 'email', 'phone', 'street', 'country', 'language'])), 'reservations' => $rows]);
	}

	public static function logout($req) {
		$session = self::session();
		if (!$session || !hash_equals($session['csrf'], (string) $req->get_header('x_vachr_customer_csrf'))) return self::response(['ok' => false], 403);
		$token = sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE] ?? ''));
		delete_transient('vap_session_' . hash('sha256', $token));
		setcookie(self::COOKIE, '', ['expires' => time() - 3600, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
		return self::response(['ok' => true]);
	}
}
Vachr_Appointment_Customer_Login::init();
