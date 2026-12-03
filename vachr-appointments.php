<?php
/**
 * Plugin Name: Vachr Appointments - Free Appointment Booking with PayPal & Stripe
 * Description: Free appointment booking, no Pro version: unlimited providers, PayPal, Stripe & Mollie, bank QR payments, waiting list, invoices, reception desk.
 * Version: 1.3.12
 * Author: chuckumi
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: vachr-appointments
 *
 * @package Vachr Appointments
 */

if (!defined('ABSPATH')) exit;

define('VACHR_APPOINTMENTS_VERSION', '1.3.12');
define('VACHR_APPOINTMENTS_PLUGIN_FILE', __FILE__);
define('VACHR_APPOINTMENTS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('VACHR_APPOINTMENTS_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once VACHR_APPOINTMENTS_PLUGIN_DIR . 'includes/appointments/loader.php';

register_activation_hook(__FILE__, ['Vachr_Appointment_DB', 'migrate']);
register_deactivation_hook(__FILE__, ['Vachr_Appointment_Email_Payment_Import', 'deactivate']);
register_deactivation_hook(__FILE__, ['Vachr_Appointment_Waitlist', 'deactivate']);
