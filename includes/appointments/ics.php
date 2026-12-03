<?php
/**
 * Calendar export (iCalendar / ICS) of a provider, and the place where events of an external calendar block the provider.
 *
 * Output (no Google Cloud project or OAuth needed):
 *  - a secret per-provider feed URL that Google Calendar (Other calendars > From URL), Apple Calendar or Outlook can subscribe to,
 *  - an "Add to Google Calendar" link for a single reservation (used in the confirmation email).
 * Google refreshes subscribed feeds only every several hours, so the feed is an overview, not a live mirror.
 *
 * Input (prepared): external_busy rows block the provider through Vachr_Appointment_Engine::busy().
 * Nothing fills that table yet; an importer (e.g. the secret iCal address of a Google calendar) only has to write rows with source + uid.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

// Custom tables, queried directly on purpose.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
class Vachr_Appointment_ICS {
	const QUERY_VAR = 'vachr_appointment_ics';
	const REGENERATE_ACTION = 'vachr_appointment_ics_regenerate';
	const PAST_DAYS = 60;

	public static function init() {
		add_action('init', [__CLASS__, 'maybe_serve'], 1);
		add_action('admin_post_' . self::REGENERATE_ACTION, [__CLASS__, 'handle_regenerate']);
	}

	/* ------------------------------------------------------------------
	 * Secret feed token
	 * ---------------------------------------------------------------- */

	/** The provider's secret feed token; created on first use. */
	public static function token($provider_id) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$token = (string) $wpdb->get_var($wpdb->prepare("SELECT ics_token FROM {$t['providers']} WHERE id = %d", (int) $provider_id));
		if (strlen($token) === 32) return $token;
		return self::regenerate((int) $provider_id);
	}

	/** Replaces the token, which makes the previous feed URL stop working. */
	public static function regenerate($provider_id) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$token = wp_generate_password(32, false, false);
		$wpdb->update($t['providers'], ['ics_token' => $token], ['id' => (int) $provider_id]);
		return $token;
	}

	public static function feed_url($provider_id) {
		return add_query_arg([self::QUERY_VAR => (int) $provider_id, 'token' => self::token($provider_id)], home_url('/'));
	}

	public static function handle_regenerate() {
		$id = isset($_GET['provider_id']) ? (int) $_GET['provider_id'] : 0;
		check_admin_referer(self::REGENERATE_ACTION . '_' . $id);
		if (!current_user_can('manage_options') || !$id) wp_die(esc_html__('You are not allowed to do this.', 'vachr-appointments'), '', ['response' => 403]);
		self::regenerate($id);
		wp_safe_redirect(add_query_arg(['page' => Vachr_Appointment_Admin::EDIT_PAGE, 'provider_id' => $id, 'notice' => 'saved'], admin_url('admin.php')));
		exit;
	}

	/* ------------------------------------------------------------------
	 * Feed
	 * ---------------------------------------------------------------- */

	public static function maybe_serve() {
		// The secret token is the credential here, so there is no nonce.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if (!isset($_GET[self::QUERY_VAR])) return;
		$provider_id = (int) $_GET[self::QUERY_VAR];
		$token = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$stored = (string) $wpdb->get_var($wpdb->prepare("SELECT ics_token FROM {$t['providers']} WHERE id = %d AND status <> 'archived'", $provider_id));
		if ($provider_id < 1 || strlen($stored) !== 32 || !hash_equals($stored, $token)) {
			status_header(404);
			nocache_headers();
			exit;
		}
		$provider = Vachr_Appointment_Data::get_provider($provider_id);
		if (!$provider) {
			status_header(404);
			exit;
		}
		nocache_headers();
		header('Content-Type: text/calendar; charset=utf-8');
		header('Content-Disposition: inline; filename="provider-' . $provider_id . '.ics"');
		echo self::feed($provider); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- iCalendar text, escaped by esc_text().
		exit;
	}

	/** The whole calendar of a provider: reservations from the last PAST_DAYS days on, without cancelled ones. */
	public static function feed(array $provider) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$from = (new DateTimeImmutable('now', wp_timezone()))->modify('-' . self::PAST_DAYS . ' days')->format('Y-m-d');
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT * FROM {$t['reservations']}
			 WHERE provider_id = %d AND appt_date >= %s AND status IN ('pending', 'confirmed')
			 AND NOT (status = 'pending' AND ((deposit_amount > 0 AND deposit_expires_at IS NOT NULL AND deposit_expires_at <= UTC_TIMESTAMP()) OR (deposit_amount = 0 AND payment_method = 'online' AND created_at < (NOW() - INTERVAL %d SECOND))))
			 ORDER BY appt_date, start_time, id",
			(int) $provider['id'], $from, Vachr_Appointment_Engine::HOLD_SECONDS
		), ARRAY_A) ?: [];

		$lines = [
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Vachr Appointments//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . self::esc_text($provider['name']),
			'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
			'X-PUBLISHED-TTL:PT1H',
		];
		$stamp = gmdate('Ymd\THis\Z');
		foreach ($rows as $b) {
			$range = self::utc_range($b);
			if (!$range) continue;
			$name = trim($b['customer_name'] . ' ' . $b['customer_lastname']);
			$description = array_filter([
				$name,
				$b['customer_phone'],
				$b['customer_email'],
				$b['note'],
				/* translators: %d: reservation number */
				sprintf(__('Reservation #%d', 'vachr-appointments'), $b['id']),
			], 'strlen');
			$event = [
				'BEGIN:VEVENT',
				'UID:' . self::uid($b),
				'DTSTAMP:' . $stamp,
				'DTSTART:' . $range[0],
				'DTEND:' . $range[1],
				'SUMMARY:' . self::esc_text(trim($b['service_name'] . ($name !== '' ? ' – ' . $name : ''))),
				'DESCRIPTION:' . self::esc_text(implode("\n", $description)),
				'STATUS:' . ($b['status'] === 'confirmed' ? 'CONFIRMED' : 'TENTATIVE'),
				'TRANSP:OPAQUE',
				'END:VEVENT',
			];
			array_push($lines, ...$event);
		}
		$lines[] = 'END:VCALENDAR';
		return implode("\r\n", array_map([__CLASS__, 'fold'], $lines)) . "\r\n";
	}

	/** Stable event id, so a changed reservation updates its event instead of adding another one. */
	public static function uid(array $b) {
		$host = wp_parse_url(home_url(), PHP_URL_HOST) ?: 'localhost';
		return 'reservation-' . (int) $b['id'] . '@' . $host;
	}

	/** [start, end] of a reservation as UTC iCalendar timestamps, or null when its date or time is invalid. */
	private static function utc_range(array $b) {
		$tz = wp_timezone();
		$utc = new DateTimeZone('UTC');
		$start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $b['appt_date'] . ' ' . substr($b['start_time'] . ':00', 0, 8), $tz);
		$end = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $b['appt_date'] . ' ' . substr($b['end_time'] . ':00', 0, 8), $tz);
		if (!$start || !$end) return null;
		if ($end <= $start) $end = $end->modify('+1 day');
		return [$start->setTimezone($utc)->format('Ymd\THis\Z'), $end->setTimezone($utc)->format('Ymd\THis\Z')];
	}

	private static function esc_text($text) {
		$text = str_replace(["\r\n", "\r"], "\n", (string) $text);
		return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $text);
	}

	/** Folds a content line to 75 octets, never splitting a multibyte character. */
	private static function fold($line) {
		if (strlen($line) <= 75) return $line;
		$out = '';
		$chunk = '';
		$limit = 75;
		foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
			if (strlen($chunk) + strlen($char) > $limit) {
				$out .= $chunk . "\r\n ";
				$chunk = '';
				$limit = 74; // the leading space of a continuation line counts as well
			}
			$chunk .= $char;
		}
		return $out . $chunk;
	}

	/* ------------------------------------------------------------------
	 * "Add to Google Calendar" link
	 * ---------------------------------------------------------------- */

	public static function google_link(array $b, array $provider, $provider_name = '') {
		$range = self::utc_range($b);
		if (!$range) return '';
		$provider_name = $provider_name !== '' ? $provider_name : $provider['name'];
		return add_query_arg([
			'action' => 'TEMPLATE',
			'text' => trim($b['service_name'] . ' – ' . $provider_name, ' –'),
			'dates' => $range[0] . '/' . $range[1],
			/* translators: %d: reservation number */
			'details' => sprintf(__('Reservation #%d', 'vachr-appointments'), $b['id']),
		], 'https://calendar.google.com/calendar/render');
	}

	/* ------------------------------------------------------------------
	 * External events that block a provider (input side, prepared)
	 * ---------------------------------------------------------------- */

	/** Blocked intervals per date for Vachr_Appointment_Engine::busy(): [ymd => [[from, to], ...]] in minutes. */
	public static function external_blocks($provider_id, $from, $to) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT appt_date, start_minute, end_minute FROM {$t['external_busy']} WHERE provider_id = %d AND appt_date BETWEEN %s AND %s",
			(int) $provider_id, $from, $to
		), ARRAY_A) ?: [];
		$out = [];
		foreach ($rows as $r) {
			if ((int) $r['end_minute'] > (int) $r['start_minute']) $out[$r['appt_date']][] = [(int) $r['start_minute'], (int) $r['end_minute']];
		}
		return $out;
	}
}
// phpcs:enable
Vachr_Appointment_ICS::init();
