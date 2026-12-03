<?php
/**
 * Admin screens of the appointments module: providers (wizard), services and reservations.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

// Custom tables, queried directly on purpose.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
class Vachr_Appointment_Admin {
	const PROVIDERS_PAGE = 'vachr-appointment';
	const EDIT_PAGE = 'vachr-appointment-provider';
	const SERVICES_PAGE = 'vachr-appointment-services';
	const BOOKINGS_PAGE = 'vachr-appointment-bookings';
	const CUSTOMERS_PAGE = 'vachr-appointment-customers';
	const SETTINGS_PAGE = 'vachr-appointment-settings';

	public static function init() {
		add_action('admin_menu', [__CLASS__, 'admin_menu'], 20);
		add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
		add_action('admin_post_vachr_appointment_provider_save', [__CLASS__, 'handle_provider_save']);
		add_action('admin_post_vachr_appointment_provider_archive', [__CLASS__, 'handle_provider_archive']);
		add_action('admin_post_vachr_appointment_provider_status', [__CLASS__, 'handle_provider_status']);
		add_action('admin_post_vachr_appointment_service_save', [__CLASS__, 'handle_service_save']);
		add_action('admin_post_vachr_appointment_service_delete', [__CLASS__, 'handle_service_delete']);
		add_action('admin_post_vachr_appointment_booking_status', [__CLASS__, 'handle_booking_status']);
		add_action('admin_post_vachr_appointment_booking_edit', [__CLASS__, 'handle_booking_edit']);
		add_action('admin_post_vachr_appointment_customer_save', [__CLASS__, 'handle_customer_save']);
		add_action('admin_post_vachr_appointment_customer_archive', [__CLASS__, 'handle_customer_archive']);
	}

	private static function t() {
		return Vachr_Appointment_DB::tables();
	}

	public static function admin_menu() {
		$cap = 'manage_options';
		// The top-level menu opens the first submenu page: reservations by default, services or providers while none exist yet.
		$pages = [
			self::BOOKINGS_PAGE => [__('Appointment reservations', 'vachr-appointments'), __('Reservations', 'vachr-appointments'), [__CLASS__, 'page_bookings']],
			self::PROVIDERS_PAGE => [__('Providers', 'vachr-appointments'), __('Providers', 'vachr-appointments'), [__CLASS__, 'page_providers']],
			self::SERVICES_PAGE => [__('Services', 'vachr-appointments'), __('Services', 'vachr-appointments'), [__CLASS__, 'page_services']],
			Vachr_Appointment_Waitlist::PAGE => [__('Waiting list', 'vachr-appointments'), __('Waiting list', 'vachr-appointments'), [Vachr_Appointment_Waitlist::class, 'page_admin']],
			self::CUSTOMERS_PAGE => [__('Customers', 'vachr-appointments'), __('Customers', 'vachr-appointments'), [__CLASS__, 'page_customers']],
			self::SETTINGS_PAGE => [__('Settings', 'vachr-appointments'), __('Settings', 'vachr-appointments'), ['Vachr_Appointment_Settings', 'page']],
		];
		$first = self::landing_page();
		$pages = [$first => $pages[$first]] + $pages;
		add_menu_page(__('Appointments', 'vachr-appointments'), __('Appointments', 'vachr-appointments'), $cap, $first, $pages[$first][2], 'dashicons-calendar-alt', 28);
		foreach ($pages as $slug => $page) add_submenu_page($first, $page[0], $page[1], $cap, $slug, $page[2]);
		// Reachable from the Providers page buttons, so no menu entries of their own.
		// Use a non-menu admin.php parent so these pages stay hidden while WordPress can resolve their titles.
		add_submenu_page('admin.php', __('Add provider', 'vachr-appointments'), __('Add provider', 'vachr-appointments'), $cap, self::EDIT_PAGE, [__CLASS__, 'page_edit']);
		add_submenu_page('admin.php', __('Create booking page', 'vachr-appointments'), __('Create booking page', 'vachr-appointments'), $cap, Vachr_Appointment_Page_Wizard::PAGE, [Vachr_Appointment_Page_Wizard::class, 'render']);
	}

	// Page the top-level "Appointments" menu item opens: services first if none are set up, then providers, otherwise reservations.
	private static function landing_page() {
		global $wpdb;
		$t = self::t();
		if (!(int) $wpdb->get_var("SELECT COUNT(*) FROM {$t['services']} WHERE status = 'active'")) return self::SERVICES_PAGE;
		if (!(int) $wpdb->get_var("SELECT COUNT(*) FROM {$t['providers']} WHERE status <> 'archived'")) return self::PROVIDERS_PAGE;
		return self::BOOKINGS_PAGE;
	}

	public static function enqueue($hook) {
		$is_edit = strpos((string) $hook, self::EDIT_PAGE) !== false;
		$is_settings = strpos((string) $hook, self::SETTINGS_PAGE) !== false;
		$is_bookings = strpos((string) $hook, self::BOOKINGS_PAGE) !== false;
		$is_customers = strpos((string) $hook, self::CUSTOMERS_PAGE) !== false;
		$is_services = strpos((string) $hook, self::SERVICES_PAGE) !== false;
		$is_providers = substr((string) $hook, -strlen(self::PROVIDERS_PAGE)) === self::PROVIDERS_PAGE; // PROVIDERS_PAGE is a prefix of the other page slugs.
		if (!$is_edit && !$is_settings && !$is_bookings && !$is_customers && !$is_services && !$is_providers) return;
		$css = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments.css';
		wp_enqueue_style('vachr-appointments-admin', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments.css', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($css));
		if (!$is_edit) {
			if ($is_bookings) {
				$js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments-bookings-admin.js';
				wp_enqueue_script('vachr-appointments-bookings-admin', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments-bookings-admin.js', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($js), true);
				wp_localize_script('vachr-appointments-bookings-admin', 'VAPBookingsAdmin', [
					'restUrl' => esc_url_raw(rest_url('vachr-appointments/v1/')),
					'restNonce' => wp_create_nonce('wp_rest'),
					'weekStart' => (int) get_option('start_of_week', 1),
					'locale' => str_replace('_', '-', determine_locale()),
					'labels' => [
						'previous' => __('Previous month', 'vachr-appointments'), 'next' => __('Next month', 'vachr-appointments'),
						'loading' => __('Loading available times…', 'vachr-appointments'), 'breakTime' => __('Break', 'vachr-appointments'), 'noTimes' => __('No available times on this day.', 'vachr-appointments'),
						'chooseDate' => __('Choose a date in the calendar.', 'vachr-appointments'), 'chooseTime' => __('Choose an available time.', 'vachr-appointments'), 'noCustomer' => __('No customer found.', 'vachr-appointments'), 'unavailable' => __('This time is unavailable.', 'vachr-appointments'),
						'fieldName' => __('Field name', 'vachr-appointments'), 'fieldValue' => __('Value', 'vachr-appointments'), 'addField' => __('Add field', 'vachr-appointments'), 'removeField' => __('Remove', 'vachr-appointments'),
					],
				]);
			} elseif ($is_customers) {
				$js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments-customers-admin.js';
				wp_enqueue_script('vachr-appointments-customers-admin', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments-customers-admin.js', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($js), true);
				wp_localize_script('vachr-appointments-customers-admin', 'VAPCustomersAdmin', [
					'weekdays' => self::weekday_labels(),
					'labels' => ['addTimeRange' => __('Add time range', 'vachr-appointments'), 'remove' => __('Remove', 'vachr-appointments')],
				]);
			} elseif ($is_settings && in_array(sanitize_key(wp_unslash($_GET['tab'] ?? 'general')), ['payments', 'email-payments', 'cancellation', 'webhooks'], true)) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only selection of the active settings tab.
				$js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments-payments-admin.js';
				wp_enqueue_script('vachr-appointments-payments-admin', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments-payments-admin.js', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($js), true);
			} elseif ($is_settings && sanitize_key(wp_unslash($_GET['tab'] ?? 'general')) === 'appearance') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only selection of the active settings tab.
				$js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments-appearance-admin.js';
				wp_enqueue_script('vachr-appointments-appearance-admin', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments-appearance-admin.js', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($js), true);
				wp_localize_script('vachr-appointments-appearance-admin', 'VAPAppearance', [
					'presets' => Vachr_Appointment_Settings::appearance_presets(),
					'designs' => Vachr_Appointment_Settings::appearance_designs(),
					'colorVars' => Vachr_Appointment_Settings::appearance_color_vars(),
					'inheritVars' => Vachr_Appointment_Settings::appearance_inheritable(),
				]);
			} elseif ($is_settings && sanitize_key(wp_unslash($_GET['tab'] ?? 'general')) === 'general') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only selection of the active settings tab.
				$js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments-custom-fields-admin.js';
				wp_enqueue_script('vachr-appointments-custom-fields-admin', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments-custom-fields-admin.js', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($js), true);
				wp_localize_script('vachr-appointments-custom-fields-admin', 'VAPCustomFieldsAdmin', [
					'languages' => array_values(Vachr_Appointment_Util::languages()),
					'fields' => Vachr_Appointment_Settings::booking_custom_fields(),
					'labels' => [
						'fieldName' => __('Field name', 'vachr-appointments'), 'description' => __('Description', 'vachr-appointments'),
						'type' => __('Type', 'vachr-appointments'), 'required' => __('Required', 'vachr-appointments'), 'options' => __('Options', 'vachr-appointments'),
						'addField' => __('Add field', 'vachr-appointments'), 'addOption' => __('Add option', 'vachr-appointments'), 'remove' => __('Remove', 'vachr-appointments'),
						'text' => __('Text', 'vachr-appointments'), 'textarea' => __('Long text', 'vachr-appointments'), 'number' => __('Number', 'vachr-appointments'),
						'select' => __('Dropdown', 'vachr-appointments'), 'checkbox' => __('Boolean (checkbox)', 'vachr-appointments'), 'date' => __('Date', 'vachr-appointments'),
					],
				]);
			}
			return;
		}
		wp_enqueue_media();
		$repeater_js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments-payments-admin.js';
		wp_enqueue_script('vachr-appointments-payments-admin', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments-payments-admin.js', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($repeater_js), true);
		$js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments-admin.js';
		wp_enqueue_script('vachr-appointments-admin', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments-admin.js', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($js), true);
	}

	private static function url($page, array $args = []) {
		return add_query_arg(array_merge(['page' => $page], $args), admin_url('admin.php'));
	}

	private static function redirect($page, $args = [], $notice = '') {
		if ($notice !== '') $args['notice'] = $notice;
		wp_safe_redirect(self::url($page, $args));
		exit;
	}

	private static function guard($nonce_action) {
		if (!current_user_can('manage_options')) wp_die(esc_html__('Permission denied.', 'vachr-appointments'), 403);
		check_admin_referer($nonce_action);
	}

	private static function notice() {
		$notice = isset($_GET['notice']) ? sanitize_key(wp_unslash($_GET['notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ($notice === '') return;
		$text = $notice === 'deactivated'
			? __('It has reservations, so it was deactivated instead of deleted.', 'vachr-appointments')
			: ($notice === 'provider_activated' ? __('Provider activated.', 'vachr-appointments') : ($notice === 'provider_deactivated' ? __('Provider deactivated.', 'vachr-appointments') : ($notice === 'provider_archived' ? __('Provider archived.', 'vachr-appointments') : ($notice === 'provider_restored' ? __('Provider restored. It is inactive until you set it to active.', 'vachr-appointments') : ($notice === 'edit_error' ? __('The changes could not be saved. Check the contact details and choose an available time.', 'vachr-appointments') : __('Done.', 'vachr-appointments'))))));
		echo '<div class="notice ' . ($notice === 'edit_error' ? 'notice-error' : 'notice-success') . ' is-dismissible"><p>' . esc_html($text) . '</p></div>';
	}

	private static function weekday_labels() {
		return [1 => __('Mon'), 2 => __('Tue'), 3 => __('Wed'), 4 => __('Thu'), 5 => __('Fri'), 6 => __('Sat'), 7 => __('Sun')]; // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core strings.
	}

	/* ------------------------------------------------------------------
	 * Saving
	 * ---------------------------------------------------------------- */

	public static function handle_provider_save() {
		self::guard('vachr_appointment_provider_save');
		global $wpdb;
		$t = self::t();
		$p = wp_unslash($_POST); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$id = (int) ($p['id'] ?? 0);
		$patterns = [];
		foreach (array_slice((array) ($p['complexity_patterns'] ?? []), 0, 20) as $pattern) {
			$levels = array_values(array_filter(array_map('sanitize_key', array_filter(array_slice((array) $pattern, 0, 20), 'is_scalar')), static function ($level) { return in_array($level, ['simple', 'medium', 'complex'], true); }));
			if ($levels) $patterns[] = $levels;
		}
		$row = [
			'name' => sanitize_text_field($p['name'] ?? ''),
			'bio' => wp_kses_post($p['bio'] ?? ''),
			'photo_url' => esc_url_raw($p['photo_url'] ?? ''),
			'link_url' => esc_url_raw($p['link_url'] ?? ''),
			'email' => sanitize_email($p['email'] ?? ''),
			'phone' => sanitize_text_field($p['phone'] ?? ''),
			'status' => in_array($p['status'] ?? '', ['inactive', 'archived'], true) ? $p['status'] : 'active',
			'registered_only' => empty($p['registered_only']) ? 0 : 1,
			'complexity_patterns' => wp_json_encode($patterns),
			'mode' => ($p['mode'] ?? '') === 'fixed' ? 'fixed' : 'free',
			'step_minutes' => max(1, min(240, (int) ($p['step_minutes'] ?? 15))),
			'gap_minutes' => max(0, min(480, (int) ($p['gap_minutes'] ?? 0))),
			'min_notice_hours' => max(0, min(720, (int) ($p['min_notice_hours'] ?? 0))),
			'max_advance_days' => max(0, min(730, (int) ($p['max_advance_days'] ?? 90))),
			'closed_dates' => sanitize_textarea_field($p['closed_dates'] ?? ''),
			'require_confirmation' => empty($p['require_confirmation']) ? 0 : 1,
			'overtime_enabled' => empty($p['overtime_enabled']) ? 0 : 1,
			'overtime_slots' => self::sanitize_overtime_slots($p['overtime'] ?? ($p['overtime_slots'] ?? '')),
			'overtime_fees' => wp_json_encode(self::sanitize_overtime_fees($p['overtime_fees'] ?? [])),
			'overtime_mode' => in_array(($p['overtime_mode'] ?? 'standard'), ['standard', 'fill', 'paid_gaps'], true) ? $p['overtime_mode'] : 'standard',
			'overtime_max_gap' => max(0, min(240, (int) ($p['overtime_max_gap'] ?? 30))),
			'payment_methods' => implode(',', array_values(array_intersect(['online', 'bank', 'cash'], array_map('sanitize_key', (array) ($p['payment_methods'] ?? []))))),
			'bank_accounts' => wp_json_encode(Vachr_Appointment_Payment_QR::sanitize_accounts($p['bank_accounts'] ?? [])),
			'online_payment' => wp_json_encode(array_filter(array_map(static function ($key) use ($p) {
				return trim(sanitize_text_field((string) ($p['online_payment'][$key] ?? '')));
			}, array_combine($keys = ['stripe_secret_key', 'stripe_webhook_secret', 'mollie_api_key', 'paypal_client_id', 'paypal_client_secret', 'paypal_sandbox'], $keys)), 'strlen')),
			'i18n' => Vachr_Appointment_Util::i18n_from_input($p['tr'] ?? [], ['name', 'bio']),
		];
		if ($row['name'] === '') $row['name'] = __('Untitled provider', 'vachr-appointments');
		if ($id) {
			$wpdb->update($t['providers'], $row, ['id' => $id]);
		} else {
			$wpdb->insert($t['providers'], $row);
			$id = (int) $wpdb->insert_id;
		}
		if ($id && isset($p['deposit_rules_present'])) {
			$mode = in_array($p['deposit_mode'] ?? '', ['inherit', 'override', 'disabled'], true) ? $p['deposit_mode'] : 'inherit';
			update_option(Vachr_Appointment_Deposit_Rules::PROVIDER_OPTION_PREFIX . $id, ['mode' => $mode, 'rules' => Vachr_Appointment_Deposit_Rules::sanitize($p['deposit_rules'] ?? []), 'hold_minutes' => max(0, min(43200, (int) ($p['deposit_hold_minutes'] ?? 0)))], false);
		}
		self::save_hours($id, $p);
		self::save_offers($id, $p);
		self::redirect(self::EDIT_PAGE, ['provider_id' => $id], 'saved');
	}

	private static function sanitize_overtime_slots($value) {
		$lines = [];
		if (is_array($value)) {
			foreach ($value as $date => $row) {
				if (!is_array($row) || !Vachr_Appointment_Util::valid_date($date)) continue;
				$minutes = [];
				foreach (['before', 'after'] as $side) {
					$hours = is_numeric($row[$side] ?? '') ? (float) $row[$side] : 0;
					$minutes[$side] = (int) round(min(12, max(0, $hours)) * 60);
				}
				if ($minutes['before'] || $minutes['after']) $lines[] = $date . ' +' . $minutes['before'] . ' +' . $minutes['after'];
			}
		} else {
			foreach (preg_split('/\\R/', sanitize_textarea_field((string) $value)) as $line) {
				$line = trim($line);
				if (preg_match('/^(\\d{4}-\\d{2}-\\d{2})\\s+\\+(\\d{1,4})\\s+\\+(\\d{1,4})$/', $line, $m)
					&& Vachr_Appointment_Util::valid_date($m[1])) $lines[] = $m[1] . ' +' . min(720, (int) $m[2]) . ' +' . min(720, (int) $m[3]);
				elseif (preg_match('/^(\\d{4}-\\d{2}-\\d{2})\\s+(\\d{1,2}:\\d{2})\\s*[-–—]\\s*(\\d{1,2}:\\d{2})$/u', $line, $m)
					&& Vachr_Appointment_Util::valid_date($m[1])
					&& Vachr_Appointment_Util::time_input($m[2]) !== null
					&& Vachr_Appointment_Util::time_input($m[3]) !== null
					&& Vachr_Appointment_Util::to_minutes($m[3]) > Vachr_Appointment_Util::to_minutes($m[2])) $lines[] = $m[1] . ' ' . Vachr_Appointment_Util::time_input($m[2]) . '-' . Vachr_Appointment_Util::time_input($m[3]);
			}
		}
		return implode("\n", array_unique($lines));
	}

	private static function sanitize_overtime_fees($value) {
		$fees = [];
		$value = is_array($value) ? $value : [];
		foreach (Vachr_Appointment_Util::available_currencies() as $currency) {
			$amount = Vachr_Appointment_Util::money_input($value[$currency] ?? '');
			if ($amount > 0) $fees[$currency] = $amount;
		}
		return $fees;
	}

	/** Convert stored relative periods and legacy time ranges to the hour values shown in the date list. */
	private static function overtime_values(array $provider) {
		$values = [];
		foreach (preg_split('/\\R/', (string) ($provider['overtime_slots'] ?? '')) as $line) {
			$line = trim($line);
			if (preg_match('/^(\\d{4}-\\d{2}-\\d{2})\\s+\\+(\\d{1,4})\\s+\\+(\\d{1,4})$/', $line, $m)) {
				$values[$m[1]] = ['before' => (int) $m[2] / 60, 'after' => (int) $m[3] / 60];
				continue;
			}
			if (!preg_match('/^(\\d{4}-\\d{2}-\\d{2})\\s+(\\d{1,2}:\\d{2})-(\\d{1,2}:\\d{2})$/', $line, $m)) continue;
			$date = Vachr_Appointment_Util::valid_date($m[1]);
			if (!$date) continue;
			$weekday = (int) $date->format('N');
			$from = Vachr_Appointment_Util::to_minutes($m[2]);
			$to = Vachr_Appointment_Util::to_minutes($m[3]);
			if (($provider['mode'] ?? 'free') === 'fixed') {
				$starts = $provider['starts'][$weekday] ?? [];
				if (!$starts) continue;
				sort($starts);
				$base_from = (int) reset($starts);
				$base_to = (int) end($starts);
			} else {
				$ranges = $provider['ranges'][$weekday] ?? [];
				if (!$ranges) continue;
				$bounds = array_map(static function ($range) { return [(int) $range[0], (int) $range[1]]; }, $ranges);
				$base_from = min(array_column($bounds, 0));
				$base_to = max(array_column($bounds, 1));
			}
			$values[$m[1]] = [
				'before' => max((float) ($values[$m[1]]['before'] ?? 0), round(max(0, $base_from - $from) / 60, 2)),
				'after' => max((float) ($values[$m[1]]['after'] ?? 0), round(max(0, $to - $base_to) / 60, 2)),
			];
		}
		return $values;
	}

	/** Replace the weekly schedule: each submitted row applies to all its ticked weekdays. */
	private static function save_hours($provider_id, array $p) {
		global $wpdb;
		$t = self::t();
		$wpdb->delete($t['hours'], ['provider_id' => (int) $provider_id]);
		foreach (['ranges' => 'range', 'starts' => 'start'] as $key => $kind) {
			foreach (array_values((array) ($p[$key] ?? [])) as $r) {
				if (!is_array($r)) continue;
				$start = Vachr_Appointment_Util::time_input($r['start'] ?? '');
				$end = Vachr_Appointment_Util::time_input($r['end'] ?? '');
				if ($start === null) continue;
				if ($kind === 'range' && ($end === null || $end <= $start)) continue;
				$break_start = $kind === 'range' ? Vachr_Appointment_Util::time_input($r['break_start'] ?? '') : null;
				$break_end = $kind === 'range' ? Vachr_Appointment_Util::time_input($r['break_end'] ?? '') : null;
				if ($break_start === null || $break_end === null || $break_start >= $break_end || $break_start < $start || $break_end > $end) $break_start = $break_end = null;
				foreach (Vachr_Appointment_Util::csv_ints(implode(',', array_map('intval', (array) ($r['days'] ?? []))), 1, 7) as $day) {
					$wpdb->insert($t['hours'], ['provider_id' => (int) $provider_id, 'weekday' => $day, 'kind' => $kind, 'start_time' => $start . ':00', 'end_time' => $kind === 'range' ? $end . ':00' : null, 'break_start' => $break_start === null ? null : $break_start . ':00', 'break_end' => $break_end === null ? null : $break_end . ':00']);
				}
			}
		}
	}

	/** Replace the services the provider performs, including new services created in the wizard. */
	private static function save_offers($provider_id, array $p) {
		global $wpdb;
		$t = self::t();
		$provider_id = (int) $provider_id;
		$wpdb->delete($t['provider_services'], ['provider_id' => $provider_id]);
		$wpdb->delete($t['provider_service_prices'], ['provider_id' => $provider_id]);
		$currencies = Vachr_Appointment_Util::available_currencies();

		$offers = (array) ($p['svc'] ?? []);
		foreach (array_values((array) ($p['new_svc'] ?? [])) as $new) {
			if (!is_array($new)) continue;
			$name = sanitize_text_field($new['name'] ?? '');
			if ($name === '') continue;
			$wpdb->insert($t['services'], ['name' => $name, 'complexity' => Vachr_Appointment_Data::complexity($new['complexity'] ?? 'medium'), 'duration' => max(1, min(1440, (int) ($new['duration'] ?? 60))), 'buffer_after' => max(0, min(480, (int) ($new['buffer'] ?? 0)))]);
			$service_id = (int) $wpdb->insert_id;
			foreach ($currencies as $cur) {
				if (trim((string) ($new['prices'][$cur] ?? '')) === '') continue;
				$wpdb->insert($t['service_prices'], ['service_id' => $service_id, 'currency' => $cur, 'price' => Vachr_Appointment_Util::money_input($new['prices'][$cur])]);
			}
			$offers[$service_id] = ['enabled' => 1];
		}

		foreach ($offers as $service_id => $o) {
			if (!is_array($o) || empty($o['enabled'])) continue;
			$service_id = (int) $service_id;
			if (!$service_id) continue;
			$from = Vachr_Appointment_Util::time_input($o['time_from'] ?? '');
			$to = Vachr_Appointment_Util::time_input($o['time_to'] ?? '');
			if ($from !== null && $to !== null && $to <= $from) $from = $to = null;
			$days = Vachr_Appointment_Util::csv_ints(implode(',', array_map('intval', (array) ($o['weekdays'] ?? []))), 1, 7);
			$wpdb->insert($t['provider_services'], [
				'provider_id' => $provider_id,
				'service_id' => $service_id,
				'duration' => trim((string) ($o['duration'] ?? '')) === '' ? null : max(1, min(1440, (int) $o['duration'])),
				'time_from' => $from === null ? null : $from . ':00',
				'time_to' => $to === null ? null : $to . ':00',
				'weekdays' => ($days && count($days) < 7) ? implode(',', $days) : null,
			]);
			foreach ($currencies as $cur) {
				if (trim((string) ($o['prices'][$cur] ?? '')) === '') continue;
				$wpdb->insert($t['provider_service_prices'], ['provider_id' => $provider_id, 'service_id' => $service_id, 'currency' => $cur, 'price' => Vachr_Appointment_Util::money_input($o['prices'][$cur])]);
			}
		}
	}

	public static function handle_provider_status() {
		$id = absint(wp_unslash($_GET['provider_id'] ?? 0)); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		self::guard('vachr_appointment_provider_status_' . $id);
		$activate = !empty($_GET['activate']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$view = sanitize_key(wp_unslash($_GET['status'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		global $wpdb;
		$t = self::t();
		$wpdb->update($t['providers'], ['status' => $activate ? 'active' : 'inactive'], ['id' => $id, 'status' => $activate ? 'inactive' : 'active']);
		self::redirect(self::PROVIDERS_PAGE, in_array($view, ['active', 'inactive'], true) ? ['status' => $view] : [], $activate ? 'provider_activated' : 'provider_deactivated');
	}

	public static function handle_provider_archive() {
		$id = absint(wp_unslash($_GET['provider_id'] ?? 0)); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		self::guard('vachr_appointment_provider_archive_' . $id);
		$archive = !empty($_GET['archive']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		global $wpdb;
		$t = self::t();
		// Archived providers keep their reservations but are hidden from booking forms.
		$wpdb->update($t['providers'], ['status' => $archive ? 'archived' : 'inactive'], ['id' => $id]);
		self::redirect(self::PROVIDERS_PAGE, $archive ? [] : ['status' => 'archived'], $archive ? 'provider_archived' : 'provider_restored');
	}

	public static function handle_service_save() {
		self::guard('vachr_appointment_service_save');
		global $wpdb;
		$t = self::t();
		$p = wp_unslash($_POST); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$id = (int) ($p['id'] ?? 0);
		$from = Vachr_Appointment_Util::time_input($p['time_from'] ?? '');
		$to = Vachr_Appointment_Util::time_input($p['time_to'] ?? '');
		if ($from === null || $to === null || $to <= $from) $from = $to = null;
		$row = [
			'name' => sanitize_text_field($p['name'] ?? ''),
			'description' => wp_kses_post($p['description'] ?? ''),
			'complexity' => Vachr_Appointment_Data::complexity($p['complexity'] ?? 'medium'),
			'duration' => max(1, min(1440, (int) ($p['duration'] ?? 60))),
			'buffer_after' => max(0, min(480, (int) ($p['buffer_after'] ?? 0))),
			'time_from' => $from === null ? null : $from . ':00',
			'time_to' => $to === null ? null : $to . ':00',
			'status' => ($p['status'] ?? '') === 'inactive' ? 'inactive' : 'active',
			'registered_only' => empty($p['registered_only']) ? 0 : 1,
			'waitlist_enabled' => empty($p['waitlist_enabled']) ? 0 : 1,
			'custom_field_keys' => wp_json_encode(array_values(array_intersect(array_column(Vachr_Appointment_Settings::booking_custom_fields(), 'key'), array_map('sanitize_key', (array) ($p['custom_field_keys'] ?? []))))),
			'i18n' => Vachr_Appointment_Util::i18n_from_input($p['tr'] ?? [], ['name', 'description']),
		];
		if ($row['name'] === '') $row['name'] = __('Untitled service', 'vachr-appointments');
		if ($id) {
			$wpdb->update($t['services'], $row, ['id' => $id]);
		} else {
			$wpdb->insert($t['services'], $row);
			$id = (int) $wpdb->insert_id;
		}
		$wpdb->delete($t['service_prices'], ['service_id' => $id]);
		foreach (Vachr_Appointment_Util::available_currencies() as $cur) {
			if (trim((string) ($p['price'][$cur] ?? '')) === '') continue;
			$wpdb->insert($t['service_prices'], ['service_id' => $id, 'currency' => $cur, 'price' => Vachr_Appointment_Util::money_input($p['price'][$cur])]);
		}
		self::redirect(self::SERVICES_PAGE, [], 'saved');
	}

	public static function handle_service_delete() {
		$id = absint(wp_unslash($_GET['service_id'] ?? 0)); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		self::guard('vachr_appointment_service_delete_' . $id);
		global $wpdb;
		$t = self::t();
		if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t['reservations']} WHERE service_id = %d", $id)) > 0) {
			$wpdb->update($t['services'], ['status' => 'inactive'], ['id' => $id]);
			self::redirect(self::SERVICES_PAGE, [], 'deactivated');
		}
		foreach (['provider_services', 'provider_service_prices', 'service_prices'] as $table) $wpdb->delete($t[$table], ['service_id' => $id]);
		$wpdb->delete($t['services'], ['id' => $id]);
		self::redirect(self::SERVICES_PAGE, [], 'deleted');
	}

	public static function handle_booking_status() {
		$id = absint(wp_unslash($_GET['booking_id'] ?? 0)); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		self::guard('vachr_appointment_booking_status_' . $id);
		global $wpdb;
		$t = self::t();
		$status = sanitize_key(wp_unslash($_GET['status'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$booking = self::booking_row($id);
		$was_occupying = $booking && $booking['status'] !== 'cancelled';
		if ($status === 'delete') {
			if ($booking && ((float) ($booking['amount_paid'] ?? 0) > 0 || (float) ($booking['deposit_amount'] ?? 0) > 0)) self::redirect(self::BOOKINGS_PAGE, [], 'edit_error');
			$wpdb->delete($t['reservations'], ['id' => $id]);
			if ($was_occupying) Vachr_Appointment_Waitlist::reservation_freed($booking);
			if ($was_occupying) Vachr_Appointment_Webhooks::fire('booking_cancelled', ['status' => 'cancelled'] + $booking);
		} elseif ($status === 'paid') {
			if ($booking && (float) ($booking['deposit_amount'] ?? 0) > 0) {
				$result = Vachr_Appointment_Deposit_Payments::settle($id, 1, $booking['currency'], 'manual:' . $id, true);
				if (!in_array($result, ['recorded', 'duplicate'], true)) self::redirect(self::BOOKINGS_PAGE, [], 'edit_error');
				self::redirect(self::BOOKINGS_PAGE, [], 'updated');
			}
			$wpdb->update($t['reservations'], ['status' => 'confirmed', 'payment_status' => 'paid', 'paid_at' => current_time('mysql')], ['id' => $id]);
			if ($booking && $booking['payment_status'] !== 'paid') Vachr_Appointment_Webhooks::fire('booking_paid', $id);
			if ($booking && $booking['status'] !== 'confirmed') Vachr_Appointment_Webhooks::fire('booking_confirmed', $id);
		} elseif (in_array($status, ['pending', 'awaiting_provider', 'confirmed', 'cancelled'], true)) {
			if ($booking && (float) ($booking['deposit_amount'] ?? 0) > 0 && $status === 'cancelled') {
				$lock = 'vachr_appointment_' . (int) $booking['provider_id'];
				if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) self::redirect(self::BOOKINGS_PAGE, [], 'edit_error');
				try {
					$booking = self::booking_row($id);
					$changed = $booking && $booking['status'] !== 'cancelled' ? $wpdb->update($t['reservations'], ['status' => 'cancelled', 'approval_token_hash' => null, 'cancelled_at' => current_time('mysql'), 'cancel_fee' => 0], ['id' => $id, 'status' => $booking['status']]) : false;
				} finally {
					$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
				}
				if ($changed) { Vachr_Appointment_Waitlist::reservation_freed($booking); Vachr_Appointment_Webhooks::fire('booking_cancelled', $id); }
				self::redirect(self::BOOKINGS_PAGE, [], 'updated');
			}
			if ($booking && (float) ($booking['deposit_amount'] ?? 0) > 0 && $status !== $booking['status'] && !($booking['status'] === 'awaiting_provider' && $status === 'confirmed')) self::redirect(self::BOOKINGS_PAGE, [], 'edit_error');
			if ($booking && $booking['status'] !== 'awaiting_provider' && $status === 'confirmed' && (float) ($booking['deposit_amount'] ?? 0) > (float) ($booking['amount_paid'] ?? 0)) self::redirect(self::BOOKINGS_PAGE, [], 'edit_error');
			if ($booking && $booking['status'] === 'awaiting_provider' && $status === 'confirmed') {
				Vachr_Appointment_Booking::approve_from_admin($id);
			} else {
				$wpdb->update($t['reservations'], ['status' => $status, 'approval_token_hash' => null], ['id' => $id]);
				if ($status === 'cancelled' && $was_occupying) Vachr_Appointment_Waitlist::reservation_freed($booking);
				if ($booking && $status !== $booking['status']) Vachr_Appointment_Webhooks::fire($status === 'cancelled' ? 'booking_cancelled' : ($status === 'confirmed' ? 'booking_confirmed' : 'booking_updated'), $id);
			}
		}
		self::redirect(self::BOOKINGS_PAGE, [], 'updated');
	}

	// These admin-post handlers use self::guard() to enforce manage_options and verify the action-specific nonce.
	// The nonce sniff does not follow that shared helper, so suppress only within these verified handlers.
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	public static function handle_booking_edit() {
		$id = absint($_POST['booking_id'] ?? 0);
		self::guard('vachr_appointment_booking_edit_' . $id);
		$booking = self::booking_row($id);
		if (!$booking) self::redirect(self::BOOKINGS_PAGE, [], 'updated');
		$provider_id = absint($_POST['provider_id'] ?? 0);
		if ((float) ($booking['deposit_amount'] ?? 0) > 0 && $provider_id !== (int) $booking['provider_id']) self::redirect(self::BOOKINGS_PAGE, [], 'edit_error');
		$date = sanitize_text_field(wp_unslash($_POST['appt_date'] ?? ''));
		$start = sanitize_text_field(wp_unslash($_POST['start_time'] ?? ''));
		$name = mb_substr(sanitize_text_field(wp_unslash($_POST['customer_name'] ?? '')), 0, 190);
		$lastname = mb_substr(sanitize_text_field(wp_unslash($_POST['customer_lastname'] ?? '')), 0, 190);
		$email = sanitize_email(wp_unslash($_POST['customer_email'] ?? ''));
		$phone = sanitize_text_field(wp_unslash($_POST['customer_phone'] ?? ''));
		$phone = Vachr_Appointment_Countries::normalize_phone($phone);
		$admin_note = mb_substr(sanitize_textarea_field(wp_unslash($_POST['admin_note'] ?? '')), 0, 4000);
		$link_customer = Vachr_Appointment_Customers::get(absint($_POST['link_customer_id'] ?? 0));
		if ($link_customer) {
			$name = $link_customer['first_name'];
			$lastname = $link_customer['last_name'];
			$email = $link_customer['email'];
			$phone = $link_customer['phone'];
		}
		if ($phone === null || ($link_customer && Vachr_Appointment_Countries::normalize_phone($phone) === null)) self::redirect(self::BOOKINGS_PAGE, [], 'edit_error');
		// A reservation made by phone may be only a name; an email is required once it belongs to a customer.
		$contactless = !$link_customer && $email === '' && empty($booking['customer_id']);
		$custom_fields_post = wp_unslash($_POST['custom_fields'] ?? '[]');
		$custom_fields_input = json_decode(is_string($custom_fields_post) ? $custom_fields_post : '[]', true);
		$custom_fields = [];
		if (is_array($custom_fields_input)) {
			foreach (array_slice($custom_fields_input, 0, 30) as $field) {
				if (!is_array($field)) continue;
				$field_name_input = $field['name'] ?? '';
				$field_value_input = $field['value'] ?? '';
				$field_name = mb_substr(sanitize_text_field(is_scalar($field_name_input) ? (string) $field_name_input : ''), 0, 100);
				$field_value = mb_substr(sanitize_textarea_field(is_scalar($field_value_input) ? (string) $field_value_input : ''), 0, 2000);
				if ($field_name !== '') {
					$saved_field = ['name' => $field_name, 'value' => $field_value];
					$field_key = sanitize_key($field['key'] ?? '');
					$field_type = sanitize_key($field['type'] ?? '');
					if ($field_key !== '') $saved_field['key'] = $field_key;
					if (in_array($field_type, ['text', 'textarea', 'number', 'select', 'checkbox', 'date'], true)) $saved_field['type'] = $field_type;
					$custom_fields[] = $saved_field;
				}
			}
		}
		$custom_fields_json = wp_json_encode($custom_fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if (!$provider_id || !Vachr_Appointment_Util::valid_date($date) || !preg_match('/^\d{2}:\d{2}$/', $start) || $name === '' || (!$contactless && !is_email($email))) {
			self::redirect(self::BOOKINGS_PAGE, [], 'edit_error');
		}
		$offers = Vachr_Appointment_Data::offers_for_service((int) $booking['service_id'], $provider_id);
		$selected = null;
		foreach ($offers as [$provider, $offer]) {
			if ((int) $provider['id'] === $provider_id) { $selected = [$provider, $offer]; break; }
		}
		if (!$selected) self::redirect(self::BOOKINGS_PAGE, [], 'edit_error');
		[$provider, $offer] = $selected;
		global $wpdb;
		$t = self::t();
		$lock = 'vachr_appointment_' . $provider_id;
		if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) self::redirect(self::BOOKINGS_PAGE, [], 'edit_error');
		$updated = false;
		try {
			$current = self::booking_row($id);
			if (!$current || $current['status'] !== $booking['status'] || (int) $current['provider_id'] !== (int) $booking['provider_id']) self::redirect(self::BOOKINGS_PAGE, [], 'edit_error');
			$booking = $current;
			$busy = Vachr_Appointment_Engine::busy($provider_id, $date, $date, $id, false)[$date] ?? [];
			$minute = Vachr_Appointment_Util::to_minutes($start);
			$same_slot = (int) $booking['provider_id'] === $provider_id && $booking['appt_date'] === $date && substr($booking['start_time'], 0, 5) === $start;
			if ($same_slot || in_array($minute, Vachr_Appointment_Engine::day_starts($provider, $offer, $date, $busy), true)) {
				$customer_id = $link_customer ? (int) $link_customer['id'] : ($contactless ? 0 : Vachr_Appointment_Customers::find_or_create($name, $lastname, $email, $phone));
				$deadline = $booking['deposit_expires_at'];
				if ((float) ($booking['deposit_amount'] ?? 0) > 0 && $booking['status'] === 'pending' && !empty($deadline)) {
					$new_start = new DateTimeImmutable($date . ' ' . Vachr_Appointment_Util::minutes_to_time($minute), wp_timezone());
					$deadline = gmdate('Y-m-d H:i:s', min(strtotime($deadline . ' UTC'), $new_start->getTimestamp()));
				}
				$updated = ($customer_id || $contactless) ? $wpdb->update($t['reservations'], [
					'customer_id' => $customer_id ?: null,
					'provider_id' => $provider_id,
					'appt_date' => $date,
					'start_time' => Vachr_Appointment_Util::minutes_to_time($minute),
					'end_time' => $same_slot ? $booking['end_time'] : Vachr_Appointment_Util::minutes_to_time($minute + (int) $offer['duration']),
					'buffer_minutes' => $same_slot ? (int) $booking['buffer_minutes'] : (int) $offer['buffer'] + (int) $provider['gap_minutes'],
					'is_overtime' => $same_slot ? (int) $booking['is_overtime'] : (Vachr_Appointment_Engine::is_overtime_start($provider, $date, $minute, (int) $offer['duration']) ? 1 : 0),
					'customer_name' => $name,
					'customer_lastname' => $lastname,
					'customer_email' => $email,
					'customer_phone' => $phone,
					'admin_note' => $admin_note,
					'custom_fields' => $custom_fields_json,
					'deposit_expires_at' => $deadline,
				], ['id' => $id]) : false;
				if ($updated !== false && $customer_id) Vachr_Appointment_Customers::link_provider($customer_id, $provider_id);
			}
		} finally {
			$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
		if ($updated && !$same_slot && $booking['status'] !== 'cancelled') Vachr_Appointment_Waitlist::reservation_freed($booking);
		self::redirect(self::BOOKINGS_PAGE, [], $updated === false ? 'edit_error' : 'updated');
	}

	public static function handle_customer_save() {
		$id = absint($_POST['customer_id'] ?? 0);
		self::guard('vachr_appointment_customer_save_' . $id);
		global $wpdb;
		$t = self::t();
		$p = wp_unslash($_POST); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$first_name = mb_substr(sanitize_text_field($p['first_name'] ?? ''), 0, 190);
		$last_name = mb_substr(sanitize_text_field($p['last_name'] ?? ''), 0, 190);
		$email = strtolower(trim(sanitize_email($p['email'] ?? '')));
		$phone = sanitize_text_field($p['phone'] ?? '');
		$phone = Vachr_Appointment_Countries::normalize_phone($phone);
		$external_id = mb_substr(sanitize_text_field($p['external_id'] ?? ''), 0, 190);
		$cooperation = sanitize_key($p['cooperation'] ?? '');
		$reliability = sanitize_key($p['reliability'] ?? '');
		$country = Vachr_Appointment_Countries::sanitize($p['country'] ?? '');
		$street = mb_substr(sanitize_text_field($p['street'] ?? ''), 0, 190);
		$customer_language = Vachr_Appointment_Util::lang_code($p['language'] ?? '');
		$additional_info = mb_substr(sanitize_textarea_field($p['additional_info'] ?? ''), 0, 4000);
		$urgent_patient = empty($p['urgent_patient']) ? 0 : 1;
		$customer = $id ? $wpdb->get_row($wpdb->prepare("SELECT id, archived_at FROM {$t['customers']} WHERE id = %d", $id), ARRAY_A) : null;
		$args = ['customer_id' => $id];
		if ($customer && !empty($customer['archived_at'])) $args['show_archived'] = 1;
		if (!$customer || $first_name === '' || $last_name === '' || !is_email($email) || $phone === null || !in_array($cooperation, ['', 'difficult', 'normal', 'excellent'], true) || !in_array($reliability, ['', 'unreliable', 'normal', 'reliable'], true)) self::redirect(self::CUSTOMERS_PAGE, $args + ['notice' => 'customer_save_error']);

		$windows = [];
		foreach (array_slice((array) ($p['contact_windows'] ?? []), 0, 100) as $window) {
			if (!is_array($window)) continue;
			$weekday = absint($window['weekday'] ?? 0);
			$start = Vachr_Appointment_Util::time_input($window['start'] ?? '');
			$end = Vachr_Appointment_Util::time_input($window['end'] ?? '');
			if (!$weekday && !$start && !$end) continue;
			if ($weekday < 1 || $weekday > 7 || $start === null || $end === null || $end <= $start) self::redirect(self::CUSTOMERS_PAGE, $args + ['notice' => 'customer_save_error']);
			$windows[$weekday . ':' . $start . ':' . $end] = ['weekday' => $weekday, 'start_time' => $start . ':00', 'end_time' => $end . ':00'];
		}

		$preferred = [];
		foreach (array_slice((array) ($p['preferred'] ?? []), 0, 100) as $row) {
			if (!is_array($row) || !empty($row['remove'])) continue;
			$provider_id = absint($row['provider_id'] ?? 0);
			if ($provider_id && !isset($preferred[$provider_id])) $preferred[$provider_id] = [absint($row['order'] ?? 0) ?: 9999, count($preferred)];
		}
		uasort($preferred, static function ($a, $b) { return $a <=> $b; });
		$known_providers = Vachr_Appointment_Data::providers(false);

		$wpdb->query('START TRANSACTION');
		$saved = $wpdb->update($t['customers'], [
			'first_name' => $first_name,
			'last_name' => $last_name,
			'email' => $email,
			'phone' => $phone,
			'external_id' => $external_id,
			'cooperation' => $cooperation,
			'reliability' => $reliability,
			'country' => $country,
			'street' => $street,
			'language' => $customer_language,
			'additional_info' => $additional_info,
			'urgent_patient' => $urgent_patient,
		], ['id' => $id]);
		$windows_deleted = $wpdb->delete($t['customer_contact_windows'], ['customer_id' => $id]);
		$providers_deleted = $wpdb->delete($t['customer_providers'], ['customer_id' => $id]);
		if ($saved === false || $windows_deleted === false || $providers_deleted === false) {
			$wpdb->query('ROLLBACK');
			self::redirect(self::CUSTOMERS_PAGE, $args + ['notice' => 'customer_save_error']);
		}
		foreach ($windows as $window) {
			if ($wpdb->insert($t['customer_contact_windows'], ['customer_id' => $id] + $window) === false) {
				$wpdb->query('ROLLBACK');
				self::redirect(self::CUSTOMERS_PAGE, $args + ['notice' => 'customer_save_error']);
			}
		}
		$priority = 0;
		foreach (array_keys($preferred) as $provider_id) {
			if (!isset($known_providers[$provider_id])) continue;
			if ($wpdb->insert($t['customer_providers'], ['customer_id' => $id, 'provider_id' => $provider_id, 'priority' => $priority++]) === false) {
				$wpdb->query('ROLLBACK');
				self::redirect(self::CUSTOMERS_PAGE, $args + ['notice' => 'customer_save_error']);
			}
		}
		$wpdb->query('COMMIT');
		self::redirect(self::CUSTOMERS_PAGE, $args + ['notice' => 'customer_saved']);
	}

	public static function handle_customer_archive() {
		$id = absint($_POST['customer_id'] ?? 0);
		self::guard('vachr_appointment_customer_archive_' . $id);
		$archived = !empty($_POST['archived']);
		global $wpdb;
		$t = self::t();
		$updated = $wpdb->update($t['customers'], ['archived_at' => $archived ? current_time('mysql') : null], ['id' => $id]);
		self::redirect(self::CUSTOMERS_PAGE, [
			'customer_id' => $id,
			'show_archived' => $archived ? 1 : 0,
			'notice' => $updated === false ? 'customer_save_error' : ($archived ? 'customer_archived' : 'customer_restored'),
		]);
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	private static function booking_row($id) {
		global $wpdb;
		$t = self::t();
		return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['reservations']} WHERE id = %d", (int) $id), ARRAY_A) ?: null;
	}

	/* ------------------------------------------------------------------
	 * Providers list
	 * ---------------------------------------------------------------- */

	public static function page_providers() {
		if (!current_user_can('manage_options')) return;
		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__('Providers', 'vachr-appointments') . '</h1> <a class="page-title-action" href="' . esc_url(self::url(self::EDIT_PAGE)) . '">' . esc_html__('Add provider', 'vachr-appointments') . '</a> <a class="page-title-action" href="' . esc_url(self::url(Vachr_Appointment_Page_Wizard::PAGE)) . '">' . esc_html__('Create booking page', 'vachr-appointments') . '</a><hr class="wp-header-end" />';
		self::notice();
		$search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$view = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if (!in_array($view, ['active', 'inactive', 'archived'], true)) $view = '';
		$all_providers = Vachr_Appointment_Data::providers(false);
		if (!$all_providers) {
			echo '<p>' . esc_html__('No providers yet. A provider is a person with their own calendar, for example a hairdresser or a masseur.', 'vachr-appointments') . '</p></div>';
			return;
		}
		$counts = ['' => 0, 'active' => 0, 'inactive' => 0, 'archived' => 0];
		$providers = [];
		foreach ($all_providers as $p) {
			if ($p['status'] !== 'archived') $counts['']++;
			if (isset($counts[$p['status']])) $counts[$p['status']]++;
			if ($view === '' ? $p['status'] === 'archived' : $p['status'] !== $view) continue;
			if ($search !== '' && stripos($p['name'], $search) === false) continue;
			$providers[] = $p;
		}
		$tabs = ['' => __('All', 'vachr-appointments'), 'active' => __('Active', 'vachr-appointments'), 'inactive' => __('Inactive', 'vachr-appointments'), 'archived' => __('Archived', 'vachr-appointments')];
		$links = [];
		foreach ($tabs as $key => $label) {
			if ($key !== '' && $key !== 'active' && $key !== $view && !$counts[$key]) continue; // Inactive and archived are hidden while empty.
			$links[] = '<li><a href="' . esc_url(self::url(self::PROVIDERS_PAGE, array_filter(['status' => $key, 's' => $search]))) . '"' . ($key === $view ? ' class="current" aria-current="page"' : '') . '>' . esc_html($label) . ' <span class="count">(' . (int) $counts[$key] . ')</span></a>';
		}
		echo '<ul class="subsubsub">' . implode(' | </li>', $links) . '</li></ul>';
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr(self::PROVIDERS_PAGE) . '" />' . ($view !== '' ? '<input type="hidden" name="status" value="' . esc_attr($view) . '" />' : '') . '<p class="search-box"><input type="search" name="s" placeholder="' . esc_attr__('Provider name', 'vachr-appointments') . '" value="' . esc_attr($search) . '" /> <button class="button">' . esc_html__('Search providers', 'vachr-appointments') . '</button></p></form><div class="clear"></div>';
		if (!$providers) {
			echo '<p>' . esc_html__('No providers found.', 'vachr-appointments') . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>ID</th><th>' . esc_html__('Name', 'vachr-appointments') . '</th><th>' . esc_html__('Calendar', 'vachr-appointments') . '</th><th>' . esc_html__('Services', 'vachr-appointments') . '</th><th>' . esc_html__('Status', 'vachr-appointments') . '</th><th>' . esc_html__('Shortcode', 'vachr-appointments') . '</th><th></th></tr></thead><tbody>';
		foreach ($providers as $p) {
			$archived = $p['status'] === 'archived';
			$archive_url = wp_nonce_url(admin_url('admin-post.php?action=vachr_appointment_provider_archive&provider_id=' . (int) $p['id'] . ($archived ? '' : '&archive=1')), 'vachr_appointment_provider_archive_' . (int) $p['id']);
			$calendar = $p['mode'] === 'fixed'
				? __('Fixed start times', 'vachr-appointments')
				/* translators: %d: step in minutes */
				: sprintf(__('Free choice, every %d min', 'vachr-appointments'), $p['step_minutes']);
			echo '<tr><td>' . (int) $p['id'] . '</td>';
			echo '<td><strong><a href="' . esc_url(self::url(self::EDIT_PAGE, ['provider_id' => $p['id']])) . '">' . esc_html($p['name']) . '</a></strong></td>';
			echo '<td>' . esc_html($calendar . ($p['gap_minutes'] ? ' · ' . sprintf(/* translators: %d: minutes */ __('pause %d min', 'vachr-appointments'), $p['gap_minutes']) : '')) . '</td>';
			echo '<td>' . (int) count($p['offers']) . '</td>';
			echo '<td>' . esc_html($p['status'] === 'active' ? __('Active', 'vachr-appointments') : ($archived ? __('Archived', 'vachr-appointments') : __('Inactive', 'vachr-appointments'))) . '</td>';
			echo '<td><code>[vachr_appointment_form provider="' . (int) $p['id'] . '"]</code></td>';
			$edit_url = self::url(self::EDIT_PAGE, ['provider_id' => $p['id']]);
			$menu = '<a href="' . esc_url($edit_url) . '">' . esc_html__('Edit', 'vachr-appointments') . '</a>';
			if (!$archived) {
				$to_active = $p['status'] !== 'active';
				$status_url = wp_nonce_url(admin_url('admin-post.php?action=vachr_appointment_provider_status&provider_id=' . (int) $p['id'] . ($to_active ? '&activate=1' : '') . ($view !== '' ? '&status=' . $view : '')), 'vachr_appointment_provider_status_' . (int) $p['id']);
				$menu .= '<a href="' . esc_url($status_url) . '">' . esc_html($to_active ? __('Set active', 'vachr-appointments') : __('Set inactive', 'vachr-appointments')) . '</a>';
			}
			$menu .= '<a class="submitdelete" href="' . esc_url($archive_url) . '" onclick="return confirm(' . esc_attr(wp_json_encode($archived ? __('Restore this provider?', 'vachr-appointments') : __('Archive this provider?', 'vachr-appointments'))) . ');">' . esc_html($archived ? __('Restore', 'vachr-appointments') : __('Archive', 'vachr-appointments')) . '</a>';
			echo '<td class="vap-row-actions"><a href="' . esc_url(self::url(self::BOOKINGS_PAGE, ['provider_id' => $p['id']])) . '">' . esc_html__('Reservations', 'vachr-appointments') . '</a> <details class="vap-row-menu"><summary title="' . esc_attr__('More actions', 'vachr-appointments') . '" aria-label="' . esc_attr__('More actions', 'vachr-appointments') . '"><span class="dashicons dashicons-ellipsis" aria-hidden="true"></span></summary><div class="vap-row-menu__list">' . $menu . '</div></details></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</tbody></table><p class="description">' . esc_html__('Use [vachr_appointment_form] without attributes to offer all providers and services in one form.', 'vachr-appointments') . '</p></div>';
	}

	/* ------------------------------------------------------------------
	 * Provider wizard
	 * ---------------------------------------------------------------- */

	/** Group weekly hours by identical time so a row can cover several weekdays. $by_day: weekday => [[start, end]] or [start]. */
	private static function hour_groups(array $by_day, $ranges) {
		$groups = [];
		foreach ($by_day as $day => $items) {
			foreach ($items as $item) {
				$start = $ranges ? $item[0] : $item;
				$end = $ranges ? $item[1] : null;
				$break_start = $ranges ? ($item[2] ?? null) : null;
				$break_end = $ranges ? ($item[3] ?? null) : null;
				$key = $start . '-' . $end . '-' . $break_start . '-' . $break_end;
				$groups[$key]['start'] = $start;
				$groups[$key]['end'] = $end;
				$groups[$key]['break_start'] = $break_start;
				$groups[$key]['break_end'] = $break_end;
				$groups[$key]['days'][] = (int) $day;
			}
		}
		uasort($groups, static function ($a, $b) { return $a['start'] <=> $b['start']; });
		return array_values($groups);
	}

	/** One working range ($kind "ranges") or fixed start ($kind "starts") with the weekdays it applies to. */
	private static function render_hours_row($kind, $idx, array $def) {
		$ranges = $kind === 'ranges';
		$n = $kind . '[' . $idx . ']';
		$time = static function ($minutes) { return $minutes === null ? '' : Vachr_Appointment_Util::minutes_to_time((int) $minutes, false); };
		echo '<div class="vstrb-event-row" data-vachr-appointment-row="' . esc_attr($kind) . '"><div class="vstrb-event-row__main">';
		echo '<div class="vachr-appointment-days">';
		foreach (self::weekday_labels() as $day => $label) {
			echo '<label><span>' . esc_html($label) . '</span><input type="checkbox" name="' . esc_attr($n) . '[days][]" value="' . (int) $day . '"' . checked(in_array($day, $def['days'] ?? [], true), true, false) . ' /></label>';
		}
		echo '</div>';
		echo '<label><span>' . esc_html($ranges ? __('From', 'vachr-appointments') : __('Starts at', 'vachr-appointments')) . '</span><input type="time" name="' . esc_attr($n) . '[start]" value="' . esc_attr($time($def['start'] ?? null)) . '" data-vachr-appointment-start /></label>';
		if ($ranges) echo '<label><span>' . esc_html__('Until', 'vachr-appointments') . '</span><input type="time" name="' . esc_attr($n) . '[end]" value="' . esc_attr($time($def['end'] ?? null)) . '" data-vachr-appointment-end /></label>';
		if ($ranges) {
			echo '<label><span>' . esc_html__('Break from', 'vachr-appointments') . '</span><input type="time" name="' . esc_attr($n) . '[break_start]" value="' . esc_attr($time($def['break_start'] ?? null)) . '" /></label>';
			echo '<label><span>' . esc_html__('Break until', 'vachr-appointments') . '</span><input type="time" name="' . esc_attr($n) . '[break_end]" value="' . esc_attr($time($def['break_end'] ?? null)) . '" /></label>';
		}
		echo '<button type="button" class="button-link vstrb-event-row__remove" data-vachr-appointment-remove aria-label="' . esc_attr__('Remove', 'vachr-appointments') . '">&times;</button>';
		echo '</div></div>';
	}

	private static function render_hours_list($kind, array $groups, $add_label) {
		echo '<div class="vstrb-event-rows" data-vachr-appointment-rows="' . esc_attr($kind) . '" data-next-index="' . (int) count($groups) . '">';
		foreach ($groups as $i => $group) self::render_hours_row($kind, $i, $group);
		echo '</div><template data-vachr-appointment-template="' . esc_attr($kind) . '">';
		self::render_hours_row($kind, '__IDX__', ['days' => [1, 2, 3, 4, 5]]);
		echo '</template><p><button type="button" class="button" data-vachr-appointment-add="' . esc_attr($kind) . '"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> ' . esc_html($add_label) . '</button></p>';
	}

	private static function render_complexity_step($index, $value, array $labels) {
		echo '<span data-vap-pattern-step style="display:inline-flex;align-items:center;margin:4px 8px 4px 0"><select name="complexity_patterns[' . esc_attr($index) . '][]" aria-label="' . esc_attr__('Service complexity', 'vachr-appointments') . '">';
		foreach ($labels as $key => $label) echo '<option value="' . esc_attr($key) . '"' . selected($value, $key, false) . '>' . esc_html($label) . '</option>';
		echo '</select> <button type="button" class="button" data-vap-pattern-remove-step aria-label="' . esc_attr__('Remove step', 'vachr-appointments') . '">×</button></span>';
	}

	private static function render_complexity_pattern($index, array $pattern, array $labels) {
		echo '<div data-vap-pattern data-index="' . esc_attr($index) . '" style="margin:8px 0"><span data-vap-pattern-steps>';
		foreach ($pattern as $level) self::render_complexity_step($index, $level, $labels);
		echo '</span><button type="button" class="button" data-vap-pattern-add-step>' . esc_html__('Add step', 'vachr-appointments') . '</button> <button type="button" class="button" data-vap-pattern-remove>' . esc_html__('Remove pattern', 'vachr-appointments') . '</button></div>';
	}

	public static function page_edit() {
		if (!current_user_can('manage_options')) return;
		$id = isset($_GET['provider_id']) ? (int) $_GET['provider_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$p = $id ? Vachr_Appointment_Data::get_provider($id) : null;
		$p = $p ?: [
			'id' => 0, 'name' => '', 'bio' => '', 'photo_url' => '', 'link_url' => '', 'email' => '', 'phone' => '', 'status' => 'active', 'mode' => 'free', 'step_minutes' => 15, 'gap_minutes' => 0,
			'min_notice_hours' => 2, 'max_advance_days' => 90, 'closed_dates' => '', 'require_confirmation' => 0, 'overtime_enabled' => 0, 'overtime_slots' => '', 'overtime_fees' => [], 'overtime_mode' => 'standard', 'overtime_max_gap' => 30, 'payment_methods' => 'online,bank,cash', 'bank_accounts' => [], 'online_payment' => [], 'i18n' => [],
			'ranges' => [1 => [[540, 1020]], 2 => [[540, 1020]], 3 => [[540, 1020]], 4 => [[540, 1020]], 5 => [[540, 1020]]], 'starts' => [], 'offers' => [],
		];
		$currencies = Vachr_Appointment_Util::available_currencies();
		$services = Vachr_Appointment_Data::services(true);
		$overtime_values = self::overtime_values($p);
		$days_to_show = (int) $p['max_advance_days'] > 0 ? (int) $p['max_advance_days'] : 365;
		$days_to_show = max(1, min(730, $days_to_show));
		$first_overtime_day = current_datetime()->setTime(0, 0);
		$overtime_dates = [];
		for ($offset = 0; $offset <= $days_to_show; $offset++) {
			$day = $first_overtime_day->modify('+' . $offset . ' days');
			$overtime_dates[$day->format('Y-m-d')] = $day;
		}
		foreach (array_keys($overtime_values) as $date) {
			$day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());
			if ($day && $day >= $first_overtime_day) $overtime_dates[$date] = $day;
		}
		ksort($overtime_dates);
		$num = static function ($name, $value, $min = 0) {
			return '<input type="number" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" min="' . esc_attr($min) . '" step="1" class="small-text" />';
		};

		$steps = [
			['basics', __('Basic information', 'vachr-appointments'), __('Name the provider, add a short description and translations.', 'vachr-appointments')],
			['calendar', __('Calendar rules', 'vachr-appointments'), __('Choose how customers pick a time and set the pause between reservations.', 'vachr-appointments')],
			['hours', __('Working hours', 'vachr-appointments'), __('Set the weekly working hours or fixed start times, and days off.', 'vachr-appointments')],
			['services', __('Services', 'vachr-appointments'), __('Choose which services this provider performs, how long they take and when during the day.', 'vachr-appointments')],
			['payment', __('Payment', 'vachr-appointments'), __('Choose how customers can pay for this provider\'s services.', 'vachr-appointments')],
		];

		echo '<div class="wrap vstrb-event-wizard vachr-appointment-wizard"><h1>' . esc_html($p['id'] ? __('Edit provider', 'vachr-appointments') : __('Add provider', 'vachr-appointments')) . '</h1>';
		self::notice();
		echo '<div class="vap-customer-toolbar"><a class="vap-customer-back" href="' . esc_url(self::url(self::PROVIDERS_PAGE)) . '">‹ ' . esc_html__('Back to all providers', 'vachr-appointments') . '</a>';
		if ($p['id']) {
			$archived = $p['status'] === 'archived';
			$archive_url = wp_nonce_url(admin_url('admin-post.php?action=vachr_appointment_provider_archive&provider_id=' . (int) $p['id'] . ($archived ? '' : '&archive=1')), 'vachr_appointment_provider_archive_' . (int) $p['id']);
			$archive_label = $archived ? __('Restore provider', 'vachr-appointments') : __('Archive provider', 'vachr-appointments');
			$archive_confirm = $archived ? __('Restore this provider?', 'vachr-appointments') : __('Archive this provider?', 'vachr-appointments');
			echo '<a class="button vap-customer-icon-button" href="' . esc_url($archive_url) . '" title="' . esc_attr($archive_label) . '" aria-label="' . esc_attr($archive_label) . '" onclick="return confirm(' . esc_attr(wp_json_encode($archive_confirm)) . ');"><span class="dashicons ' . ($archived ? 'dashicons-undo' : 'dashicons-archive') . '" aria-hidden="true"></span></a>';
		}
		echo '<button type="submit" form="vap-provider-form" class="button button-primary" data-vstrb-wizard-save' . ($p['id'] ? '' : ' hidden') . '>' . esc_html__('Save provider', 'vachr-appointments') . '</button></div>';
		echo '<form id="vap-provider-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-vachr-appointment-wizard data-existing="' . ($p['id'] ? '1' : '0') . '">';
		echo '<input type="hidden" name="action" value="vachr_appointment_provider_save" /><input type="hidden" name="id" value="' . (int) $p['id'] . '" />';
		wp_nonce_field('vachr_appointment_provider_save');

		echo '<div class="vstrb-unit-wizard"><div class="vstrb-unit-wizard__top"><div><span class="vstrb-unit-wizard__eyebrow">' . esc_html__('Provider setup', 'vachr-appointments') . '</span><h2 data-vstrb-wizard-title></h2><p data-vstrb-wizard-description></p></div>';
		echo '</div><ol class="vstrb-unit-wizard__steps" aria-label="' . esc_attr__('Setup progress', 'vachr-appointments') . '">';
		foreach ($steps as $index => $step) {
			echo '<li><button type="button" data-vstrb-wizard-go="' . esc_attr($step[0]) . '" data-title="' . esc_attr($step[1]) . '" data-description="' . esc_attr($step[2]) . '"><span>' . (int) ($index + 1) . '</span><b>' . esc_html($step[1]) . '</b></button></li>';
		}
		echo '</ol><div class="vstrb-unit-wizard__notice"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><p data-vstrb-wizard-help></p></div>';
		echo '<div class="vstrb-unit-wizard__validation" data-vstrb-validation-summary data-error-heading="' . esc_attr__('Please complete the provider setup', 'vachr-appointments') . '"'
			. ' data-error-name="' . esc_attr__('Enter the provider name.', 'vachr-appointments') . '"'
			. ' data-error-step="' . esc_attr__('The step between times must be at least 1 minute.', 'vachr-appointments') . '"'
			. ' data-error-nohours="' . esc_attr__('Add at least one working time, otherwise nobody can book.', 'vachr-appointments') . '"'
			. ' data-error-hours="' . esc_attr__('Every working time needs a start, an end after it (when shown) and at least one weekday.', 'vachr-appointments') . '"'
			. ' data-error-pending="' . esc_attr__('Use the add button to add the service you entered, or clear the unfinished field.', 'vachr-appointments') . '"'
			. '><strong></strong><ul></ul></div></div>';
		echo '<div class="vstrb-unit-wizard__actions"><button type="button" class="button" data-vstrb-wizard-previous>' . esc_html__('Previous step', 'vachr-appointments') . '</button><span class="vstrb-unit-wizard__spacer"></span><button type="button" class="button button-primary" data-vstrb-wizard-next>' . esc_html__('Next step', 'vachr-appointments') . '</button></div>';

		// Step 1: basics.
		echo '<section class="vstrb-unit-wizard-section vap-customer-card" data-vstrb-wizard-section="basics"><h3>' . esc_html__('Basic information', 'vachr-appointments') . '</h3>';
		echo '<div class="vap-provider-basics"><div class="vachr-appointment-provider-photo"><input type="hidden" name="photo_url" value="' . esc_attr($p['photo_url']) . '" data-vachr-provider-photo-url />';
		echo '<div class="vachr-appointment-provider-photo__frame"><img' . ($p['photo_url'] ? ' src="' . esc_url($p['photo_url']) . '"' : '') . ' alt="" data-vachr-provider-photo-preview' . ($p['photo_url'] ? '' : ' hidden') . ' /><span class="dashicons dashicons-camera vachr-appointment-provider-photo__empty" aria-hidden="true"></span></div>';
		$photo_remove = __('Remove photo', 'vachr-appointments');
		echo '<div class="vachr-appointment-provider-photo__actions"><button type="button" class="button" data-vachr-provider-photo-select>' . esc_html__('Choose photo', 'vachr-appointments') . '</button>';
		echo '<button type="button" class="button vap-customer-icon-button" title="' . esc_attr($photo_remove) . '" aria-label="' . esc_attr($photo_remove) . '" data-confirm="' . esc_attr__('Remove this photo?', 'vachr-appointments') . '" data-vachr-provider-photo-remove' . ($p['photo_url'] ? '' : ' hidden') . '><span class="dashicons dashicons-trash" aria-hidden="true"></span></button></div></div>';
		echo '<div class="vap-provider-basics__main">';
		echo '<div class="vap-field"><label for="vachr-appointment-name"><strong>' . esc_html__('Name', 'vachr-appointments') . '</strong></label><input type="text" name="name" id="vachr-appointment-name" class="widefat" value="' . esc_attr($p['name']) . '" placeholder="' . esc_attr__('e.g. Jana Nováková – hairdresser', 'vachr-appointments') . '" /></div>';
		echo '<div class="vap-field"><label for="vachr-appointment-bio"><strong>' . esc_html__('Description', 'vachr-appointments') . '</strong></label><textarea name="bio" id="vachr-appointment-bio" rows="4" class="widefat">' . esc_textarea($p['bio']) . '</textarea></div></div></div>';
		echo '<div class="vap-field-row vap-field-row--grow">';
		echo '<div class="vap-field"><label for="vachr-appointment-link"><strong>' . esc_html__('Provider link (optional)', 'vachr-appointments') . '</strong></label><input type="url" name="link_url" id="vachr-appointment-link" class="widefat" value="' . esc_attr($p['link_url']) . '" placeholder="https://" /><span class="description">' . esc_html__('Shown as a clickable link in the provider card on hover.', 'vachr-appointments') . '</span></div>';
		echo '<div class="vap-field"><label for="vachr-appointment-email"><strong>' . esc_html__('Email for new reservations (optional)', 'vachr-appointments') . '</strong></label><input type="email" name="email" id="vachr-appointment-email" class="widefat" value="' . esc_attr($p['email']) . '" /><span class="description">' . esc_html__('The provider gets a message about every new reservation, in addition to the site owner.', 'vachr-appointments') . '</span></div>';
		echo '<div class="vap-field"><label for="vachr-appointment-phone"><strong>' . esc_html__('Phone (optional)', 'vachr-appointments') . '</strong></label><input type="tel" name="phone" id="vachr-appointment-phone" class="widefat" maxlength="64" value="' . esc_attr($p['phone']) . '" placeholder="+420" /></div>';
		echo '<div class="vap-field vap-field--narrow"><label for="vachr-appointment-status"><strong>' . esc_html__('Status', 'vachr-appointments') . '</strong></label><select name="status" id="vachr-appointment-status"><option value="active"' . selected($p['status'], 'active', false) . '>' . esc_html__('Active', 'vachr-appointments') . '</option><option value="inactive"' . selected($p['status'], 'inactive', false) . '>' . esc_html__('Inactive', 'vachr-appointments') . '</option>' . ($p['status'] === 'archived' ? '<option value="archived" selected>' . esc_html__('Archived', 'vachr-appointments') . '</option>' : '') . '</select></div></div>';
		$languages = Vachr_Appointment_Util::languages();
		if ($languages) {
			echo '<details class="vstrb-wizard-availability-advanced"' . ($p['i18n'] ? ' open' : '') . '><summary><strong>' . esc_html__('Translations', 'vachr-appointments') . '</strong><span>' . esc_html__('Optional name and description per language', 'vachr-appointments') . '</span></summary><div class="vstrb-wizard-availability-advanced__content">';
			foreach ($languages as $lang) {
				echo '<p><strong>' . esc_html(strtoupper($lang)) . '</strong><br><input type="text" name="tr[' . esc_attr($lang) . '][name]" class="widefat" placeholder="' . esc_attr__('Name', 'vachr-appointments') . '" value="' . esc_attr((string) ($p['i18n'][$lang]['name'] ?? '')) . '" /><textarea name="tr[' . esc_attr($lang) . '][bio]" rows="2" class="widefat" style="margin-top:6px" placeholder="' . esc_attr__('Description', 'vachr-appointments') . '">' . esc_textarea((string) ($p['i18n'][$lang]['bio'] ?? '')) . '</textarea></p>';
			}
			echo '</div></details>';
		}
		echo '</section>';

		// Step 2: calendar rules.
		echo '<section class="vstrb-unit-wizard-section vap-customer-card" data-vstrb-wizard-section="calendar" hidden><h3>' . esc_html__('Calendar rules', 'vachr-appointments') . '</h3>';
		echo '<div class="vap-field"><label for="vachr-appointment-mode"><strong>' . esc_html__('How do customers choose a time?', 'vachr-appointments') . '</strong></label><select name="mode" id="vachr-appointment-mode" data-vachr-appointment-mode>';
		echo '<option value="free"' . selected($p['mode'], 'free', false) . '>' . esc_html__('Free choice – any time inside the working hours', 'vachr-appointments') . '</option>';
		echo '<option value="fixed"' . selected($p['mode'], 'fixed', false) . '>' . esc_html__('Fixed start times – only the times I list', 'vachr-appointments') . '</option></select>';
		echo '<span class="description">' . esc_html__('Either way, the length of the chosen service decides how long the time is blocked, and one provider can never be booked twice at the same time.', 'vachr-appointments') . '</span></div>';
		echo '<div class="vap-field-row">';
		echo '<div class="vap-field" data-vachr-appointment-free><label><strong>' . esc_html__('Time step (minutes)', 'vachr-appointments') . '</strong></label>' . $num('step_minutes', $p['step_minutes'], 1) . '<span class="description">' . esc_html__('Offered start times are this far apart, e.g. 15 gives 9:00, 9:15, 9:30…', 'vachr-appointments') . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $num.
		echo '<div class="vap-field"><label><strong>' . esc_html__('Minimum pause between reservations (minutes)', 'vachr-appointments') . '</strong></label>' . $num('gap_minutes', $p['gap_minutes']) . '<span class="description">' . esc_html__('Kept free after every reservation, on top of the cleanup time of the service.', 'vachr-appointments') . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="vap-field"><label><strong>' . esc_html__('Minimum notice (hours)', 'vachr-appointments') . '</strong></label>' . $num('min_notice_hours', $p['min_notice_hours']) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="vap-field"><label><strong>' . esc_html__('Book at most this many days ahead (0 = no limit)', 'vachr-appointments') . '</strong></label>' . $num('max_advance_days', $p['max_advance_days']) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div><div class="vap-field"><label><input type="checkbox" name="require_confirmation" value="1"' . checked($p['require_confirmation'], 1, false) . ' /> <strong>' . esc_html__('Require my approval for every reservation', 'vachr-appointments') . '</strong></label><span class="description">' . esc_html__('The customer will receive a confirmation only after you approve the request by email.', 'vachr-appointments') . '</span></div>';
		echo '<div class="vap-field"><label><input type="checkbox" name="registered_only" value="1"' . checked(!empty($p['registered_only']), true, false) . '> <strong>' . esc_html__('Only signed-in customers', 'vachr-appointments') . '</strong></label><span class="description">' . esc_html__('Only customers signed in with their verified email can book this provider online. Staff bookings are not restricted.', 'vachr-appointments') . '</span></div>';
		echo '<h4>' . esc_html__('Calendar feed (Google Calendar, Apple, Outlook)', 'vachr-appointments') . '</h4>';
		if ($p['id']) {
			$feed_url = Vachr_Appointment_ICS::feed_url((int) $p['id']);
			$regenerate_url = wp_nonce_url(admin_url('admin-post.php?action=' . Vachr_Appointment_ICS::REGENERATE_ACTION . '&provider_id=' . (int) $p['id']), Vachr_Appointment_ICS::REGENERATE_ACTION . '_' . (int) $p['id']);
			echo '<div class="vap-field"><input type="text" class="widefat code" readonly value="' . esc_attr($feed_url) . '" onfocus="this.select()" /><span class="description">' . esc_html__('Subscribe to this private address in the provider\'s calendar (in Google Calendar: Other calendars → From URL). It lists the pending and confirmed reservations of this provider. Google refreshes subscribed calendars only every several hours, so it is an overview, not a live mirror. Anyone with the address can read the reservations, so do not share it.', 'vachr-appointments') . '</span></div>';
			echo '<p><a class="button" href="' . esc_url($regenerate_url) . '" onclick="return confirm(' . esc_attr(wp_json_encode(__('Create a new address? The current one will stop working and calendars using it must be re-subscribed.', 'vachr-appointments'))) . ');">' . esc_html__('Create a new address', 'vachr-appointments') . '</a></p>';
		} else {
			echo '<p class="description">' . esc_html__('Save the provider first to get the calendar address.', 'vachr-appointments') . '</p>';
		}
		echo '</section>';

		// Step 3: working hours and days off.
		echo '<section class="vstrb-unit-wizard-section vap-customer-card" data-vstrb-wizard-section="hours" hidden><h3>' . esc_html__('Working hours', 'vachr-appointments') . '</h3>';
		echo '<div data-vachr-appointment-free><p class="description">' . esc_html__('Tick the weekdays and set when the provider works. Add several rows for a lunch break, e.g. 9:00–12:00 and 13:00–17:00. A service must fit completely into one working time.', 'vachr-appointments') . '</p>';
		self::render_hours_list('ranges', self::hour_groups($p['ranges'], true), __('Add working time', 'vachr-appointments'));
		echo '</div><div data-vachr-appointment-fixed><p class="description">' . esc_html__('List the times at which a reservation can start. Longer services simply block the following start times.', 'vachr-appointments') . '</p>';
		self::render_hours_list('starts', self::hour_groups($p['starts'], false), __('Add start time', 'vachr-appointments'));
		echo '</div><h4>' . esc_html__('Days off and time off', 'vachr-appointments') . '</h4>';
		echo '<p><textarea name="closed_dates" rows="4" class="large-text code" placeholder="2026-12-24&#10;2026-12-27..2027-01-02&#10;2026-11-05 13:00-15:00">' . esc_textarea($p['closed_dates']) . '</textarea><br><span class="description">' . esc_html__('One per line: a date (YYYY-MM-DD), a range (YYYY-MM-DD..YYYY-MM-DD) or part of a day (YYYY-MM-DD HH:MM-HH:MM). Nothing can be booked then.', 'vachr-appointments') . '</span></p>';
		echo '<p><label><input type="checkbox" name="overtime_enabled" value="1"' . checked($p['overtime_enabled'], 1, false) . ' /> <strong>' . esc_html__('Allow overtime appointments', 'vachr-appointments') . '</strong></label><br><span class="description">' . esc_html__('Turn this on for this provider, then add one or more extra time periods below. Every overtime request must be approved by you.', 'vachr-appointments') . '</span></p>';
		echo '<p><strong>' . esc_html__('Overtime surcharge per started 30 minutes of service', 'vachr-appointments') . '</strong><br><span class="description">' . esc_html__('Optional. The amount is added for each started 30-minute block of an overtime appointment. Leave a currency empty or set it to 0 for no surcharge.', 'vachr-appointments') . '</span></p><div class="vachr-overtime-fees">';
		foreach ($currencies as $currency) {
			$value = $p['overtime_fees'][$currency] ?? '';
			echo '<label><strong>' . esc_html($currency) . '</strong><span><input type="number" name="overtime_fees[' . esc_attr($currency) . ']" value="' . esc_attr((string) $value) . '" min="0" step="0.01" class="small-text" /> ' . esc_html($currency) . '</span></label>';
		}
		echo '</div>';
		echo '<p><label><strong>' . esc_html__('Paid overtime booking mode', 'vachr-appointments') . '</strong><br><select name="overtime_mode">';
		foreach (['standard' => __('Standard: charge only for the appointment', 'vachr-appointments'), 'fill' => __('Fill overtime from the earliest time', 'vachr-appointments'), 'paid_gaps' => __('Charge for unfilled overtime before the appointment', 'vachr-appointments')] as $mode => $label) {
			echo '<option value="' . esc_attr($mode) . '"' . selected($p['overtime_mode'], $mode, false) . '>' . esc_html($label) . '</option>';
		}
		echo '</select></label><br><span class="description">' . esc_html__('In the unfilled-time mode, add the surcharge for each unfilled 30-minute overtime block before the appointment.', 'vachr-appointments') . '</span></p>';
		echo '<p><label><strong>' . esc_html__('Maximum gap between paid overtime appointments (minutes)', 'vachr-appointments') . '</strong><br><input type="number" name="overtime_max_gap" value="' . esc_attr((string) $p['overtime_max_gap']) . '" min="0" max="240" step="5" class="small-text" /></label><br><span class="description">' . esc_html__('Used by the earliest-time mode. Default: 30 minutes.', 'vachr-appointments') . '</span></p>';
		echo '<p><strong>' . esc_html__('Additional calendar times', 'vachr-appointments') . '</strong><br><span class="description">' . esc_html__('For each date, enter extra hours before or after the provider’s usual working time. Leave both fields empty for dates without overtime. These dates follow the booking advance limit above.', 'vachr-appointments') . '</span></p>';
		echo '<p class="vachr-overtime-actions"><button type="button" class="button" data-vachr-overtime-clear data-confirm="' . esc_attr__('Clear overtime for every date?', 'vachr-appointments') . '">' . esc_html__('Clear all', 'vachr-appointments') . '</button> <button type="button" class="button" data-vachr-overtime-bulk-open>' . esc_html__('Bulk change', 'vachr-appointments') . '</button></p>';
		echo '<div class="vachr-overtime-date-list" aria-label="' . esc_attr__('Overtime by date', 'vachr-appointments') . '" data-no-hours-label="' . esc_attr__('No usual working hours on this date', 'vachr-appointments') . '"><div class="vachr-overtime-date-grid">';
		foreach ($overtime_dates as $date => $day) {
			$values = $overtime_values[$date] ?? [];
			$before = isset($values['before']) && $values['before'] > 0 ? rtrim(rtrim(number_format(min(12, (float) $values['before']), 2, '.', ''), '0'), '.') : '';
			$after = isset($values['after']) && $values['after'] > 0 ? rtrim(rtrim(number_format(min(12, (float) $values['after']), 2, '.', ''), '0'), '.') : '';
			$date_label = wp_date('D j. n.', $day->getTimestamp(), wp_timezone());
			/* translators: %s: date for which the additional hours apply. */
			echo '<div class="vachr-overtime-date-row" data-vachr-overtime-day="' . esc_attr($date) . '"><label class="vachr-overtime-hours"><span class="screen-reader-text">' . esc_html(sprintf(__('Hours before %s', 'vachr-appointments'), $date_label)) . '</span><input type="number" name="overtime[' . esc_attr($date) . '][before]" value="' . esc_attr($before) . '" min="0" max="12" step="any" placeholder="+" /><span>h</span></label>';
			echo '<strong class="vachr-overtime-date-label"><time datetime="' . esc_attr($date) . '">' . esc_html($date_label) . '</time></strong>';
			/* translators: %s: date for which the additional hours apply. */
			echo '<label class="vachr-overtime-hours"><span class="screen-reader-text">' . esc_html(sprintf(__('Hours after %s', 'vachr-appointments'), $date_label)) . '</span><input type="number" name="overtime[' . esc_attr($date) . '][after]" value="' . esc_attr($after) . '" min="0" max="12" step="any" placeholder="+" /><span>h</span></label><small class="vachr-overtime-final" data-vachr-overtime-preview hidden></small></div>';
		}
		echo '</div></div>';
		$first_date = array_key_first($overtime_dates);
		$last_date = array_key_last($overtime_dates);
		echo '<dialog class="vachr-overtime-bulk-dialog" data-vachr-overtime-bulk-dialog aria-labelledby="vachr-overtime-bulk-title"><div class="vachr-overtime-bulk-dialog__content"><h3 id="vachr-overtime-bulk-title">' . esc_html__('Bulk change overtime', 'vachr-appointments') . '</h3>';
		echo '<p class="vachr-overtime-bulk-dates"><label>' . esc_html__('From date', 'vachr-appointments') . '<input form="vachr-overtime-bulk-detached" type="date" data-vachr-overtime-bulk-from min="' . esc_attr($first_date) . '" max="' . esc_attr($last_date) . '" /></label><label>' . esc_html__('To date', 'vachr-appointments') . '<input form="vachr-overtime-bulk-detached" type="date" data-vachr-overtime-bulk-to min="' . esc_attr($first_date) . '" max="' . esc_attr($last_date) . '" /></label></p>';
		echo '<p class="vachr-overtime-bulk-hours"><label>' . esc_html__('Hours before usual working time', 'vachr-appointments') . '<span><input form="vachr-overtime-bulk-detached" type="number" data-vachr-overtime-bulk-before min="0" max="12" step="any" placeholder="+" /> h</span></label><label>' . esc_html__('Hours after usual working time', 'vachr-appointments') . '<span><input form="vachr-overtime-bulk-detached" type="number" data-vachr-overtime-bulk-after min="0" max="12" step="any" placeholder="+" /> h</span></label></p>';
		echo '<p class="vachr-overtime-bulk-error" data-vachr-overtime-bulk-error hidden>' . esc_html__('Choose a valid date range.', 'vachr-appointments') . '</p><p class="vachr-overtime-bulk-dialog__actions"><button type="button" class="button" data-vachr-overtime-bulk-cancel>' . esc_html__('Cancel', 'vachr-appointments') . '</button> <button type="button" class="button button-primary" data-vachr-overtime-bulk-apply>' . esc_html__('Apply to dates', 'vachr-appointments') . '</button></p></div></dialog></section>';

		// Step 4: services.
		echo '<section class="vstrb-unit-wizard-section vap-customer-card" data-vstrb-wizard-section="services" hidden><h3>' . esc_html__('Services', 'vachr-appointments') . '</h3>';
		$complexities = Vachr_Appointment_Data::complexity_labels();
		echo '<fieldset class="vap-field" data-vap-patterns><legend><strong>' . esc_html__('Repeating service patterns', 'vachr-appointments') . '</strong></legend><p class="description">' . esc_html__('Add one or more repeating patterns for each day. The day may start at any position in a pattern. Leave empty to allow any order.', 'vachr-appointments') . '</p>';
		echo '<div data-vap-pattern-list>';
		foreach (($p['complexity_patterns'] ?? []) as $index => $pattern) self::render_complexity_pattern($index, $pattern, $complexities);
		echo '</div><template data-vap-pattern-template>';
		self::render_complexity_pattern('__INDEX__', ['simple'], $complexities);
		echo '</template><template data-vap-pattern-step-template>';
		self::render_complexity_step('__INDEX__', 'simple', $complexities);
		echo '</template><p><button type="button" class="button" data-vap-pattern-add>' . esc_html__('Add pattern', 'vachr-appointments') . '</button></p></fieldset>';
		if ($services) {
			echo '<p class="description">' . esc_html__('Tick the services this provider performs. Empty fields use the service defaults; fill them in to override them for this provider. The time window limits when during the day the service can be done, e.g. hair colouring only in the morning.', 'vachr-appointments') . '</p>';
			echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th></th><th>' . esc_html__('Service', 'vachr-appointments') . '</th><th>' . esc_html__('Duration (min)', 'vachr-appointments') . '</th><th>' . esc_html__('Only from', 'vachr-appointments') . '</th><th>' . esc_html__('Until', 'vachr-appointments') . '</th><th>' . esc_html__('Days', 'vachr-appointments') . '</th>';
			foreach ($currencies as $cur) echo '<th>' . esc_html(sprintf(/* translators: %s: currency code */ __('Price %s', 'vachr-appointments'), $cur)) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ($services as $sid => $svc) {
				$link = $p['offers'][$sid] ?? null;
				$n = 'svc[' . (int) $sid . ']';
				$time = static function ($m) { return $m === null ? '' : Vachr_Appointment_Util::minutes_to_time((int) $m, false); };
				echo '<tr><td><input type="checkbox" name="' . esc_attr($n) . '[enabled]" value="1"' . checked($link !== null, true, false) . ' /></td>';
				echo '<td><strong>' . esc_html($svc['name']) . '</strong><br><span class="description">' . esc_html(Vachr_Appointment_Data::complexity_labels()[$svc['complexity']]) . '</span></td>';
				echo '<td><input type="number" min="1" class="small-text" name="' . esc_attr($n) . '[duration]" value="' . esc_attr($link && $link['duration'] !== null ? (string) $link['duration'] : '') . '" placeholder="' . esc_attr((string) $svc['duration']) . '" /></td>';
				echo '<td><input type="time" name="' . esc_attr($n) . '[time_from]" value="' . esc_attr($link ? $time($link['time_from']) : '') . '" title="' . esc_attr($svc['time_from'] !== null ? $time($svc['time_from']) : '') . '" /></td>';
				echo '<td><input type="time" name="' . esc_attr($n) . '[time_to]" value="' . esc_attr($link ? $time($link['time_to']) : '') . '" title="' . esc_attr($svc['time_to'] !== null ? $time($svc['time_to']) : '') . '" /></td>';
				echo '<td class="vachr-appointment-days vachr-appointment-days--compact">';
				$chosen = $link && $link['weekdays'] ? $link['weekdays'] : [1, 2, 3, 4, 5, 6, 7];
				foreach (self::weekday_labels() as $day => $label) echo '<label><input type="checkbox" name="' . esc_attr($n) . '[weekdays][]" value="' . (int) $day . '"' . checked(in_array($day, $chosen, true), true, false) . ' /><span>' . esc_html($label) . '</span></label>';
				echo '</td>';
				foreach ($currencies as $cur) {
					echo '<td><input type="number" min="0" step="0.01" class="small-text" name="' . esc_attr($n) . '[prices][' . esc_attr($cur) . ']" value="' . esc_attr($link && isset($link['prices'][$cur]) ? (string) $link['prices'][$cur] : '') . '" placeholder="' . esc_attr(isset($svc['prices'][$cur]) ? (string) $svc['prices'][$cur] : '') . '" /></td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p class="description">' . esc_html__('No services defined yet. Create the first one below.', 'vachr-appointments') . '</p>';
		}
		echo '<div class="vstrb-wizard-catalog-add" data-vachr-appointment-newservice><strong>' . esc_html__('Create a new service', 'vachr-appointments') . '</strong><p class="description">' . esc_html__('The service is added to the shared list and assigned to this provider when you save. Details such as translations are on the Services page.', 'vachr-appointments') . '</p><div class="vstrb-wizard-catalog-add__fields">';
		echo '<label>' . esc_html__('Name', 'vachr-appointments') . '<input type="text" data-vstrb-item-name /></label>';
		echo '<label>' . esc_html__('Complexity', 'vachr-appointments') . '<select data-vstrb-item-complexity>';
		foreach (Vachr_Appointment_Data::complexity_labels() as $key => $label) echo '<option value="' . esc_attr($key) . '"' . selected($key, 'medium', false) . '>' . esc_html($label) . '</option>';
		echo '</select></label>';
		echo '<label>' . esc_html__('Duration (min)', 'vachr-appointments') . '<input type="number" min="1" value="60" class="small-text" data-vstrb-item-duration /></label>';
		echo '<label>' . esc_html__('Cleanup after (min)', 'vachr-appointments') . '<input type="number" min="0" value="0" class="small-text" data-vstrb-item-buffer /></label>';
		foreach ($currencies as $cur) echo '<label>' . esc_html($cur) . '<input type="number" min="0" step="0.01" class="small-text" data-vstrb-item-price="' . esc_attr($cur) . '" /></label>';
		echo '<button type="button" class="button" data-vachr-appointment-newservice-add><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> ' . esc_html__('Add service', 'vachr-appointments') . '</button></div>';
		echo '<p class="vstrb-wizard-inline-error" data-vstrb-item-error hidden>' . esc_html__('Enter a name before adding the item.', 'vachr-appointments') . '</p><div class="vstrb-wizard-new-items" data-vstrb-new-items></div></div>';
		echo '<p class="description"><a href="' . esc_url(self::url(self::SERVICES_PAGE)) . '">' . esc_html__('Manage services', 'vachr-appointments') . '</a></p></section>';

		// Step 5: payment.
		echo '<section class="vstrb-unit-wizard-section vap-customer-card" data-vstrb-wizard-section="payment" hidden><h3>' . esc_html__('Payment', 'vachr-appointments') . '</h3>';
		$deposit = Vachr_Appointment_Deposit_Rules::provider_settings((int) $p['id']);
		echo '<h4>' . esc_html__('Deposit rules', 'vachr-appointments') . '</h4><p class="description">' . esc_html__('Deposit collection must also be enabled in the site payment settings.', 'vachr-appointments') . '</p>';
		echo '<label>' . esc_html__('Deposit policy', 'vachr-appointments') . ' <select name="deposit_mode">';
		foreach (['inherit' => __('Use site rules', 'vachr-appointments'), 'override' => __('Use provider rules', 'vachr-appointments'), 'disabled' => __('Do not require deposits', 'vachr-appointments')] as $value => $label) echo '<option value="' . esc_attr($value) . '"' . selected($deposit['mode'], $value, false) . '>' . esc_html($label) . '</option>';
		echo '</select></label> <label>' . esc_html__('Time to pay the deposit (minutes; 0 uses the site setting)', 'vachr-appointments') . ' <input type="number" name="deposit_hold_minutes" min="0" max="43200" value="' . (int) $deposit['hold_minutes'] . '"></label><div>';
		Vachr_Appointment_Deposit_Rules::render_editor('deposit_rules', $deposit['rules'], Vachr_Appointment_Data::services(false), $currencies);
		echo '</div>';
		$allowed = array_map('trim', explode(',', $p['payment_methods']));
		$labels = ['online' => __('Online (card via Stripe/Mollie)', 'vachr-appointments'), 'bank' => __('Bank transfer (with QR code)', 'vachr-appointments'), 'cash' => __('Cash on the spot', 'vachr-appointments')];
		foreach ($labels as $key => $label) echo '<label style="display:block;margin-bottom:4px"><input type="checkbox" name="payment_methods[]" value="' . esc_attr($key) . '"' . checked(in_array($key, $allowed, true), true, false) . ' /> ' . esc_html($label) . '</label>';
		echo '<p class="description">' . esc_html__('Online and bank transfer are offered only when configured under Bookings -> Settings -> Payments. Free services need no payment.', 'vachr-appointments') . '</p>';
		// Own bank accounts: e.g. a salon where every provider rents a chair and is paid directly.
		$own_accounts = array_values(array_filter(array_map(static function ($row) {
			return is_array($row) ? $row + ['currency' => '', 'account' => '', 'bic' => '', 'holder' => '', 'instructions' => []] : null;
		}, (array) $p['bank_accounts'])));
		$blank_account = ['currency' => '', 'account' => '', 'bic' => '', 'holder' => '', 'instructions' => []];
		echo '<h4>' . esc_html__('Own bank accounts', 'vachr-appointments') . '</h4><p class="description">' . esc_html__('Leave empty to use the bank accounts from Bookings -> Settings -> Payments. When this provider has an account of their own, bank transfers, QR codes and payment instructions use only the accounts listed here (one per currency; a row without a currency covers every other currency).', 'vachr-appointments') . '</p>';
		echo '<div class="vap-repeater" data-vap-repeater data-next-index="' . esc_attr((string) count($own_accounts)) . '">';
		foreach ($own_accounts as $index => $account) Vachr_Appointment_Settings::render_bank_account_row($account, $index, 'bank_accounts');
		echo '</div><template data-vap-repeater-template>';
		Vachr_Appointment_Settings::render_bank_account_row($blank_account, '__INDEX__', 'bank_accounts');
		echo '</template><p><button type="button" class="button" data-vap-repeater-add>' . esc_html__('Add bank account', 'vachr-appointments') . '</button></p>';
		// Own card payment gateway: the money goes straight to the provider's Stripe or Mollie account.
		$online = (array) $p['online_payment'];
		$gateway_field = static function ($key, $label) use ($online) {
			return '<tr><th scope="row"><label>' . esc_html($label) . '</label></th><td><input type="password" class="regular-text" name="online_payment[' . esc_attr($key) . ']" value="' . esc_attr((string) ($online[$key] ?? '')) . '" autocomplete="new-password"></td></tr>';
		};
		echo '<h4>' . esc_html__('Own card payments', 'vachr-appointments') . '</h4><p class="description">' . esc_html__('Leave empty to use the Stripe or Mollie keys from Bookings -> Settings -> Payments. With keys of their own, online payments for this provider go directly to their Stripe or Mollie account.', 'vachr-appointments') . '</p>';
		echo '<table class="form-table" role="presentation">' . $gateway_field('stripe_secret_key', __('Stripe secret key', 'vachr-appointments')) . $gateway_field('stripe_webhook_secret', __('Stripe webhook signing secret', 'vachr-appointments')) . $gateway_field('mollie_api_key', __('Mollie API key', 'vachr-appointments')) . $gateway_field('paypal_client_id', __('PayPal client ID', 'vachr-appointments')) . $gateway_field('paypal_client_secret', __('PayPal client secret', 'vachr-appointments')) . '<tr><th scope="row"></th><td><label><input type="checkbox" name="online_payment[paypal_sandbox]" value="1"' . checked(!empty($online['paypal_sandbox']), true, false) . '> ' . esc_html__('Use PayPal sandbox (testing)', 'vachr-appointments') . '</label></td></tr></table>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		if ($p['id']) echo '<p class="description">' . esc_html__('Stripe webhook URL for this provider:', 'vachr-appointments') . ' <code>' . esc_html(Vachr_Appointment_Booking::webhook_url('stripe', (int) $p['id'])) . '</code></p>';
		echo '</section>';

		echo '</form>';
		if ($p['id']) echo '<p>' . esc_html__('Shortcode:', 'vachr-appointments') . ' <code>[vachr_appointment_form provider="' . (int) $p['id'] . '"]</code> ' . esc_html__('Optional attributes: service="2" language="cs" currency="CZK".', 'vachr-appointments') . '</p>';
		echo '</div>';
	}

	/* ------------------------------------------------------------------
	 * Services
	 * ---------------------------------------------------------------- */

	public static function page_services() {
		if (!current_user_can('manage_options')) return;
		$edit_id = isset($_GET['service_id']) ? (int) $_GET['service_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$services = Vachr_Appointment_Data::services(false);
		$currencies = Vachr_Appointment_Util::available_currencies();
		$s = $services[$edit_id] ?? ['id' => 0, 'name' => '', 'description' => '', 'duration' => 60, 'buffer_after' => 0, 'time_from' => null, 'time_to' => null, 'status' => 'active', 'waitlist_enabled' => true, 'i18n' => [], 'prices' => []];
		$time = static function ($m) { return $m === null ? '' : Vachr_Appointment_Util::minutes_to_time((int) $m, false); };

		echo '<div class="wrap"><h1>' . esc_html__('Services', 'vachr-appointments') . '</h1>';
		self::notice();
		$editing = (bool) $s['id'];
		echo '<div class="vap-customer-toolbar">';
		echo $editing
			? '<a class="vap-customer-back" href="' . esc_url(self::url(self::SERVICES_PAGE)) . '">+ ' . esc_html__('Add a new service', 'vachr-appointments') . '</a>'
			: '<span class="vap-customer-back"><strong>' . esc_html__('Add service', 'vachr-appointments') . '</strong></span>';
		if ($editing) {
			$del = wp_nonce_url(admin_url('admin-post.php?action=vachr_appointment_service_delete&service_id=' . (int) $s['id']), 'vachr_appointment_service_delete_' . (int) $s['id']);
			$delete_label = __('Delete service', 'vachr-appointments');
			echo '<a class="button vap-customer-icon-button" href="' . esc_url($del) . '" title="' . esc_attr($delete_label) . '" aria-label="' . esc_attr($delete_label) . '" onclick="return confirm(' . esc_attr(wp_json_encode(__('Delete this service?', 'vachr-appointments'))) . ');"><span class="dashicons dashicons-trash" aria-hidden="true"></span></a>';
		}
		echo '<button type="submit" form="vap-service-form" class="button button-primary">' . esc_html__('Save service', 'vachr-appointments') . '</button></div>';

		echo '<div class="vap-customer-layout"><div class="vap-customer-col"><div class="vap-customer-card">';
		echo '<h2>' . esc_html($editing ? __('Edit service', 'vachr-appointments') : __('Add service', 'vachr-appointments')) . '</h2>';
		echo '<form id="vap-service-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . ($editing ? ' onsubmit="return confirm(' . esc_attr(wp_json_encode(__('Save changes to this service?', 'vachr-appointments'))) . ');"' : '') . '><input type="hidden" name="action" value="vachr_appointment_service_save" /><input type="hidden" name="id" value="' . (int) $s['id'] . '" />';
		wp_nonce_field('vachr_appointment_service_save');
		echo '<p><label><strong>' . esc_html__('Name', 'vachr-appointments') . '</strong><br><input type="text" name="name" class="widefat" value="' . esc_attr($s['name']) . '" placeholder="' . esc_attr__('e.g. Hair colouring', 'vachr-appointments') . '" required /></label></p>';
		echo '<p><label><strong>' . esc_html__('Description', 'vachr-appointments') . '</strong><br><textarea name="description" rows="3" class="widefat">' . esc_textarea($s['description']) . '</textarea></label></p>';
		echo '<p><label><strong>' . esc_html__('Complexity', 'vachr-appointments') . '</strong><br><select name="complexity">';
		foreach (Vachr_Appointment_Data::complexity_labels() as $key => $label) echo '<option value="' . esc_attr($key) . '"' . selected($s['complexity'] ?? 'medium', $key, false) . '>' . esc_html($label) . '</option>';
		echo '</select></label></p>';
		echo '<div class="vap-field-row"><div class="vap-field"><label for="vap-service-duration"><strong>' . esc_html__('Duration (minutes)', 'vachr-appointments') . '</strong></label><input id="vap-service-duration" type="number" min="1" name="duration" class="small-text" value="' . (int) $s['duration'] . '" /></div>';
		echo '<div class="vap-field"><label for="vap-service-buffer"><strong>' . esc_html__('Cleanup after (minutes)', 'vachr-appointments') . '</strong></label><input id="vap-service-buffer" type="number" min="0" name="buffer_after" class="small-text" value="' . (int) $s['buffer_after'] . '" /></div></div>';
		echo '<div class="vap-field"><strong>' . esc_html__('Time window of the day (optional)', 'vachr-appointments') . '</strong><span class="vap-field-inline"><input type="time" name="time_from" value="' . esc_attr($time($s['time_from'])) . '" aria-label="' . esc_attr__('From', 'vachr-appointments') . '" /> – <input type="time" name="time_to" value="' . esc_attr($time($s['time_to'])) . '" aria-label="' . esc_attr__('To', 'vachr-appointments') . '" /></span><span class="description">' . esc_html__('The whole service must happen inside this window, e.g. 8:00–14:00 for hair colouring. Each provider can override it.', 'vachr-appointments') . '</span></div>';
		echo '<div class="vap-field"><strong>' . esc_html__('Price', 'vachr-appointments') . '</strong><div class="vap-field-row">';
		foreach ($currencies as $cur) echo '<label class="vap-field-inline">' . esc_html($cur) . ' <input type="number" min="0" step="0.01" class="small-text" name="price[' . esc_attr($cur) . ']" value="' . esc_attr(isset($s['prices'][$cur]) ? (string) $s['prices'][$cur] : '') . '" /></label>';
		echo '</div><span class="description">' . esc_html__('Leave a currency empty to not offer the service in it; enter 0 for a free service.', 'vachr-appointments') . '</span></div>';
		echo '<p><label><strong>' . esc_html__('Status', 'vachr-appointments') . '</strong><br><select name="status"><option value="active"' . selected($s['status'], 'active', false) . '>' . esc_html__('Active', 'vachr-appointments') . '</option><option value="inactive"' . selected($s['status'], 'inactive', false) . '>' . esc_html__('Inactive', 'vachr-appointments') . '</option></select></label></p>';
		echo '<p><input type="hidden" name="waitlist_enabled" value="0"><label><input type="checkbox" name="waitlist_enabled" value="1"' . checked(!empty($s['waitlist_enabled']), true, false) . '> <strong>' . esc_html__('Offer a waiting list', 'vachr-appointments') . '</strong></label><br><span class="description">' . esc_html__('When a time is taken, customers can wait for it (or for any time) and get an email with a confirmation link if it becomes free again.', 'vachr-appointments') . '</span></p>';
		echo '<p><label><input type="checkbox" name="registered_only" value="1"' . checked(!empty($s['registered_only']), true, false) . '> <strong>' . esc_html__('Only signed-in customers', 'vachr-appointments') . '</strong></label><br><span class="description">' . esc_html__('Only customers signed in with their verified email can book this service online. Staff bookings are not restricted.', 'vachr-appointments') . '</span></p>';
		$field_language = Vachr_Appointment_Util::lang_code(determine_locale());
		$available_fields = Vachr_Appointment_Settings::booking_custom_fields_for_language($field_language);
		echo '<fieldset class="vap-field"><legend><strong>' . esc_html__('Custom fields', 'vachr-appointments') . '</strong></legend>';
		if ($available_fields) {
			// A new service, or one saved before fields were assignable (null), starts with every field ticked.
			$selected_fields = $s['custom_field_keys'] ?? array_column($available_fields, 'key');
			echo '<input type="hidden" name="custom_field_keys[]" value="">';
			foreach ($available_fields as $field) echo '<label style="display:block"><input type="checkbox" name="custom_field_keys[]" value="' . esc_attr($field['key']) . '"' . checked(in_array($field['key'], $selected_fields, true), true, false) . '> ' . esc_html($field['label']) . '</label>';
			echo '<span class="description">' . esc_html__('Fields shown in the booking form of this service.', 'vachr-appointments') . '</span>';
		} else {
			echo '<span class="description">' . esc_html__('No custom fields defined yet. Create them in the appointment settings.', 'vachr-appointments') . '</span>';
		}
		echo '</fieldset>';
		$languages = Vachr_Appointment_Util::languages();
		if ($languages) {
			echo '<details' . ($s['i18n'] ? ' open' : '') . '><summary><strong>' . esc_html__('Translations', 'vachr-appointments') . '</strong></summary>';
			foreach ($languages as $lang) {
				echo '<p><strong>' . esc_html(strtoupper($lang)) . '</strong><br><input type="text" name="tr[' . esc_attr($lang) . '][name]" class="widefat" placeholder="' . esc_attr__('Name', 'vachr-appointments') . '" value="' . esc_attr((string) ($s['i18n'][$lang]['name'] ?? '')) . '" /><textarea name="tr[' . esc_attr($lang) . '][description]" rows="2" class="widefat" style="margin-top:6px" placeholder="' . esc_attr__('Description', 'vachr-appointments') . '">' . esc_textarea((string) ($s['i18n'][$lang]['description'] ?? '')) . '</textarea></p>';
			}
			echo '</details>';
		}
		echo '</form></div></div><div class="vap-customer-col"><div class="vap-customer-card"><h2>' . esc_html__('Services', 'vachr-appointments') . '</h2>';
		if ($services) {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Name', 'vachr-appointments') . '</th><th>' . esc_html__('Complexity', 'vachr-appointments') . '</th><th>' . esc_html__('Duration', 'vachr-appointments') . '</th><th>' . esc_html__('Price', 'vachr-appointments') . '</th><th>' . esc_html__('Status', 'vachr-appointments') . '</th></tr></thead><tbody>';
			foreach ($services as $svc) {
				$prices = [];
				foreach ($svc['prices'] as $cur => $price) $prices[] = number_format_i18n($price, 2) . ' ' . $cur;
				$name = '<a href="' . esc_url(self::url(self::SERVICES_PAGE, ['service_id' => $svc['id']])) . '">' . esc_html($svc['name']) . '</a>';
				echo '<tr' . ((int) $svc['id'] === (int) $s['id'] ? ' class="vap-customer-current"' : '') . '><td><strong>' . $name . '</strong></td><td>' . esc_html(Vachr_Appointment_Data::complexity_labels()[$svc['complexity']]) . '</td><td>' . (int) $svc['duration'] . ' min' . ((int) $svc['buffer_after'] ? ' + ' . (int) $svc['buffer_after'] : '') . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				echo '<td>' . esc_html(implode(', ', $prices)) . '</td><td>' . esc_html($svc['status'] === 'active' ? __('Active', 'vachr-appointments') : __('Inactive', 'vachr-appointments')) . '</td></tr>';
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__('No services yet.', 'vachr-appointments') . '</p>';
		}
		echo '</div></div></div></div>';
	}

	/* ------------------------------------------------------------------
	 * Reservations
	 * ---------------------------------------------------------------- */

	public static function page_bookings() {
		if (!current_user_can('manage_options')) return;
		global $wpdb;
		$t = self::t();
		$get = static function ($key) { return isset($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : ''; }; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$provider_id = (int) $get('provider_id');
		$service_id = (int) $get('service_id');
		$status = $get('status');
		$payment = $get('payment_status');
		$from = Vachr_Appointment_Util::valid_date($get('date_from')) ? $get('date_from') : '';
		$to = Vachr_Appointment_Util::valid_date($get('date_to')) ? $get('date_to') : '';
		$search = $get('s');

		echo '<div class="wrap"><h1>' . esc_html__('Appointment reservations', 'vachr-appointments') . '</h1>';
		self::notice();
		echo '<form method="get" style="margin:12px 0;display:flex;flex-wrap:wrap;gap:8px;align-items:center"><input type="hidden" name="page" value="' . esc_attr(self::BOOKINGS_PAGE) . '" />';
		echo '<select name="provider_id"><option value="0">' . esc_html__('All providers', 'vachr-appointments') . '</option>';
		foreach (Vachr_Appointment_Data::providers(false) as $pr) echo '<option value="' . (int) $pr['id'] . '"' . selected($provider_id, (int) $pr['id'], false) . '>' . esc_html($pr['name']) . '</option>';
		echo '</select><select name="service_id"><option value="0">' . esc_html__('All services', 'vachr-appointments') . '</option>';
		foreach (Vachr_Appointment_Data::services(false) as $sv) echo '<option value="' . (int) $sv['id'] . '"' . selected($service_id, (int) $sv['id'], false) . '>' . esc_html($sv['name']) . '</option>';
		echo '</select><select name="status"><option value="">' . esc_html__('Any status', 'vachr-appointments') . '</option>';
		$status_labels = ['awaiting_provider' => __('Awaiting provider approval', 'vachr-appointments'), 'pending' => __('Pending payment', 'vachr-appointments'), 'confirmed' => __('Confirmed', 'vachr-appointments'), 'restore_pending' => __('Awaiting customer confirmation', 'vachr-appointments'), 'cancelled' => __('Cancelled', 'vachr-appointments')];
		foreach ($status_labels as $st => $label) echo '<option value="' . esc_attr($st) . '"' . selected($status, $st, false) . '>' . esc_html($label) . '</option>';
		echo '</select><select name="payment_status"><option value="">' . esc_html__('Any payment', 'vachr-appointments') . '</option>';
		foreach (['none', 'unpaid', 'pending', 'partial', 'paid', 'failed'] as $st) echo '<option value="' . esc_attr($st) . '"' . selected($payment, $st, false) . '>' . esc_html($st) . '</option>';
		echo '</select> <input type="date" name="date_from" value="' . esc_attr($from) . '" /> – <input type="date" name="date_to" value="' . esc_attr($to) . '" />';
		echo '<input type="search" name="s" placeholder="' . esc_attr__('Name or email', 'vachr-appointments') . '" value="' . esc_attr($search) . '" />';
		echo '<button class="button">' . esc_html__('Filter', 'vachr-appointments') . '</button> <a class="button" href="' . esc_url(self::url(self::BOOKINGS_PAGE)) . '">' . esc_html__('Reset', 'vachr-appointments') . '</a></form>';

		$where = ['1=1'];
		if ($provider_id) $where[] = $wpdb->prepare('b.provider_id = %d', $provider_id);
		if ($service_id) $where[] = $wpdb->prepare('b.service_id = %d', $service_id);
		if (in_array($status, ['awaiting_provider', 'pending', 'confirmed', 'restore_pending', 'cancelled'], true)) $where[] = $wpdb->prepare('b.status = %s', $status);
		if ($payment !== '') $where[] = $wpdb->prepare('b.payment_status = %s', $payment);
		if ($from !== '') $where[] = $wpdb->prepare('b.appt_date >= %s', $from);
		if ($to !== '') $where[] = $wpdb->prepare('b.appt_date <= %s', $to);
		if ($search !== '') $where[] = $wpdb->prepare("CONCAT_WS(' ', b.customer_name, b.customer_lastname, b.customer_email) LIKE %s", '%' . $wpdb->esc_like($search) . '%');
		$rows = $wpdb->get_results("SELECT b.*, p.name AS provider_name FROM {$t['reservations']} b LEFT JOIN {$t['providers']} p ON p.id = b.provider_id WHERE " . implode(' AND ', $where) . ' ORDER BY b.appt_date DESC, b.start_time DESC LIMIT 500', ARRAY_A) ?: [];
		if (!$rows) {
			echo '<p>' . esc_html__('No reservations found.', 'vachr-appointments') . '</p></div>';
			return;
		}

		echo '<table class="widefat striped"><thead><tr><th>ID</th><th>' . esc_html__('Service', 'vachr-appointments') . '</th><th>' . esc_html__('Provider', 'vachr-appointments') . '</th><th>' . esc_html__('Date', 'vachr-appointments') . '</th><th>' . esc_html__('Time', 'vachr-appointments') . '</th><th>' . esc_html__('Customer', 'vachr-appointments') . '</th><th>' . esc_html__('Price', 'vachr-appointments') . '</th><th>' . esc_html__('Payment', 'vachr-appointments') . '</th><th>' . esc_html__('Status', 'vachr-appointments') . '</th><th></th></tr></thead><tbody>';
		foreach ($rows as $b) {
			$link = static function ($new_status, $label) use ($b) {
				$url = wp_nonce_url(admin_url('admin-post.php?action=vachr_appointment_booking_status&booking_id=' . (int) $b['id'] . '&status=' . $new_status), 'vachr_appointment_booking_status_' . (int) $b['id']);
				return '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
			};
			$actions = [];
			if (in_array($b['payment_status'], ['unpaid', 'pending', 'partial'], true)) $actions[] = $link('paid', __('Mark paid', 'vachr-appointments'));
			if ($b['status'] !== 'confirmed') $actions[] = $link('confirmed', __('Confirm', 'vachr-appointments'));
			if ($b['status'] !== 'cancelled') $actions[] = $link('cancelled', __('Cancel', 'vachr-appointments'));
			$actions[] = $link('delete', __('Delete', 'vachr-appointments'));
			if ((float) $b['total_price'] > 0) $actions[] = '<a href="' . esc_url(Vachr_Appointment_Booking::receipt_url((int) $b['id'])) . '" target="_blank" rel="noopener">' . esc_html__('Receipt', 'vachr-appointments') . '</a>';
			$details = [];
			if (!empty($b['overbooked'])) $details[] = '⚠ ' . __('Overbooked – refund or reschedule', 'vachr-appointments');
			if (!empty($b['cancelled_at'])) {
				$paid_amount = (float) ($b['deposit_amount'] ?? 0) > 0 ? (float) ($b['amount_paid'] ?? 0) : ($b['payment_status'] === 'paid' ? (float) $b['total_price'] : 0);
				$details[] = (!empty($b['deposit_expired']) ? __('Deposit payment deadline expired', 'vachr-appointments') : __('Cancelled by the customer', 'vachr-appointments')) . ': ' . ((float) $b['cancel_fee'] > 0
					? __('fee', 'vachr-appointments') . ' ' . number_format_i18n((float) $b['cancel_fee'], 2) . ' ' . $b['currency'] . ($paid_amount > 0 ? ' · ' . __('refund', 'vachr-appointments') . ' ' . number_format_i18n(max(0, $paid_amount - (float) $b['cancel_fee']), 2) . ' ' . $b['currency'] : '')
					: ($paid_amount > 0 ? __('full refund due', 'vachr-appointments') : __('no fee', 'vachr-appointments')));
			}
			if (!empty($b['is_overtime'])) $details[] = __('Overtime request', 'vachr-appointments');
			if ((float) ($b['overtime_fee'] ?? 0) > 0) $details[] = __('Overtime surcharge', 'vachr-appointments') . ': ' . number_format_i18n((float) $b['overtime_fee'], 2) . ' ' . $b['currency'];
			if ($b['note'] !== '') $details[] = __('Note', 'vachr-appointments') . ': ' . $b['note'];
			$provider_options = [];
			foreach (Vachr_Appointment_Data::offers_for_service((int) $b['service_id'], 0) as [$available_provider]) {
				$provider_options[(int) $available_provider['id']] = $available_provider['name'];
			}
			$provider_options[(int) $b['provider_id']] = (string) $b['provider_name'];
			$custom_fields = json_decode((string) ($b['custom_fields'] ?? ''), true);
			$edit_data = [
				'id' => (int) $b['id'], 'nonce' => wp_create_nonce('vachr_appointment_booking_edit_' . (int) $b['id']), 'provider' => (int) $b['provider_id'], 'service' => (int) $b['service_id'],
				'date' => $b['appt_date'], 'start' => substr($b['start_time'], 0, 5),
				'name' => (string) $b['customer_name'], 'lastname' => (string) $b['customer_lastname'],
				'email' => (string) $b['customer_email'], 'phone' => (string) $b['customer_phone'],
				'note' => (string) ($b['admin_note'] ?? ''), 'providers' => $provider_options,
				'custom_fields' => is_array($custom_fields) ? array_values($custom_fields) : [],
			];
			echo '<tr><td>' . (int) $b['id'] . '</td><td>' . esc_html($b['service_name']) . '</td><td>' . esc_html((string) $b['provider_name']) . '</td>';
			echo '<td>' . esc_html($b['appt_date']) . '</td><td>' . esc_html(substr($b['start_time'], 0, 5) . '–' . substr($b['end_time'], 0, 5)) . '</td>';
			echo '<td>' . esc_html(trim($b['customer_name'] . ' ' . $b['customer_lastname'])) . '<br /><small>' . esc_html($b['customer_email'] . ' ' . $b['customer_phone']) . '</small>' . (empty($b['customer_id']) ? '<br /><small><em>' . esc_html__('No customer record – link or complete the contact via Edit', 'vachr-appointments') . '</em></small>' : '') . '</td>';
			echo '<td>' . esc_html(number_format_i18n((float) $b['total_price'], 2) . ' ' . $b['currency']) . '</td>';
			echo '<td>' . esc_html(trim($b['payment_method'] . ' ' . $b['payment_status']));
			if ((float) ($b['deposit_amount'] ?? 0) > 0) echo '<br>' . esc_html__('Deposit', 'vachr-appointments') . ': ' . esc_html(number_format_i18n((float) $b['deposit_amount'], 2) . ' ' . $b['currency']) . '<br>' . esc_html__('Amount paid', 'vachr-appointments') . ': ' . esc_html(number_format_i18n((float) $b['amount_paid'], 2) . ' ' . $b['currency']);
			echo '</td>';
			if (!empty($b['admin_note'])) $details[] = __('Internal note', 'vachr-appointments') . ': ' . $b['admin_note'];
			$actions[] = '<button type="button" class="button-link" data-vap-booking-edit="' . esc_attr(wp_json_encode($edit_data)) . '">' . esc_html__('Edit', 'vachr-appointments') . '</button>';
			echo '<td>' . esc_html($status_labels[$b['status']] ?? $b['status']) . ($details ? '<br /><small>' . esc_html(implode(' · ', $details)) . '</small>' : '') . '</td><td>' . implode(' | ', $actions) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- links and data attributes escaped above.
		}
		echo '</tbody></table>';
		echo '<dialog class="vap-booking-dialog" data-vap-booking-dialog><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-vap-booking-form><input type="hidden" name="action" value="vachr_appointment_booking_edit" /><input type="hidden" name="_wpnonce" data-vap-nonce /><input type="hidden" name="booking_id" data-vap-id /><input type="hidden" name="appt_date" data-vap-date /><input type="hidden" name="start_time" data-vap-time />';
		echo '<h2 data-vap-title>' . esc_html__('Edit reservation', 'vachr-appointments') . '</h2><p><label>' . esc_html__('Provider', 'vachr-appointments') . '<select name="provider_id" data-vap-provider required></select></label></p>';
		echo '<div class="vap-booking-calendar" data-vap-calendar></div><div class="vap-booking-times" data-vap-times><p>' . esc_html__('Choose a date in the calendar.', 'vachr-appointments') . '</p></div>';
		echo '<fieldset class="vap-booking-link"><legend>' . esc_html__('Link to an existing customer', 'vachr-appointments') . '</legend><input type="search" data-vap-link-search placeholder="' . esc_attr__('Search by name, email or phone…', 'vachr-appointments') . '" /> <select name="link_customer_id" data-vap-link><option value="0">—</option></select><p class="description">' . esc_html__('Replaces the contact details below with the chosen customer. Leave empty to keep or complete the details below – a reservation with only a name stays without a customer record until an email is added.', 'vachr-appointments') . '</p></fieldset>';
		echo '<div class="vap-booking-contact"><label>' . esc_html__('First name', 'vachr-appointments') . '<input name="customer_name" data-vap-name required /></label><label>' . esc_html__('Last name', 'vachr-appointments') . '<input name="customer_lastname" data-vap-lastname /></label><label>' . esc_html__('Email', 'vachr-appointments') . '<input type="email" name="customer_email" data-vap-email /></label><label>' . esc_html__('Phone', 'vachr-appointments') . '<input name="customer_phone" data-vap-phone placeholder="+420777123456" title="' . esc_attr__('Include the country calling code, for example +420.', 'vachr-appointments') . '" /></label><label class="vap-booking-note">' . esc_html__('Internal note', 'vachr-appointments') . '<textarea name="admin_note" data-vap-note rows="3"></textarea></label></div>';
		echo '<fieldset class="vap-booking-custom-fields"><legend>' . esc_html__('Custom fields', 'vachr-appointments') . '</legend><div data-vap-custom-fields></div><input type="hidden" name="custom_fields" data-vap-custom-fields-json value="[]" /><button type="button" class="button" data-vap-add-field>' . esc_html__('Add field', 'vachr-appointments') . '</button></fieldset>';
		echo '<p class="vap-booking-dialog__actions"><button type="button" class="button" data-vap-close>' . esc_html__('Close', 'vachr-appointments') . '</button> <button type="submit" class="button button-primary">' . esc_html__('Save changes', 'vachr-appointments') . '</button></p></form></dialog></div>';
	}

	/** Searchable customer directory with an individual contact card and reservation history. */
	public static function page_customers() {
		if (!current_user_can('manage_options')) return;
		global $wpdb;
		$t = self::t();
		$customer_id = isset($_GET['customer_id']) ? absint($_GET['customer_id']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$show_archived = !empty($_GET['show_archived']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="wrap"><h1>' . esc_html__('Customers', 'vachr-appointments') . '</h1>';
		$notice = isset($_GET['notice']) ? sanitize_key(wp_unslash($_GET['notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice_messages = [
			'customer_saved' => __('Customer saved.', 'vachr-appointments'),
			'customer_archived' => __('Customer archived.', 'vachr-appointments'),
			'customer_restored' => __('Customer restored.', 'vachr-appointments'),
			'customer_save_error' => __('Could not save the customer. Check the email, phone with country calling code, and contact time ranges.', 'vachr-appointments'),
		];
		if (isset($notice_messages[$notice])) echo '<div class="notice ' . ($notice === 'customer_save_error' ? 'notice-error' : 'notice-success') . ' is-dismissible"><p>' . esc_html($notice_messages[$notice]) . '</p></div>';
		if ($customer_id) {
			$customer = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['customers']} WHERE id = %d", $customer_id), ARRAY_A);
			if (!$customer) {
				echo '<p>' . esc_html__('Customer not found.', 'vachr-appointments') . '</p><p><a class="button" href="' . esc_url(self::url(self::CUSTOMERS_PAGE)) . '">' . esc_html__('Back to customers', 'vachr-appointments') . '</a></p></div>';
				return;
			}
			$providers = $wpdb->get_results($wpdb->prepare(
				"SELECT cp.priority, p.id AS provider_id, p.name AS provider_name FROM {$t['customer_providers']} cp LEFT JOIN {$t['providers']} p ON p.id = cp.provider_id WHERE cp.customer_id = %d ORDER BY cp.priority ASC, cp.created_at ASC",
				$customer_id
			), ARRAY_A) ?: [];
			$contact_windows = $wpdb->get_results($wpdb->prepare(
				"SELECT weekday, start_time, end_time FROM {$t['customer_contact_windows']} WHERE customer_id = %d ORDER BY weekday ASC, start_time ASC",
				$customer_id
			), ARRAY_A) ?: [];
			$now = current_time('mysql');
			$upcoming_reservations = $wpdb->get_results($wpdb->prepare(
				"SELECT id, service_name, appt_date, start_time, status, attendance, visit_note, total_price, currency FROM {$t['reservations']} WHERE customer_id = %d AND CONCAT(appt_date, ' ', start_time) >= %s ORDER BY appt_date ASC, start_time ASC",
				$customer_id,
				$now
			), ARRAY_A) ?: [];
			$past_reservations = $wpdb->get_results($wpdb->prepare(
				"SELECT id, service_name, appt_date, start_time, status, attendance, visit_note, total_price, currency FROM {$t['reservations']} WHERE customer_id = %d AND CONCAT(appt_date, ' ', start_time) < %s ORDER BY appt_date DESC, start_time DESC",
				$customer_id,
				$now
			), ARRAY_A) ?: [];
			$back_args = array_filter(['s' => $search, 'show_archived' => $show_archived ? 1 : null]);
			if (!empty($customer['archived_at'])) echo '<div class="notice notice-warning inline"><p>' . esc_html__('Archived customer', 'vachr-appointments') . '</p></div>';
			$is_archived = !empty($customer['archived_at']);
			$archive_label = $is_archived ? __('Restore customer', 'vachr-appointments') : __('Archive customer', 'vachr-appointments');
			$archive_confirm = $is_archived ? __('Restore this customer?', 'vachr-appointments') : __('Archive this customer?', 'vachr-appointments');
			echo '<div class="vap-customer-toolbar"><a class="vap-customer-back" href="' . esc_url(self::url(self::CUSTOMERS_PAGE, $back_args)) . '">‹ ' . esc_html__('Back to customers', 'vachr-appointments') . '</a><button type="submit" form="vap-customer-form" class="button button-primary">' . esc_html__('Save customer', 'vachr-appointments') . '</button>';
			echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="vap-customer-archive-form" onsubmit="return confirm(' . esc_attr(wp_json_encode($archive_confirm)) . ');"><input type="hidden" name="action" value="vachr_appointment_customer_archive" /><input type="hidden" name="customer_id" value="' . (int) $customer_id . '" /><input type="hidden" name="archived" value="' . ($is_archived ? '0' : '1') . '" />';
			wp_nonce_field('vachr_appointment_customer_archive_' . $customer_id);
			echo '<button type="submit" class="button vap-customer-icon-button" title="' . esc_attr($archive_label) . '" aria-label="' . esc_attr($archive_label) . '"><span class="dashicons ' . ($is_archived ? 'dashicons-undo' : 'dashicons-archive') . '" aria-hidden="true"></span></button></form></div>';
			echo '<div class="vap-customer-layout"><div class="vap-customer-col"><div class="vap-customer-card">';
			echo '<h2>' . esc_html__('Contact card', 'vachr-appointments') . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="vap-customer-form" class="vap-customer-form" onsubmit="return confirm(' . esc_attr(wp_json_encode(__('Save changes to this customer?', 'vachr-appointments'))) . ');"><input type="hidden" name="action" value="vachr_appointment_customer_save" /><input type="hidden" name="customer_id" value="' . (int) $customer_id . '" />';
			wp_nonce_field('vachr_appointment_customer_save_' . $customer_id);
			echo '<table class="form-table" role="presentation"><tbody>';
			echo '<tr><th><label for="vap-customer-first-name">' . esc_html__('First name', 'vachr-appointments') . '</label></th><td><input id="vap-customer-first-name" class="regular-text" name="first_name" value="' . esc_attr($customer['first_name']) . '" required maxlength="190" /></td></tr>';
			echo '<tr><th><label for="vap-customer-last-name">' . esc_html__('Last name', 'vachr-appointments') . '</label></th><td><input id="vap-customer-last-name" class="regular-text" name="last_name" value="' . esc_attr($customer['last_name']) . '" required maxlength="190" /></td></tr>';
			echo '<tr><th><label for="vap-customer-email">' . esc_html__('Email', 'vachr-appointments') . '</label></th><td><input id="vap-customer-email" type="email" class="regular-text" name="email" value="' . esc_attr($customer['email']) . '" required maxlength="190" /></td></tr>';
			echo '<tr><th><label for="vap-customer-phone">' . esc_html__('Phone', 'vachr-appointments') . '</label></th><td><input id="vap-customer-phone" type="tel" class="regular-text" name="phone" value="' . esc_attr($customer['phone']) . '" maxlength="64" placeholder="+420777123456" /><p class="description">' . esc_html__('Include the country calling code, for example +420.', 'vachr-appointments') . '</p></td></tr>';
			echo '<tr><th><label for="vap-customer-external-id">' . esc_html__('External system ID', 'vachr-appointments') . '</label></th><td><input id="vap-customer-external-id" class="regular-text" name="external_id" value="' . esc_attr($customer['external_id']) . '" maxlength="190" /></td></tr>';
			$ratings = [
				'cooperation' => [__('Cooperation', 'vachr-appointments'), ['' => __('Not assessed', 'vachr-appointments'), 'difficult' => __('Difficult cooperation', 'vachr-appointments'), 'normal' => __('Normal cooperation', 'vachr-appointments'), 'excellent' => __('Excellent cooperation', 'vachr-appointments')]],
				'reliability' => [__('Reliability (manual assessment)', 'vachr-appointments'), ['' => __('Not assessed', 'vachr-appointments'), 'unreliable' => __('Unreliable', 'vachr-appointments'), 'normal' => __('Normal reliability', 'vachr-appointments'), 'reliable' => __('Reliable', 'vachr-appointments')]],
			];
			foreach ($ratings as $field => [$label, $options]) {
				echo '<tr><th><label for="vap-customer-' . esc_attr($field) . '">' . esc_html($label) . '</label></th><td><select id="vap-customer-' . esc_attr($field) . '" name="' . esc_attr($field) . '">';
				foreach ($options as $value => $option_label) echo '<option value="' . esc_attr($value) . '"' . selected($customer[$field], $value, false) . '>' . esc_html($option_label) . '</option>';
				echo '</select></td></tr>';
			}
			echo '<tr><th>' . esc_html__('Reservation statistics', 'vachr-appointments') . '</th><td>' . esc_html(sprintf(__('Past reservations: %1$d; cancelled reservations: %2$d. Attendance can be recorded by staff; reasons for cancellation are not tracked.', 'vachr-appointments'), count($past_reservations), count(array_filter(array_merge($past_reservations, $upcoming_reservations), static function ($reservation) { return $reservation['status'] === 'cancelled'; })))) . '</td></tr>';
			echo '<tr><th><label for="vap-customer-street">' . esc_html__('Street', 'vachr-appointments') . '</label></th><td><input id="vap-customer-street" class="regular-text" name="street" value="' . esc_attr($customer['street']) . '" maxlength="190" /></td></tr>';
			echo '<tr><th><label for="vap-customer-country">' . esc_html__('Country', 'vachr-appointments') . '</label></th><td><select id="vap-customer-country" name="country"><option value="">—</option>';
			$country_names = Vachr_Appointment_Countries::all();
			if ($customer['country'] !== '' && !isset($country_names[$customer['country']])) echo '<option value="' . esc_attr($customer['country']) . '" selected>' . esc_html($customer['country']) . '</option>';
			foreach ($country_names as $code => $country_name) echo '<option value="' . esc_attr($code) . '"' . selected($customer['country'], $code, false) . '>' . esc_html($country_name) . '</option>';
			echo '</select></td></tr>';
			echo '<tr><th><label for="vap-customer-language">' . esc_html__('Language', 'vachr-appointments') . '</label></th><td><select id="vap-customer-language" name="language"><option value="">—</option>';
			foreach (Vachr_Appointment_Util::languages() as $code) echo '<option value="' . esc_attr($code) . '"' . selected($customer['language'], $code, false) . '>' . esc_html(Vachr_Appointment_Countries::language_name($code)) . '</option>';
			echo '</select></td></tr>';
			echo '<tr><th><label for="vap-customer-additional-info">' . esc_html__('Additional information', 'vachr-appointments') . '</label></th><td><textarea id="vap-customer-additional-info" class="large-text" rows="5" name="additional_info" maxlength="4000">' . esc_textarea((string) ($customer['additional_info'] ?? '')) . '</textarea></td></tr>';
			echo '<tr><th>' . esc_html__('Reservation priority', 'vachr-appointments') . '</th><td><input type="hidden" name="urgent_patient" value="0"><label><input type="checkbox" name="urgent_patient" value="1"' . checked(!empty($customer['urgent_patient']), true, false) . '> ' . esc_html__('Urgent reservation', 'vachr-appointments') . '</label><p class="description">' . esc_html__('When this client is waiting for an available time, they are contacted before other people on the waiting list and have at least 60 minutes to confirm.', 'vachr-appointments') . '</p></td></tr>';
			echo '</tbody></table>';
			$all_providers = Vachr_Appointment_Data::providers(false);
			$provider_select = static function ($name, $selected) use ($all_providers) {
				$html = '<select name="' . esc_attr($name) . '">';
				if (!$selected) $html .= '<option value="0">' . esc_html__('— Choose provider —', 'vachr-appointments') . '</option>';
				foreach ($all_providers as $pid => $pr) $html .= '<option value="' . (int) $pid . '"' . selected((int) $selected, (int) $pid, false) . '>' . esc_html($pr['name']) . '</option>';
				return $html . '</select>';
			};
			echo '<h3>' . esc_html__('Preferred providers', 'vachr-appointments') . '</h3><p class="description">' . esc_html__('The first provider is the most preferred. Change a provider with the dropdown, set the order with the number, or tick Remove.', 'vachr-appointments') . '</p>';
			echo '<table class="widefat striped" style="max-width:560px"><thead><tr><th>' . esc_html__('Order', 'vachr-appointments') . '</th><th>' . esc_html__('Provider', 'vachr-appointments') . '</th><th>' . esc_html__('Remove', 'vachr-appointments') . '</th></tr></thead><tbody>';
			$row_index = 0;
			foreach ($providers as $provider) {
				if (!isset($all_providers[(int) $provider['provider_id']])) continue;
				echo '<tr><td><input type="number" class="small-text" min="1" name="preferred[' . (int) $row_index . '][order]" value="' . ($row_index + 1) . '" /></td><td>' . $provider_select('preferred[' . (int) $row_index . '][provider_id]', (int) $provider['provider_id']) . '</td><td><input type="checkbox" name="preferred[' . (int) $row_index . '][remove]" value="1" /></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper.
				$row_index++;
			}
			echo '<tr><td><input type="number" class="small-text" min="1" name="preferred[' . (int) $row_index . '][order]" value="' . ($row_index + 1) . '" /></td><td>' . $provider_select('preferred[' . (int) $row_index . '][provider_id]', 0) . '</td><td><em>' . esc_html__('Add provider', 'vachr-appointments') . '</em></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</tbody></table><h3>' . esc_html__('Contact availability', 'vachr-appointments') . '</h3><p class="description">' . esc_html__('Choose the days and time ranges when it is appropriate to contact this customer. With no ranges, there is no restriction.', 'vachr-appointments') . ' ' . esc_html__('Times use the WordPress site timezone.', 'vachr-appointments') . '</p>';
			echo '<table class="widefat striped vap-customer-contact-windows" data-vap-contact-windows data-next-index="' . count($contact_windows) . '"><thead><tr><th>' . esc_html__('Day', 'vachr-appointments') . '</th><th>' . esc_html__('Start time', 'vachr-appointments') . '</th><th>' . esc_html__('End time', 'vachr-appointments') . '</th><th></th></tr></thead><tbody data-vap-contact-window-list>';
			$weekdays = self::weekday_labels();
			$render_window = static function ($index, array $window = []) use ($weekdays) {
				$selected_day = (int) ($window['weekday'] ?? 1);
				echo '<tr><td><select name="contact_windows[' . (int) $index . '][weekday]">';
				foreach ($weekdays as $day => $label) echo '<option value="' . (int) $day . '"' . selected($selected_day, (int) $day, false) . '>' . esc_html($label) . '</option>';
				echo '</select></td><td><input type="time" name="contact_windows[' . (int) $index . '][start]" value="' . esc_attr(isset($window['start_time']) ? substr($window['start_time'], 0, 5) : '') . '" required /></td><td><input type="time" name="contact_windows[' . (int) $index . '][end]" value="' . esc_attr(isset($window['end_time']) ? substr($window['end_time'], 0, 5) : '') . '" required /></td><td><button type="button" class="button-link-delete" data-vap-remove-contact-window>' . esc_html__('Remove', 'vachr-appointments') . '</button></td></tr>';
			};
			foreach ($contact_windows as $index => $window) $render_window($index, $window);
			echo '</tbody></table><p><button type="button" class="button" data-vap-add-contact-window>' . esc_html__('Add time range', 'vachr-appointments') . '</button></p>';
			echo '</form>';
			echo '</div></div><div class="vap-customer-col">';
			$render_reservations = static function ($reservations, $empty_message) {
				if (!$reservations) {
					echo '<p>' . esc_html($empty_message) . '</p>';
					return;
				}
				$attendance_labels = ['' => __('Not recorded', 'vachr-appointments'), 'on_time' => __('Arrived on time', 'vachr-appointments'), 'late' => __('Arrived late', 'vachr-appointments'), 'no_show' => __('Did not attend', 'vachr-appointments'), 'excused' => __('Absence excused', 'vachr-appointments')];
				echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Reservation', 'vachr-appointments') . '</th><th>' . esc_html__('Service', 'vachr-appointments') . '</th><th>' . esc_html__('Date', 'vachr-appointments') . '</th><th>' . esc_html__('Time', 'vachr-appointments') . '</th><th>' . esc_html__('Status', 'vachr-appointments') . '</th><th>' . esc_html__('Attendance', 'vachr-appointments') . '</th><th>' . esc_html__('Internal visit note', 'vachr-appointments') . '</th><th>' . esc_html__('Price', 'vachr-appointments') . '</th></tr></thead><tbody>';
				foreach ($reservations as $reservation) {
					echo '<tr><td>#' . (int) $reservation['id'] . '</td><td>' . esc_html($reservation['service_name']) . '</td><td>' . esc_html($reservation['appt_date']) . '</td><td>' . esc_html(substr($reservation['start_time'], 0, 5)) . '</td><td>' . esc_html($reservation['status']) . '</td><td>' . esc_html($attendance_labels[$reservation['attendance']] ?? $attendance_labels['']) . '</td><td style="white-space:pre-wrap">' . esc_html((string) $reservation['visit_note']) . '</td><td>' . esc_html(number_format_i18n((float) $reservation['total_price'], 2) . ' ' . $reservation['currency']) . '</td></tr>';
				}
				echo '</tbody></table>';
			};
			// Waiting list entries are matched by email because waiting people have no customer record until they book.
			$waiting = $wpdb->get_results($wpdb->prepare(
				"SELECT w.id, w.service_id, w.provider_id, w.anytime, w.status, w.created_at, w.reservation_id FROM {$t['waitlist']} w WHERE w.email = %s ORDER BY w.created_at DESC, w.id DESC",
				$customer['email']
			), ARRAY_A) ?: [];
			echo '<div class="vap-customer-card">';
			echo '<h2>' . esc_html__('Upcoming reservations', 'vachr-appointments') . '</h2>';
			$render_reservations($upcoming_reservations, __('No upcoming reservations found for this customer.', 'vachr-appointments'));
			echo '</div>';
			echo '<div class="vap-customer-card">';
			echo '<h2>' . esc_html__('Waiting list', 'vachr-appointments') . '</h2>';
			if (!$waiting) {
				echo '<p>' . esc_html__('This customer is not on any waiting list.', 'vachr-appointments') . '</p>';
			} else {
				$wait_services = Vachr_Appointment_Data::services(false);
				$wait_providers = Vachr_Appointment_Data::providers(false);
				$wait_labels = ['waiting' => __('Waiting', 'vachr-appointments'), 'booked' => __('Booked', 'vachr-appointments'), 'cancelled' => __('Cancelled', 'vachr-appointments'), 'expired' => __('Expired', 'vachr-appointments')];
				echo '<table class="widefat striped"><thead><tr><th>#</th><th>' . esc_html__('Service', 'vachr-appointments') . '</th><th>' . esc_html__('Provider', 'vachr-appointments') . '</th><th>' . esc_html__('Waiting for', 'vachr-appointments') . '</th><th>' . esc_html__('Status', 'vachr-appointments') . '</th><th>' . esc_html__('Created', 'vachr-appointments') . '</th></tr></thead><tbody>';
				foreach ($waiting as $w) {
					$wanted = [];
					if (!empty($w['anytime'])) $wanted[] = esc_html__('Any time', 'vachr-appointments');
					foreach ($wpdb->get_results($wpdb->prepare("SELECT appt_date, start_time FROM {$t['waitlist_slots']} WHERE waitlist_id = %d ORDER BY appt_date, start_time", (int) $w['id']), ARRAY_A) ?: [] as $slot) $wanted[] = esc_html($slot['appt_date'] . ' ' . substr($slot['start_time'], 0, 5));
					$status = esc_html($wait_labels[$w['status']] ?? $w['status']);
					if ($w['status'] === 'booked' && $w['reservation_id']) $status .= ' (#' . (int) $w['reservation_id'] . ')';
					echo '<tr><td>' . (int) $w['id'] . '</td><td>' . esc_html($wait_services[(int) $w['service_id']]['name'] ?? '#' . (int) $w['service_id']) . '</td><td>' . esc_html((int) $w['provider_id'] ? ($wait_providers[(int) $w['provider_id']]['name'] ?? '#' . (int) $w['provider_id']) : __('Anyone', 'vachr-appointments')) . '</td><td>' . implode('<br>', $wanted) . '</td><td>' . $status . '</td><td>' . esc_html($w['created_at']) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				}
				echo '</tbody></table>';
			}
			echo '</div>';
			echo '<div class="vap-customer-card">';
			echo '<h2>' . esc_html__('Reservation history', 'vachr-appointments') . '</h2>';
			$render_reservations($past_reservations, __('No past reservations found for this customer.', 'vachr-appointments'));
			echo '</div>';
			echo '</div></div></div>';
			return;
		}

		$where = $show_archived ? 'c.archived_at IS NOT NULL' : 'c.archived_at IS NULL';
		$params = [current_time('mysql')];
		if ($search !== '') {
			$like = '%' . $wpdb->esc_like($search) . '%';
			$phone_search = preg_replace('/[^\d+]/', '', $search);
			if (strpos($phone_search, '00') === 0) $phone_search = '+' . substr($phone_search, 2);
			$phone_like = '%' . $wpdb->esc_like($phone_search) . '%';
			$where .= ' AND (first_name LIKE %s OR last_name LIKE %s OR email LIKE %s OR phone LIKE %s OR external_id LIKE %s)';
			array_push($params, $like, $like, $like, preg_match('/^[\d\s+()-]+$/', $search) ? $phone_like : $like, $like);
		}
		$sql = "SELECT c.id, c.first_name, c.last_name, c.email, c.phone, COUNT(r.id) AS reservation_count, MAX(CASE WHEN CONCAT(r.appt_date, ' ', r.start_time) < %s THEN r.appt_date ELSE NULL END) AS last_appointment FROM {$t['customers']} c LEFT JOIN {$t['reservations']} r ON r.customer_id = c.id WHERE {$where} GROUP BY c.id ORDER BY c.last_name ASC, c.first_name ASC LIMIT 500";
		$rows = $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
		$rows = $rows ?: [];
		echo '<form method="get" style="margin:12px 0"><input type="hidden" name="page" value="' . esc_attr(self::CUSTOMERS_PAGE) . '" />' . ($show_archived ? '<input type="hidden" name="show_archived" value="1" />' : '') . '<input type="search" name="s" placeholder="' . esc_attr(__('Name, email or phone', 'vachr-appointments') . ' / ' . __('External system ID', 'vachr-appointments')) . '" value="' . esc_attr($search) . '" /> <button class="button">' . esc_html__('Search customers', 'vachr-appointments') . '</button> <a class="button" href="' . esc_url(self::url(self::CUSTOMERS_PAGE, array_filter(['s' => $search, 'show_archived' => $show_archived ? null : 1]))) . '">' . esc_html($show_archived ? __('Show active customers', 'vachr-appointments') : __('Show archived customers', 'vachr-appointments')) . '</a></form>';
		if (!$rows) {
			echo '<p>' . esc_html__('No customers found.', 'vachr-appointments') . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Name', 'vachr-appointments') . '</th><th>' . esc_html__('Email', 'vachr-appointments') . '</th><th>' . esc_html__('Phone', 'vachr-appointments') . '</th><th>' . esc_html__('Reservations', 'vachr-appointments') . '</th><th>' . esc_html__('Last appointment', 'vachr-appointments') . '</th></tr></thead><tbody>';
		foreach ($rows as $row) {
			$url = self::url(self::CUSTOMERS_PAGE, array_filter(['customer_id' => (int) $row['id'], 's' => $search, 'show_archived' => $show_archived ? 1 : null]));
			echo '<tr><td><strong><a href="' . esc_url($url) . '">' . esc_html(trim($row['first_name'] . ' ' . $row['last_name'])) . '</a></strong></td><td>' . esc_html($row['email']) . '</td><td>' . esc_html($row['phone']) . '</td><td>' . (int) $row['reservation_count'] . '</td><td>' . esc_html($row['last_appointment'] ?: '—') . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
// phpcs:enable

Vachr_Appointment_Admin::init();
