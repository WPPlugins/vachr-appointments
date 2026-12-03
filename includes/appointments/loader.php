<?php
/**
 * Appointments module bootstrap (hairdressers, pedicure, massages, other services with a provider's own calendar).
 *
 * The module is self-contained: its own tables (Vachr_Appointment_DB), license, admin pages, REST routes and shortcode.
 * Appointment tables, settings, payment callbacks and security challenge are self-contained.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/countries.php';
require_once __DIR__ . '/customers.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/pay-by-square.php';
require_once __DIR__ . '/payment-qr.php';
require_once __DIR__ . '/deposit-rules.php';
require_once __DIR__ . '/captcha.php';
require_once __DIR__ . '/webhooks.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/email-payment-import.php';
require_once __DIR__ . '/data.php';
require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/delay.php';
require_once __DIR__ . '/ics.php';
require_once __DIR__ . '/booking.php';
require_once __DIR__ . '/cancellation.php';
require_once __DIR__ . '/portal.php';
require_once __DIR__ . '/customer-login.php';
require_once __DIR__ . '/booking-verification.php';
require_once __DIR__ . '/waitlist.php';
require_once __DIR__ . '/deposit-payments.php';
Vachr_Appointment_Deposit_Payments::init();
require_once __DIR__ . '/frontend.php';
require_once __DIR__ . '/staff.php';
require_once __DIR__ . '/desk.php';
require_once __DIR__ . '/waiting-room.php';
require_once __DIR__ . '/block.php';
require_once __DIR__ . '/elementor.php';
require_once __DIR__ . '/page-wizard.php';
require_once __DIR__ . '/admin.php';

add_action('plugins_loaded', ['Vachr_Appointment_DB', 'maybe_migrate']);
add_action('admin_notices', ['Vachr_Appointment_DB', 'migration_notice']);
add_action('vachr_appointment_payment_event', ['Vachr_Appointment_Booking', 'handle_payment_event'], 10, 5);
add_action('plugins_loaded', static function () {
	if (get_option('vachr_appointments_legacy_license_cleanup_done')) return;
	foreach (['vachr_appointment_license_key', 'vachr_appointment_license_status', 'vachr_appointment_license_checked_at', 'vachr_appointment_license_last_attempt'] as $option) {
		delete_option($option);
	}
	add_option('vachr_appointments_legacy_license_cleanup_done', 1, '', false);
}, 20);
// Keep loading the plugin's bundled catalogs from /languages for sites that do not install WordPress language packs.
add_action('init', static function () {
	// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Needed for the translation catalogs shipped with this plugin.
	load_plugin_textdomain('vachr-appointments', false, dirname(plugin_basename(VACHR_APPOINTMENTS_PLUGIN_FILE)) . '/languages');
});

/** Use bundled strings when an older WordPress.org language pack lacks them. */
function vachr_appointments_bundled_translation($translation, $text, $domain, $context = null) {
	if ($domain !== 'vachr-appointments') return $translation;
	$missing = $translation === $text || $translation === '';
	$lost_brand = false;
	foreach (['Stripe', 'PayPal', 'Mollie'] as $brand) {
		if (stripos($text, $brand) !== false && stripos($translation, $brand) === false) {
			$lost_brand = true;
			break;
		}
	}
	if (!$missing && !$lost_brand) return $translation;
	$locale = apply_filters('plugin_locale', determine_locale(), $domain);
	if (!is_string($locale) || !preg_match('/^[a-zA-Z0-9_@-]+$/', $locale)) return $translation;
	static $catalogs = [];
	if (!array_key_exists($locale, $catalogs)) {
		$file = VACHR_APPOINTMENTS_PLUGIN_DIR . 'languages/vachr-appointments-' . $locale . '.mo';
		$catalog = new MO();
		$catalogs[$locale] = is_readable($file) && $catalog->import_from_file($file) ? $catalog : null;
	}
	if (!$catalogs[$locale]) return $translation;
	$fallback = $catalogs[$locale]->translate($text, $context);
	return $fallback !== $text && $fallback !== '' ? $fallback : $translation;
}
add_filter('gettext', 'vachr_appointments_bundled_translation', 10, 3);
add_filter('gettext_with_context', static function ($translation, $text, $context, $domain) {
	return vachr_appointments_bundled_translation($translation, $text, $domain, $context);
}, 10, 4);
