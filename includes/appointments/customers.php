<?php
/**
 * Appointment customers and their provider preferences.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

// Appointment data lives in plugin-owned tables and must be read and written immediately.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

class Vachr_Appointment_Customers {
	/** Find a customer by normalized email or create the customer record. */
	/** Optional $extra (country, street, language) only overwrites stored values when a non-empty value is given. */
	public static function find_or_create($first_name, $last_name, $email, $phone = '', array $extra = [], $update_existing = true) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$email = strtolower(trim(sanitize_email((string) $email)));
		if (!is_email($email) || strlen($email) > 190) return 0;
		$first_name = mb_substr(sanitize_text_field((string) $first_name), 0, 190);
		$last_name = mb_substr(sanitize_text_field((string) $last_name), 0, 190);
		// Phones are stored as "+" and digits only so they can be matched to customers later.
		$raw_phone = sanitize_text_field((string) $phone);
		$phone = Vachr_Appointment_Countries::normalize_phone($raw_phone);
		if ($phone === null) return 0;
		$country = Vachr_Appointment_Countries::sanitize($extra['country'] ?? '');
		$street = mb_substr(sanitize_text_field((string) ($extra['street'] ?? '')), 0, 190);
		$language = Vachr_Appointment_Util::lang_code($extra['language'] ?? '');

		// The unique email key and upsert make concurrent reservations converge on one customer.
		$customers_table = esc_sql($t['customers']);
		$updates = $update_existing ? ", first_name = VALUES(first_name), last_name = VALUES(last_name), phone = IF(VALUES(phone) = '', phone, VALUES(phone)), country = IF(VALUES(country) = '', country, VALUES(country)), street = IF(VALUES(street) = '', street, VALUES(street)), language = IF(VALUES(language) = '', language, VALUES(language)), archived_at = NULL" : '';
		$saved = $wpdb->query($wpdb->prepare(
			"INSERT INTO {$customers_table} (first_name, last_name, email, phone, country, street, language) VALUES (%s, %s, %s, %s, %s, %s, %s)
			ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)" . $updates,
			$first_name,
			$last_name,
			$email,
			$phone,
			$country,
			$street,
			$language
		)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared upsert into the plugin's fixed internal table.
		if ($saved === false) return 0;
		$customer_id = (int) $wpdb->insert_id;

		return $customer_id;
	}

	public static function get($id) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$table = esc_sql($t['customers']);
		return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", (int) $id), ARRAY_A) ?: null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Customer detail is read from the plugin's fixed internal table.
	}

	/** Active customers whose name, email or phone contains every word of the query. */
	public static function search($query, $limit = 20) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$query = trim((string) $query);
		$where = ['archived_at IS NULL'];
		$values = [];
		if (preg_match('/^[\d\s+()-]{3,}$/', $query)) {
			// Phones are stored as "+" and digits only, so a typed number is matched without spaces and punctuation.
			$where[] = '(phone LIKE %s OR external_id LIKE %s)';
			$phone_query = preg_replace('/[^\d+]/', '', $query);
			if (strpos($phone_query, '00') === 0) $phone_query = '+' . substr($phone_query, 2);
			$values[] = '%' . $wpdb->esc_like($phone_query) . '%';
			$values[] = '%' . $wpdb->esc_like($query) . '%';
		} else {
			foreach (array_slice(preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY), 0, 5) as $word) {
				$where[] = "CONCAT_WS(' ', first_name, last_name, email, phone, external_id) LIKE %s";
				$values[] = '%' . $wpdb->esc_like($word) . '%';
			}
		}
		$table = esc_sql($t['customers']);
		$safe_limit = max(1, min(50, (int) $limit));
		$values[] = $safe_limit;
		return $wpdb->get_results(
			// $where contains fixed SQL fragments; all user-provided search terms and the limit are prepared below.
			$wpdb->prepare("SELECT id, first_name, last_name, email, phone, external_id FROM {$table} WHERE " . implode(' AND ', $where) . " ORDER BY last_name ASC, first_name ASC LIMIT %d", ...$values), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic clauses contain only fixed SQL fragments; their values are placeholders passed to prepare().
			ARRAY_A
		) ?: []; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Search is prepared and queries the plugin's fixed internal table.
	}

	/** Attach a reservation to a customer record and copy the customer's contact details onto it. */
	public static function assign_reservation($reservation_id, $customer_id) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$customer = self::get($customer_id);
		$reservation = Vachr_Appointment_Booking::reservation($reservation_id);
		if (!$customer || !$reservation) return false;
		$saved = $wpdb->update($t['reservations'], [
			'customer_id' => (int) $customer['id'],
			'customer_name' => $customer['first_name'],
			'customer_lastname' => $customer['last_name'],
			'customer_email' => $customer['email'],
			'customer_phone' => $customer['phone'],
		], ['id' => (int) $reservation['id']]);
		if ($saved === false) return false;
		self::link_provider((int) $customer['id'], (int) $reservation['provider_id']);
		return true;
	}

	/** Link a customer to a provider, assigning new providers a lower preference than existing ones. */
	public static function link_provider($customer_id, $provider_id) {
		global $wpdb;
		$t = Vachr_Appointment_DB::tables();
		$customer_id = (int) $customer_id;
		$provider_id = (int) $provider_id;
		if (!$customer_id || !$provider_id) return false;

		$lock = 'vachr_appointment_customer_' . $customer_id;
		if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) return false;
		try {
			$table = esc_sql($t['customer_providers']);
			$saved = $wpdb->query($wpdb->prepare(
				"INSERT IGNORE INTO {$table} (customer_id, provider_id, priority)
				SELECT %d, %d, COALESCE(MAX(priority) + 1, 0) FROM {$table} WHERE customer_id = %d",
				$customer_id,
				$provider_id,
				$customer_id
			)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared write to the plugin's fixed internal table.
			return $saved !== false;
		} finally {
			$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
	}
}
