<?php
/**
 * Database layer of the appointments module (hairdressers, pedicure, massages...).
 *
 * Owns every vachr_appointment_* table and its schema version, so the module can be split into its own plugin.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

// Schema management uses direct SQL on purpose.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
class Vachr_Appointment_DB {
	const SCHEMA_OPTION = 'vachr_appointment_schema';
	const SCHEMA_VERSION = '37';
	const MIGRATION_ERROR_OPTION = 'vachr_appointment_schema_error';

	public static function tables() {
		global $wpdb;
		$p = $wpdb->prefix;
		return [
			'providers' => $p . 'vachr_appointment_providers',
			'services' => $p . 'vachr_appointment_services',
			'service_prices' => $p . 'vachr_appointment_service_prices',
			'provider_services' => $p . 'vachr_appointment_provider_services',
			'provider_service_prices' => $p . 'vachr_appointment_provider_service_prices',
			'hours' => $p . 'vachr_appointment_hours',
			'customers' => $p . 'vachr_appointment_customers',
			'customer_providers' => $p . 'vachr_appointment_customer_providers',
			'customer_contact_windows' => $p . 'vachr_appointment_customer_contact_windows',
			'reservations' => $p . 'vachr_appointment_reservations',
			'payment_transactions' => $p . 'vachr_appointment_payment_transactions',
			'email_payment_messages' => $p . 'vachr_appointment_email_payment_messages',
			'waitlist' => $p . 'vachr_appointment_waitlist',
			'waitlist_slots' => $p . 'vachr_appointment_waitlist_slots',
			'waitlist_offers' => $p . 'vachr_appointment_waitlist_offers',
			'delays' => $p . 'vachr_appointment_delays',
				'external_busy' => $p . 'vachr_appointment_external_busy',
		];
	}

	public static function maybe_migrate() {
		if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) self::migrate();
	}

	/** Check every declared table and column before recording a successful migration. */
	private static function schema_ready(array $statements) {
		global $wpdb;
		foreach ($statements as $sql) {
			if (!preg_match('/^CREATE TABLE\s+(\S+)\s*\(/i', $sql, $table)) return false;
			$columns = [];
			foreach (preg_split('/\R/', $sql) as $line) {
				if (preg_match('/^\s*([a-z_][a-z0-9_]*)\s+(?:BIGINT|TINYINT|SMALLINT|INT|VARCHAR|CHAR|TEXT|LONGTEXT|DATETIME|DATE|TIME|DECIMAL)\b/i', $line, $match)) $columns[] = $match[1];
			}
			$actual = $wpdb->get_col('SHOW COLUMNS FROM `' . str_replace('`', '``', $table[1]) . '`');
			if (!empty($wpdb->last_error) || !is_array($actual) || array_diff($columns, $actual)) return false;
		}
		return true;
	}

	public static function migration_notice() {
		if (!current_user_can('manage_options') || !get_option(self::MIGRATION_ERROR_OPTION)) return;
		echo '<div class="notice notice-error"><p>' . esc_html__('Vachr Appointments could not update its database. Booking availability may be unavailable. Check the database permissions and server error log, then reload this page to retry.', 'vachr-appointments') . '</p></div>';
	}

	public static function migrate() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		global $wpdb;
		$previous_version = (string) get_option(self::SCHEMA_OPTION, '0');
		$charset = $wpdb->get_charset_collate();
		$t = self::tables();
		$sql = [];

		// A provider is a person with their own calendar. mode = fixed (listed start times) or free (any start inside working hours).
		// gap_minutes is the minimum pause kept after every reservation of this provider.
		$sql[] = "CREATE TABLE {$t['providers']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(190) NOT NULL DEFAULT '',
			bio TEXT NULL,
			photo_url VARCHAR(500) NOT NULL DEFAULT '',
			link_url VARCHAR(500) NOT NULL DEFAULT '',
			email VARCHAR(190) NOT NULL DEFAULT '',
			phone VARCHAR(64) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			registered_only TINYINT(1) NOT NULL DEFAULT 0,
			allowed_complexities TEXT NULL,
			complexity_patterns TEXT NULL,
			mode VARCHAR(10) NOT NULL DEFAULT 'free',
			step_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 15,
			gap_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			min_notice_hours SMALLINT UNSIGNED NOT NULL DEFAULT 2,
			max_advance_days SMALLINT UNSIGNED NOT NULL DEFAULT 90,
			closed_dates TEXT NULL,
			require_confirmation TINYINT(1) NOT NULL DEFAULT 0,
			overtime_enabled TINYINT(1) NOT NULL DEFAULT 0,
			overtime_slots TEXT NULL,
			overtime_fees TEXT NULL,
			overtime_mode VARCHAR(20) NOT NULL DEFAULT 'standard',
			overtime_max_gap SMALLINT UNSIGNED NOT NULL DEFAULT 30,
			payment_methods VARCHAR(40) NOT NULL DEFAULT 'online,bank,cash',
			bank_accounts LONGTEXT NULL,
			online_payment LONGTEXT NULL,
			i18n LONGTEXT NULL,
			ics_token CHAR(32) NOT NULL DEFAULT '',
			sort_order INT NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY status (status)
		) $charset;";

		// A service (haircut, hair colouring, pedicure...). Its time window limits when it can be performed.
		$sql[] = "CREATE TABLE {$t['services']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(190) NOT NULL DEFAULT '',
			description TEXT NULL,
			complexity VARCHAR(20) NOT NULL DEFAULT 'medium',
			duration SMALLINT UNSIGNED NOT NULL DEFAULT 60,
			buffer_after SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			time_from TIME NULL,
			time_to TIME NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			registered_only TINYINT(1) NOT NULL DEFAULT 0,
			waitlist_enabled TINYINT(1) NOT NULL DEFAULT 1,
			custom_field_keys TEXT NULL,
			i18n LONGTEXT NULL,
			sort_order INT NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY sort_order (sort_order)
		) $charset;";

		$sql[] = "CREATE TABLE {$t['service_prices']} (
			service_id BIGINT UNSIGNED NOT NULL,
			currency CHAR(3) NOT NULL,
			price DECIMAL(10,2) NOT NULL DEFAULT 0,
			PRIMARY KEY  (service_id, currency)
		) $charset;";

		// Services a provider performs; NULL columns inherit the service values.
		$sql[] = "CREATE TABLE {$t['provider_services']} (
			provider_id BIGINT UNSIGNED NOT NULL,
			service_id BIGINT UNSIGNED NOT NULL,
			duration SMALLINT UNSIGNED NULL,
			time_from TIME NULL,
			time_to TIME NULL,
			weekdays VARCHAR(20) NULL,
			PRIMARY KEY  (provider_id, service_id),
			KEY service_id (service_id)
		) $charset;";

		$sql[] = "CREATE TABLE {$t['provider_service_prices']} (
			provider_id BIGINT UNSIGNED NOT NULL,
			service_id BIGINT UNSIGNED NOT NULL,
			currency CHAR(3) NOT NULL,
			price DECIMAL(10,2) NOT NULL DEFAULT 0,
			PRIMARY KEY  (provider_id, service_id, currency)
		) $charset;";

		// Weekly schedule of a provider: working ranges (kind = range, free mode) or fixed start times (kind = start, end_time NULL).
		$sql[] = "CREATE TABLE {$t['hours']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			provider_id BIGINT UNSIGNED NOT NULL,
			weekday TINYINT UNSIGNED NOT NULL,
			kind VARCHAR(10) NOT NULL DEFAULT 'range',
			start_time TIME NOT NULL,
			end_time TIME NULL,
			break_start TIME NULL,
			break_end TIME NULL,
			PRIMARY KEY  (id),
			KEY provider_day (provider_id, weekday)
		) $charset;";

		$sql[] = "CREATE TABLE {$t['customers']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			first_name VARCHAR(190) NOT NULL DEFAULT '',
			last_name VARCHAR(190) NOT NULL DEFAULT '',
			email VARCHAR(190) NOT NULL DEFAULT '',
			phone VARCHAR(64) NOT NULL DEFAULT '',
			external_id VARCHAR(190) NOT NULL DEFAULT '',
			cooperation VARCHAR(32) NOT NULL DEFAULT '',
			reliability VARCHAR(32) NOT NULL DEFAULT '',
			country VARCHAR(100) NOT NULL DEFAULT '',
			street VARCHAR(190) NOT NULL DEFAULT '',
			language VARCHAR(10) NOT NULL DEFAULT '',
			additional_info TEXT NULL,
			urgent_patient TINYINT(1) NOT NULL DEFAULT 0,
			archived_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email),
			KEY phone (phone),
			KEY external_id (external_id)
		) $charset;";

		$sql[] = "CREATE TABLE {$t['customer_contact_windows']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			customer_id BIGINT UNSIGNED NOT NULL,
			weekday TINYINT UNSIGNED NOT NULL,
			start_time TIME NOT NULL,
			end_time TIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY customer_window (customer_id, weekday, start_time, end_time),
			KEY customer_weekday (customer_id, weekday)
		) $charset;";

		$sql[] = "CREATE TABLE {$t['customer_providers']} (
			customer_id BIGINT UNSIGNED NOT NULL,
			provider_id BIGINT UNSIGNED NOT NULL,
			priority INT NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (customer_id, provider_id),
			KEY customer_priority (customer_id, priority),
			KEY provider_id (provider_id)
		) $charset;";

		// buffer_minutes is the pause kept after the reservation (service cleanup + provider gap), snapshotted at booking time.
		$sql[] = "CREATE TABLE {$t['reservations']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			customer_id BIGINT UNSIGNED NULL,
			provider_id BIGINT UNSIGNED NOT NULL,
			service_id BIGINT UNSIGNED NOT NULL,
			service_name VARCHAR(190) NOT NULL DEFAULT '',
			appt_date DATE NOT NULL,
			start_time TIME NOT NULL,
			end_time TIME NOT NULL,
			buffer_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			attendance VARCHAR(20) NOT NULL DEFAULT '',
			visit_note TEXT NULL,
			is_overtime TINYINT(1) NOT NULL DEFAULT 0,
			approval_token_hash CHAR(64) NULL,
			language VARCHAR(10) NOT NULL DEFAULT '',
			customer_name VARCHAR(190) NULL,
			customer_lastname VARCHAR(190) NULL,
			customer_email VARCHAR(190) NULL,
			customer_phone VARCHAR(64) NULL,
			note TEXT NULL,
			admin_note TEXT NULL,
			custom_fields LONGTEXT NULL,
			total_price DECIMAL(10,2) NOT NULL DEFAULT 0,
			deposit_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
			amount_paid DECIMAL(10,2) NOT NULL DEFAULT 0,
			deposit_expires_at DATETIME NULL,
			deposit_hold_minutes INT UNSIGNED NOT NULL DEFAULT 0,
			deposit_expired TINYINT(1) NOT NULL DEFAULT 0,
			overtime_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
			currency CHAR(3) NOT NULL DEFAULT 'EUR',
			payment_method VARCHAR(20) NOT NULL DEFAULT '',
			payment_status VARCHAR(20) NOT NULL DEFAULT 'none',
			payment_ref VARCHAR(190) NULL,
			paid_at DATETIME NULL,
			overbooked TINYINT(1) NOT NULL DEFAULT 0,
			cancelled_at DATETIME NULL,
			cancel_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
			restore_status VARCHAR(20) NULL,
			restore_expires_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY provider_day (provider_id, appt_date),
			KEY service_id (service_id),
			KEY customer_id (customer_id),
			KEY status (status),
			KEY customer_email (customer_email),
			KEY appt_date (appt_date),
			KEY deposit_expires_at (deposit_expires_at),
			KEY restore_expires_at (restore_expires_at)
		) $charset;";

		$sql[] = "CREATE TABLE {$t['payment_transactions']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			reservation_id BIGINT UNSIGNED NOT NULL,
			transaction_key CHAR(64) NOT NULL,
			amount DECIMAL(10,2) NOT NULL,
			currency CHAR(3) NOT NULL,
			reference VARCHAR(190) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY transaction_key (transaction_key),
			KEY reservation_id (reservation_id)
		) $charset;";

		$sql[] = "CREATE TABLE {$t['email_payment_messages']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			message_key CHAR(64) NOT NULL,
			mailbox_uid BIGINT UNSIGNED NULL,
			message_date DATETIME NULL,
			sender VARCHAR(190) NOT NULL DEFAULT '',
			subject VARCHAR(255) NOT NULL DEFAULT '',
			parsed_reference VARCHAR(190) NOT NULL DEFAULT '',
			parsed_amount DECIMAL(10,2) NULL,
			parsed_currency CHAR(3) NOT NULL DEFAULT '',
			reservation_id BIGINT UNSIGNED NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'unmatched',
			details VARCHAR(255) NOT NULL DEFAULT '',
			processed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY message_key (message_key),
			KEY reservation_id (reservation_id),
			KEY processed_at (processed_at)
		) $charset;";

		// Waiting list: a person waits for specific occupied start times (waitlist_slots) or for any time (anytime = 1).
		// provider_id 0 means anyone within provider_ids (empty = all). status = waiting, booked, cancelled or expired.
		$sql[] = "CREATE TABLE {$t['waitlist']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			service_id BIGINT UNSIGNED NOT NULL,
			provider_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			provider_ids TEXT NULL,
			registered_customer TINYINT(1) NOT NULL DEFAULT 0,
			anytime TINYINT(1) NOT NULL DEFAULT 0,
			first_name VARCHAR(190) NOT NULL DEFAULT '',
			last_name VARCHAR(190) NOT NULL DEFAULT '',
			email VARCHAR(190) NOT NULL DEFAULT '',
			phone VARCHAR(64) NOT NULL DEFAULT '',
			country VARCHAR(100) NOT NULL DEFAULT '',
			street VARCHAR(190) NOT NULL DEFAULT '',
			customer_language VARCHAR(10) NOT NULL DEFAULT '',
			note TEXT NULL,
			custom_fields LONGTEXT NULL,
			language VARCHAR(10) NOT NULL DEFAULT '',
			return_url VARCHAR(500) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'waiting',
			reservation_id BIGINT UNSIGNED NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			expires_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY service_status (service_id, status),
			KEY email (email)
		) $charset;";

		$sql[] = "CREATE TABLE {$t['waitlist_slots']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			waitlist_id BIGINT UNSIGNED NOT NULL,
			appt_date DATE NOT NULL,
			start_time TIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY entry_slot (waitlist_id, appt_date, start_time),
			KEY slot (appt_date, start_time)
		) $charset;";

		// One notification of a freed start time. status = sent, confirmed, declined, expired or taken (someone else got the time).
		$sql[] = "CREATE TABLE {$t['waitlist_offers']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			waitlist_id BIGINT UNSIGNED NOT NULL,
			provider_id BIGINT UNSIGNED NOT NULL,
			appt_date DATE NOT NULL,
			start_time TIME NOT NULL,
			token_hash CHAR(64) NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'sent',
			sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			expires_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY entry_slot (waitlist_id, provider_id, appt_date, start_time),
			KEY slot (provider_id, appt_date, start_time, status),
			KEY status_expires (status, expires_at)
		) $charset;";

		// A provider's delay of a day: the next "minutes" from minute-of-day "from_minute" are blocked (see delay.php).
		$sql[] = "CREATE TABLE {$t['delays']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			provider_id BIGINT UNSIGNED NOT NULL,
			appt_date DATE NOT NULL,
			from_minute SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY provider_day (provider_id, appt_date)
		) $charset;";

		// Time of a provider blocked by an event of an external calendar (Google Calendar, iCal import). Times are minutes from midnight.
		// source identifies the feed, uid the event inside it, so a re-import can replace exactly its own rows.
		$sql[] = "CREATE TABLE {$t['external_busy']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			provider_id BIGINT UNSIGNED NOT NULL,
			source VARCHAR(20) NOT NULL DEFAULT 'ical',
			uid VARCHAR(190) NOT NULL DEFAULT '',
			appt_date DATE NOT NULL,
			start_minute SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			end_minute SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY provider_day (provider_id, appt_date),
			KEY source_uid (provider_id, source, uid)
		) $charset;";

		foreach ($sql as $q) {
			dbDelta($q);
		}
		if (!self::schema_ready($sql)) {
			error_log('Vachr Appointments: database migration did not create all required tables and columns.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational database error, without customer data.
			update_option(self::MIGRATION_ERROR_OPTION, 1, false);
			return false;
		}

		// Strip spaces and punctuation from stored customer phones ("+420 777 123 456" -> "+420777123456").
		if (version_compare($previous_version, '13', '<')) {
			foreach ($wpdb->get_results("SELECT id, phone FROM {$t['customers']} WHERE phone <> ''", ARRAY_A) ?: [] as $row) {
				$clean = Vachr_Appointment_Countries::normalize_phone($row['phone']);
				if ($clean !== null && $clean !== '' && $clean !== $row['phone']) $wpdb->update($t['customers'], ['phone' => $clean], ['id' => (int) $row['id']]);
			}
		}

		// Existing reservations become customer records too. Iterating in booking order
		// preserves the first provider as the customer's initial preference.
		if (version_compare($previous_version, '9', '<')) {
			$reservations = $wpdb->get_results("SELECT id, provider_id, customer_name, customer_lastname, customer_email, customer_phone FROM {$t['reservations']} WHERE customer_email <> '' ORDER BY id ASC", ARRAY_A) ?: [];
			foreach ($reservations as $reservation) {
				$customer_id = Vachr_Appointment_Customers::find_or_create(
					$reservation['customer_name'],
					$reservation['customer_lastname'],
					$reservation['customer_email'],
					Vachr_Appointment_Countries::normalize_phone($reservation['customer_phone']) ?? ''
				);
				if ($customer_id) {
					// Preserve legacy numbers that cannot be converted without guessing a country.
					if (Vachr_Appointment_Countries::normalize_phone($reservation['customer_phone']) === null) {
						$legacy_phone = mb_substr(sanitize_text_field((string) $reservation['customer_phone']), 0, 64);
						$wpdb->query($wpdb->prepare("UPDATE {$t['customers']} SET phone = %s WHERE id = %d AND phone = ''", $legacy_phone, $customer_id));
					}
					$wpdb->update($t['reservations'], ['customer_id' => $customer_id], ['id' => (int) $reservation['id']]);
					Vachr_Appointment_Customers::link_provider($customer_id, (int) $reservation['provider_id']);
				}
			}
		}
		update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION);
		delete_option(self::MIGRATION_ERROR_OPTION);
		return true;
	}
}
// phpcs:enable
