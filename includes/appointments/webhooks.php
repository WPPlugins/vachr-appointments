<?php
/**
 * Outgoing webhooks: an HTTP request (URL, method, headers, body with {placeholders}) sent when a reservation changes state,
 * for example to an SMS gateway or another system. Requests are queued with WP-Cron so a slow endpoint never delays a booking,
 * and a failed request is retried twice.
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Webhooks {
	const OPTION = 'vachr_appointment_webhooks';
	const LOG_OPTION = 'vachr_appointment_webhook_log';
	const SEND_HOOK = 'vachr_appointment_webhook_send';
	const TEST_ACTION = 'vachr_appointment_webhook_test';
	const MAX_HOOKS = 20;
	const MAX_ATTEMPTS = 3;
	const LOG_SIZE = 30;

	public static function init() {
		add_action(self::SEND_HOOK, [__CLASS__, 'deliver'], 10, 2);
		add_action('admin_init', [__CLASS__, 'handle_test']);
	}

	public static function events() {
		return [
			'booking_created' => __('Reservation created', 'vachr-appointments'),
			'booking_confirmed' => __('Reservation confirmed', 'vachr-appointments'),
			'booking_paid' => __('Reservation paid', 'vachr-appointments'),
			'booking_cancelled' => __('Reservation cancelled', 'vachr-appointments'),
			'booking_declined' => __('Request declined by the provider', 'vachr-appointments'),
			'booking_updated' => __('Reservation changed (time or contact details)', 'vachr-appointments'),
			'delay_notice' => __('Provider delay announced (one call per affected reservation)', 'vachr-appointments'),
		];
	}

	public static function methods() {
		return ['POST', 'GET', 'PUT', 'PATCH', 'DELETE'];
	}

	/** Placeholder => description, shown in the settings. */
	public static function variables_help() {
		return [
			'event' => __('event name, e.g. booking_created', 'vachr-appointments'),
			'booking_id' => __('reservation number', 'vachr-appointments'),
			'status' => __('reservation status', 'vachr-appointments'),
			'payment_status' => __('payment status', 'vachr-appointments'),
			'payment_method' => __('payment method', 'vachr-appointments'),
			'customer_name' => __('customer full name', 'vachr-appointments'),
			'customer_first_name' => __('customer first name', 'vachr-appointments'),
			'customer_last_name' => __('customer last name', 'vachr-appointments'),
			'customer_email' => __('customer email', 'vachr-appointments'),
			'customer_phone' => __('customer phone', 'vachr-appointments'),
			'note' => __('customer note', 'vachr-appointments'),
			'service_name' => __('service name', 'vachr-appointments'),
			'provider_name' => __('provider name', 'vachr-appointments'),
			'provider_email' => __('provider email', 'vachr-appointments'),
			'provider_phone' => __('provider phone', 'vachr-appointments'),
			'date' => __('date (YYYY-MM-DD)', 'vachr-appointments'),
			'start_time' => __('start time (HH:MM)', 'vachr-appointments'),
			'end_time' => __('end time (HH:MM)', 'vachr-appointments'),
			'start' => __('start in ISO 8601 with time zone', 'vachr-appointments'),
			'total_price' => __('total price', 'vachr-appointments'),
			'currency' => __('currency', 'vachr-appointments'),
			'cancel_fee' => __('cancellation fee', 'vachr-appointments'),
			'language' => __('reservation language', 'vachr-appointments'),
			'reservation_url' => __('customer reservation page', 'vachr-appointments'),
			'custom_fields' => __('all custom fields as JSON', 'vachr-appointments'),
			'custom_<key>' => __('one custom field by its key', 'vachr-appointments'),
			'delay_minutes' => __('delay in minutes (delay_notice only)', 'vachr-appointments'),
			'delay_expected_time' => __('expected new start time (delay_notice only)', 'vachr-appointments'),
			'site_name' => __('site name', 'vachr-appointments'),
			'site_url' => __('site URL', 'vachr-appointments'),
			'timestamp' => __('time of the event (ISO 8601)', 'vachr-appointments'),
		];
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ---------------------------------------------------------------- */

	public static function defaults() {
		return ['name' => '', 'enabled' => 1, 'events' => ['booking_created'], 'method' => 'POST', 'url' => '', 'headers' => "Content-Type: application/json", 'body' => "{\n  \"event\": \"{event}\",\n  \"booking_id\": \"{booking_id}\",\n  \"phone\": \"{customer_phone}\",\n  \"message\": \"{service_name} {date} {start_time}\"\n}"];
	}

	public static function sanitize($value) {
		$clean = [];
		foreach (is_array($value) ? array_slice($value, 0, self::MAX_HOOKS) : [] as $row) {
			if (!is_array($row)) continue;
			$hook = self::sanitize_row($row);
			// A row is never dropped silently: it is kept switched off (so the owner can fix it) and reported.
			if ($hook['url'] === '') {
				$hook['enabled'] = 0;
				add_settings_error(self::OPTION, 'webhook_url', __('A webhook needs a URL starting with http:// or https://. It was saved switched off.', 'vachr-appointments'));
			}
			$clean[] = $hook;
		}
		return $clean;
	}

	private static function sanitize_row(array $row) {
		$text = static function ($key) use ($row) { return is_scalar($row[$key] ?? null) ? (string) $row[$key] : ''; };
		$url = trim(preg_replace('/[\x00-\x20\x7f]+/', '', $text('url')));
		if ($url !== '' && !preg_match('#^https?://[^/?\#]+#i', $url)) $url = '';
		$url = substr($url, 0, 2000);
		$events = array_values(array_intersect(array_keys(self::events()), array_map('strval', is_array($row['events'] ?? null) ? $row['events'] : [])));
		$method = strtoupper($text('method'));
		$headers = [];
		foreach (preg_split('/\R/', $text('headers'), -1, PREG_SPLIT_NO_EMPTY) as $line) {
			$parts = explode(':', $line, 2);
			$name = trim($parts[0]);
			if (count($parts) < 2 || !preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $name)) continue;
			$headers[] = $name . ': ' . trim(preg_replace('/[\x00-\x1f\x7f]/', '', $parts[1]));
		}
		return [
			'name' => mb_substr(sanitize_text_field($text('name')), 0, 100),
			'enabled' => empty($row['enabled']) ? 0 : 1,
			'events' => $events,
			'method' => in_array($method, self::methods(), true) ? $method : 'POST',
			'url' => $url,
			'headers' => implode("\n", array_slice($headers, 0, 30)),
			'body' => mb_substr(str_replace("\r\n", "\n", wp_check_invalid_utf8($text('body'))), 0, 10000),
		];
	}

	public static function hooks() {
		$hooks = get_option(self::OPTION, []);
		return is_array($hooks) ? array_values(array_filter($hooks, 'is_array')) : [];
	}

	/* ------------------------------------------------------------------
	 * Firing
	 * ---------------------------------------------------------------- */

	/**
	 * Queues the webhooks subscribed to $event. $booking is a reservation id or an already loaded reservation row (needed when the
	 * row is about to be deleted). $extra adds or overrides placeholders.
	 */
	public static function fire($event, $booking, array $extra = []) {
		$hooks = array_filter(self::hooks(), static function ($h) use ($event) {
			return !empty($h['enabled']) && !empty($h['url']) && in_array($event, (array) ($h['events'] ?? []), true);
		});
		if (!$hooks) return;
		$row = is_array($booking) ? $booking : Vachr_Appointment_Booking::reservation((int) $booking);
		if (!$row) return;
		$vars = self::variables($event, $row);
		foreach ($extra as $key => $value) $vars[$key] = (string) $value;
		$queued = false;
		foreach ($hooks as $hook) {
			$request = self::build_request($hook, $vars);
			$request['hook'] = (string) ($hook['name'] ?? '');
			$request['event'] = $event;
			$request['booking_id'] = (int) $row['id'];
			$request['uid'] = wp_generate_uuid4();
			$queued = wp_schedule_single_event(time(), self::SEND_HOOK, [$request, 1]) || $queued;
		}
		if ($queued && function_exists('spawn_cron')) spawn_cron();
	}

	/** Every placeholder of a reservation as name => string. */
	public static function variables($event, array $b) {
		$provider = !empty($b['provider_id']) ? Vachr_Appointment_Data::get_provider((int) $b['provider_id']) : null;
		$provider = is_array($provider) ? $provider : [];
		$first = (string) ($b['customer_name'] ?? '');
		$last = (string) ($b['customer_lastname'] ?? '');
		$start = (string) ($b['start_time'] ?? '');
		try {
			$start_iso = (new DateTimeImmutable(($b['appt_date'] ?? '') . ' ' . $start, wp_timezone()))->format('c');
		} catch (Exception $e) {
			$start_iso = '';
		}
		$vars = [
			'event' => $event,
			'booking_id' => (string) ($b['id'] ?? ''),
			'status' => (string) ($b['status'] ?? ''),
			'payment_status' => (string) ($b['payment_status'] ?? ''),
			'payment_method' => (string) ($b['payment_method'] ?? ''),
			'customer_name' => trim($first . ' ' . $last),
			'customer_first_name' => $first,
			'customer_last_name' => $last,
			'customer_email' => (string) ($b['customer_email'] ?? ''),
			'customer_phone' => (string) ($b['customer_phone'] ?? ''),
			'note' => (string) ($b['note'] ?? ''),
			'service_name' => (string) ($b['service_name'] ?? ''),
			'provider_name' => (string) ($provider['name'] ?? ''),
			'provider_email' => (string) ($provider['email'] ?? ''),
			'provider_phone' => (string) ($provider['phone'] ?? ''),
			'date' => (string) ($b['appt_date'] ?? ''),
			'start_time' => substr($start, 0, 5),
			'end_time' => substr((string) ($b['end_time'] ?? ''), 0, 5),
			'start' => $start_iso,
			'total_price' => (string) ($b['total_price'] ?? ''),
			'currency' => (string) ($b['currency'] ?? ''),
			'cancel_fee' => (string) ($b['cancel_fee'] ?? ''),
			'language' => (string) ($b['language'] ?? ''),
			'reservation_url' => !empty($b['id']) ? Vachr_Appointment_Portal::url((int) $b['id']) : '',
			'custom_fields' => '[]',
			'delay_minutes' => '',
			'delay_expected_time' => '',
			'site_name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
			'site_url' => home_url('/'),
			'timestamp' => (new DateTimeImmutable('now', wp_timezone()))->format('c'),
		];
		$custom = json_decode((string) ($b['custom_fields'] ?? ''), true);
		if (is_array($custom) && $custom) {
			$vars['custom_fields'] = (string) wp_json_encode($custom, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			foreach ($custom as $field) {
				if (is_array($field) && !empty($field['key']) && isset($field['value']) && is_scalar($field['value'])) $vars['custom_' . sanitize_key($field['key'])] = (string) $field['value'];
			}
		}
		return $vars;
	}

	/** Replaces {placeholders}; $mode escapes values for their place: url, json, form or raw. Unknown placeholders stay as they are. */
	public static function replace($template, array $vars, $mode) {
		return preg_replace_callback('/\{([A-Za-z0-9_]+)\}/', static function ($m) use ($vars, $mode) {
			if (!array_key_exists($m[1], $vars)) return $m[0];
			$value = (string) $vars[$m[1]];
			if ($mode === 'url' || $mode === 'form') return rawurlencode($value);
			if ($mode === 'json') return substr((string) wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);
			return $mode === 'header' ? preg_replace('/[\x00-\x1f\x7f]/', ' ', $value) : $value;
		}, (string) $template);
	}

	/** Resolves one webhook definition into ['method', 'url', 'headers' => [name => value], 'body']. */
	public static function build_request(array $hook, array $vars) {
		$method = in_array($hook['method'] ?? '', self::methods(), true) ? $hook['method'] : 'POST';
		$headers = [];
		foreach (preg_split('/\R/', (string) ($hook['headers'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $line) {
			$parts = explode(':', $line, 2);
			if (count($parts) === 2) $headers[trim($parts[0])] = trim(self::replace($parts[1], $vars, 'header'));
		}
		$content_type = '';
		foreach ($headers as $name => $value) if (strtolower($name) === 'content-type') $content_type = strtolower($value);
		$template = trim((string) ($hook['body'] ?? '')) === '' ? '' : (string) $hook['body'];
		$body = '';
		if ($method !== 'GET' && $method !== 'DELETE') {
			if ($template === '') {
				$body = (string) wp_json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				if ($content_type === '') $headers['Content-Type'] = 'application/json';
			} else {
				if ($content_type === '' && preg_match('/^\s*[\[{]/', $template)) { $headers['Content-Type'] = 'application/json'; $content_type = 'application/json'; }
				$mode = strpos($content_type, 'json') !== false ? 'json' : (strpos($content_type, 'x-www-form-urlencoded') !== false ? 'form' : 'raw');
				$body = self::replace($template, $vars, $mode);
			}
		}
		return ['method' => $method, 'url' => self::replace((string) $hook['url'], $vars, 'url'), 'headers' => $headers, 'body' => $body];
	}

	/* ------------------------------------------------------------------
	 * Delivery
	 * ---------------------------------------------------------------- */

	/** Sends one request; returns [ok, code-or-error]. */
	public static function send(array $request) {
		$url = (string) ($request['url'] ?? '');
		if (!preg_match('#^https?://#i', $url)) return [false, 'invalid URL'];
		$args = [
			'method' => $request['method'],
			'headers' => $request['headers'],
			'timeout' => 10,
			'redirection' => 3,
			'user-agent' => 'Vachr-Appointments/' . (defined('VACHR_APPOINTMENTS_VERSION') ? VACHR_APPOINTMENTS_VERSION : '1') . '; ' . home_url('/'),
		];
		if ($request['body'] !== '') $args['body'] = $request['body'];
		$response = wp_remote_request($url, $args);
		if (is_wp_error($response)) return [false, mb_substr($response->get_error_message(), 0, 200)];
		$code = (int) wp_remote_retrieve_response_code($response);
		return [$code >= 200 && $code < 300, 'HTTP ' . $code];
	}

	public static function deliver($request, $attempt = 1) {
		if (!is_array($request) || empty($request['url'])) return;
		[$ok, $result] = self::send($request);
		self::log($request, $result, $ok, (int) $attempt);
		if (!$ok && $attempt < self::MAX_ATTEMPTS) {
			wp_schedule_single_event(time() + ($attempt === 1 ? 60 : 300), self::SEND_HOOK, [$request, (int) $attempt + 1]);
		}
	}

	private static function log(array $request, $result, $ok, $attempt) {
		$log = get_option(self::LOG_OPTION, []);
		if (!is_array($log)) $log = [];
		// The query string may carry a secret, so only host and path are kept.
		$parts = wp_parse_url((string) $request['url']);
		array_unshift($log, [
			'time' => current_time('mysql'),
			'hook' => (string) ($request['hook'] ?? ''),
			'event' => (string) ($request['event'] ?? ''),
			'booking_id' => (int) ($request['booking_id'] ?? 0),
			'method' => (string) $request['method'],
			'url' => ($parts['host'] ?? '') . ($parts['path'] ?? ''),
			'ok' => $ok ? 1 : 0,
			'result' => (string) $result,
			'attempt' => $attempt,
		]);
		update_option(self::LOG_OPTION, array_slice($log, 0, self::LOG_SIZE), false);
	}

	/** Sends the webhook form row posted by its Test button, with sample data, and reports the result. */
	public static function handle_test() {
		// The Test button submits the settings form to the settings page itself (admin-post.php would receive the form's own action=update).
		if (!isset($_POST[self::TEST_ACTION], $_GET['page']) || sanitize_key(wp_unslash($_GET['page'])) !== Vachr_Appointment_Settings::PAGE) return; // phpcs:ignore WordPress.Security.NonceVerification -- verified below.
		if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to do this.', 'vachr-appointments'), 403);
		check_admin_referer(self::TEST_ACTION, '_vap_webhook_nonce');
		$index = absint(wp_unslash($_POST[self::TEST_ACTION] ?? 0)); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$rows = isset($_POST[self::OPTION]) && is_array($_POST[self::OPTION]) ? wp_unslash($_POST[self::OPTION]) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified above; sanitized by sanitize_row().
		$notice = 'webhook_test_missing';
		if (isset($rows[$index]) && is_array($rows[$index])) {
			$hook = self::sanitize_row($rows[$index]);
			if ($hook['url'] === '') {
				$notice = 'webhook_test_url';
			} else {
				$sample = [
					'id' => 0, 'provider_id' => 0, 'status' => 'confirmed', 'payment_status' => 'unpaid', 'payment_method' => 'cash',
					'customer_name' => 'Jana', 'customer_lastname' => 'Nováková', 'customer_email' => 'jana@example.com', 'customer_phone' => '+420777123456',
					'note' => 'Test', 'service_name' => 'Consultation', 'appt_date' => wp_date('Y-m-d', time() + DAY_IN_SECONDS), 'start_time' => '10:00:00', 'end_time' => '10:30:00',
					'total_price' => '40.00', 'currency' => 'EUR', 'cancel_fee' => '0.00', 'language' => 'en', 'custom_fields' => '',
				];
				$vars = self::variables('test', $sample);
				$vars['booking_id'] = '0';
				[$ok, $result] = self::send(self::build_request($hook, $vars));
				$notice = ($ok ? 'webhook_test_ok:' : 'webhook_test_fail:') . $result;
			}
		}
		wp_safe_redirect(add_query_arg(['page' => Vachr_Appointment_Settings::PAGE, 'tab' => 'webhooks', 'vap_notice' => rawurlencode($notice)], admin_url('admin.php')));
		exit;
	}

	/* ------------------------------------------------------------------
	 * Admin UI
	 * ---------------------------------------------------------------- */

	public static function render_row(array $hook, $index) {
		$hook = $hook + self::defaults();
		$name = self::OPTION . '[' . $index . ']';
		?>
		<fieldset class="vap-repeater__item vap-webhook">
			<div class="vap-repeater__header">
				<strong><?php esc_html_e('Webhook', 'vachr-appointments'); ?></strong>
				<button type="button" class="button-link button-link-delete" data-vap-repeater-remove><?php esc_html_e('Remove', 'vachr-appointments'); ?></button>
			</div>
			<div class="vap-repeater__grid">
				<label><span><?php esc_html_e('Name', 'vachr-appointments'); ?></span><input type="text" class="regular-text" name="<?php echo esc_attr($name); ?>[name]" value="<?php echo esc_attr((string) $hook['name']); ?>" placeholder="<?php esc_attr_e('SMS gateway', 'vachr-appointments'); ?>"></label>
				<label><span><?php esc_html_e('Method', 'vachr-appointments'); ?></span><select name="<?php echo esc_attr($name); ?>[method]"><?php foreach (self::methods() as $method) : ?><option value="<?php echo esc_attr($method); ?>" <?php selected($hook['method'], $method); ?>><?php echo esc_html($method); ?></option><?php endforeach; ?></select></label>
				<label><span><?php esc_html_e('Active', 'vachr-appointments'); ?></span><input type="checkbox" name="<?php echo esc_attr($name); ?>[enabled]" value="1" <?php checked(!empty($hook['enabled'])); ?>></label>
			</div>
			<label class="vap-repeater__wide"><span><?php esc_html_e('URL', 'vachr-appointments'); ?></span><input type="text" class="large-text code" name="<?php echo esc_attr($name); ?>[url]" value="<?php echo esc_attr((string) $hook['url']); ?>" placeholder="https://sms.example.com/send?to={customer_phone}"></label>
			<p class="vap-repeater__wide"><strong><?php esc_html_e('Send when', 'vachr-appointments'); ?></strong><br>
				<?php foreach (self::events() as $event => $label) : ?>
					<label style="display:inline-block;margin-right:16px"><input type="checkbox" name="<?php echo esc_attr($name); ?>[events][]" value="<?php echo esc_attr($event); ?>" <?php checked(in_array($event, (array) $hook['events'], true)); ?>> <?php echo esc_html($label); ?></label>
				<?php endforeach; ?>
			</p>
			<label class="vap-repeater__wide"><span><?php esc_html_e('Headers (one per line, Name: value)', 'vachr-appointments'); ?></span><textarea class="large-text code" rows="3" name="<?php echo esc_attr($name); ?>[headers]" placeholder="Authorization: Bearer your-token"><?php echo esc_textarea((string) $hook['headers']); ?></textarea></label>
			<label class="vap-repeater__wide"><span><?php esc_html_e('Body (not sent with GET and DELETE)', 'vachr-appointments'); ?></span><textarea class="large-text code" rows="7" name="<?php echo esc_attr($name); ?>[body]"><?php echo esc_textarea((string) $hook['body']); ?></textarea></label>
			<p class="description"><?php esc_html_e('Leave the body empty to send all variables as JSON. Values are escaped for the place they are used: URL-encoded in the URL, JSON-escaped when the Content-Type header is JSON, URL-encoded for application/x-www-form-urlencoded.', 'vachr-appointments'); ?></p>
			<p><button type="submit" class="button" formaction="<?php echo esc_url(add_query_arg(['page' => Vachr_Appointment_Settings::PAGE, 'tab' => 'webhooks'], admin_url('admin.php'))); ?>" formmethod="post" name="<?php echo esc_attr(self::TEST_ACTION); ?>" value="<?php echo esc_attr((string) $index); ?>"><?php esc_html_e('Send a test request', 'vachr-appointments'); ?></button>
				<span class="description"><?php esc_html_e('Uses the values in this form (no need to save first) and sample reservation data.', 'vachr-appointments'); ?></span></p>
		</fieldset>
		<?php
	}

	public static function render_settings() {
		$hooks = self::hooks();
		?>
		<h2><?php esc_html_e('Webhooks', 'vachr-appointments'); ?></h2>
		<p><?php esc_html_e('Call another system (an SMS gateway, a CRM, Zapier, ...) when a reservation changes. Requests are sent in the background; a failed request is retried twice.', 'vachr-appointments'); ?></p>
		<div class="notice notice-info inline" style="padding:8px 14px">
			<p><strong><?php esc_html_e('Quick start', 'vachr-appointments'); ?></strong></p>
			<ol>
				<li><?php esc_html_e('Click “Add webhook” and enter the URL of the system you want to call, for example your SMS gateway.', 'vachr-appointments'); ?></li>
				<li><?php esc_html_e('Tick the events that should trigger the call.', 'vachr-appointments'); ?></li>
				<li><?php esc_html_e('Add the headers (for example Authorization) and the body that the other system expects, as described in its API documentation. Put variables in curly braces wherever the data should appear.', 'vachr-appointments'); ?></li>
				<li><?php esc_html_e('Press “Send a test request” to check the connection, then save the settings.', 'vachr-appointments'); ?></li>
			</ol>
			<p><strong><?php esc_html_e('Example: SMS gateway with a GET request', 'vachr-appointments'); ?></strong><br>
				<code>GET https://sms.example.com/send?key=SECRET&amp;to={customer_phone}&amp;text=Reservation+{date}+{start_time}</code></p>
			<p><strong><?php esc_html_e('Example: JSON body for Zapier, Make or your own API', 'vachr-appointments'); ?></strong><br>
				<code>POST</code> · <code>Content-Type: application/json</code> · <code>{"phone": "{customer_phone}", "text": "{service_name}, {date} {start_time}"}</code></p>
			<p class="description"><?php esc_html_e('A call is successful when the other system answers with an HTTP status 2xx. The log below the form shows the result of every call. In a JSON body keep the quotes around text variables; the value itself is escaped for you.', 'vachr-appointments'); ?></p>
		</div>
		<details class="vap-repeater__details">
			<summary><?php esc_html_e('Available variables', 'vachr-appointments'); ?></summary>
			<p class="description"><?php esc_html_e('Use them in the URL, headers and body, for example {customer_phone}.', 'vachr-appointments'); ?></p>
			<ul>
				<?php foreach (self::variables_help() as $var => $description) : ?>
					<li><code>{<?php echo esc_html($var); ?>}</code> — <?php echo esc_html($description); ?></li>
				<?php endforeach; ?>
			</ul>
		</details>
		<?php wp_nonce_field(self::TEST_ACTION, '_vap_webhook_nonce', false); ?>
		<?php // First submit button of the form = the one Enter triggers; without it Enter in a field would press the first "Send a test request". ?>
		<button type="submit" class="screen-reader-text" tabindex="-1" aria-hidden="true"><?php esc_html_e('Save Changes'); ?></button>
		<input type="hidden" name="<?php echo esc_attr(self::OPTION); ?>_present" value="1">
		<div class="vap-repeater" data-vap-repeater data-next-index="<?php echo esc_attr((string) count($hooks)); ?>">
			<?php foreach ($hooks as $index => $hook) self::render_row($hook, $index); ?>
		</div>
		<template data-vap-repeater-template><?php self::render_row(self::defaults(), '__INDEX__'); ?></template>
		<p><button type="button" class="button" data-vap-repeater-add><?php esc_html_e('Add webhook', 'vachr-appointments'); ?></button></p>
		<?php
	}

	public static function render_log() {
		$log = get_option(self::LOG_OPTION, []);
		?>
		<h2><?php esc_html_e('Recent webhook calls', 'vachr-appointments'); ?></h2>
		<?php if (!is_array($log) || !$log) : ?>
			<p><?php esc_html_e('Nothing has been sent yet.', 'vachr-appointments'); ?></p>
		<?php else : ?>
			<table class="widefat striped"><thead><tr>
				<th><?php esc_html_e('Time', 'vachr-appointments'); ?></th><th><?php esc_html_e('Webhook', 'vachr-appointments'); ?></th><th><?php esc_html_e('Event', 'vachr-appointments'); ?></th>
				<th><?php esc_html_e('Reservation', 'vachr-appointments'); ?></th><th><?php esc_html_e('Request', 'vachr-appointments'); ?></th><th><?php esc_html_e('Result', 'vachr-appointments'); ?></th>
			</tr></thead><tbody>
				<?php foreach ($log as $entry) : ?>
					<tr>
						<td><?php echo esc_html((string) $entry['time']); ?></td>
						<td><?php echo esc_html((string) $entry['hook']); ?></td>
						<td><?php echo esc_html((string) $entry['event']); ?></td>
						<td><?php echo $entry['booking_id'] ? '#' . (int) $entry['booking_id'] : ''; ?></td>
						<td><code><?php echo esc_html($entry['method'] . ' ' . $entry['url']); ?></code></td>
						<td><?php echo $entry['ok'] ? '✓ ' : '✗ '; echo esc_html((string) $entry['result']); if ((int) $entry['attempt'] > 1) echo esc_html(' (' . sprintf(/* translators: %d: attempt number */ __('attempt %d', 'vachr-appointments'), (int) $entry['attempt']) . ')'); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody></table>
		<?php endif;
	}

	/** Translated result message of the Test button (the notice travels in the vap_notice query argument). */
	public static function render_test_notice() {
		foreach (get_settings_errors(self::OPTION) as $error) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($error['message']) . '</p></div>';
		}
		$notice = rawurldecode(sanitize_text_field(wp_unslash($_GET['vap_notice'] ?? ''))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if (strpos($notice, 'webhook_test_') !== 0) return;
		[$code, $detail] = array_pad(explode(':', $notice, 2), 2, '');
		if ($code === 'webhook_test_ok') {
			/* translators: %s: HTTP status */
			$message = sprintf(__('Test request sent: %s', 'vachr-appointments'), $detail);
			$class = 'notice-success';
		} elseif ($code === 'webhook_test_fail') {
			/* translators: %s: HTTP status or error */
			$message = sprintf(__('Test request failed: %s', 'vachr-appointments'), $detail);
			$class = 'notice-error';
		} else {
			$message = $code === 'webhook_test_url' ? __('Enter a URL starting with http:// or https:// first.', 'vachr-appointments') : __('The webhook was not found in the form.', 'vachr-appointments');
			$class = 'notice-warning';
		}
		echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
	}
}

Vachr_Appointment_Webhooks::init();
