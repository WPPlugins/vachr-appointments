<?php
/**
 * Public appointment form: [vachr_appointment_form provider="1,3" service="2,4" language="cs" currency="CZK"]
 * All attributes are optional; provider and service restrict the offer, language and currency override the visitor's defaults.
 *
 * @package Vachr Short-Term Rental Reservations
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Frontend {
	public static function init() {
		add_shortcode('vachr_appointment_form', [__CLASS__, 'shortcode']);
		add_action('wp_enqueue_scripts', [__CLASS__, 'register_assets']);
	}

	public static function register_assets() {
		$css = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments.css';
		$js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments.js';
		wp_register_style('vachr-appointment-tom-select', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/vendor/tom-select/tom-select.default.min.css', [], '2.6.1');
		wp_register_script('vachr-appointment-tom-select', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/vendor/tom-select/tom-select.complete.min.js', [], '2.6.1', true);
		wp_register_style('vachr-appointments', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments.css', ['vachr-appointment-tom-select'], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($css));
		wp_register_script('vachr-appointments', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments.js', ['vachr-appointment-tom-select'], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($js), true);
		Vachr_Appointment_Payment_QR::register_assets();
	}

	private static function strings() {
		return [
			'customerBook' => __('Book an appointment', 'vachr-appointments'),
			'customerNoServices' => __('No services are available. Sign in to see services for existing customers.', 'vachr-appointments'),
			'customerSignIn' => __('Sign in', 'vachr-appointments'),
			'customerSendLink' => __('Send sign-in link', 'vachr-appointments'),
			'customerSend' => __('Send', 'vachr-appointments'),
			'customerLinkSent' => __('If this email belongs to a customer, we will send a sign-in link.', 'vachr-appointments'),
			'customerCodeSent' => __('If this email belongs to a customer, we will send a PIN and sign-in link.', 'vachr-appointments'),
			'customerPin' => __('PIN code', 'vachr-appointments'),
			'customerPinInvalid' => __('The PIN is invalid or expired. Please check it or request a new one.', 'vachr-appointments'),
			'bookingVerifySent' => __('Enter the six-digit code sent to your email. The time is not held until your reservation is complete.', 'vachr-appointments'),
			'bookingVerifyButton' => __('Verify and reserve', 'vachr-appointments'),
			'bookingVerifyRetry' => __('Send a new code', 'vachr-appointments'),
			'bookingVerifyError' => __('The verification code could not be sent. Please try again later.', 'vachr-appointments'),
			'customerMailUnavailable' => __('The sign-in email could not be sent. Please try again later or contact us.', 'vachr-appointments'),
			'customerRateLimited' => __('Please wait a moment before requesting another sign-in link.', 'vachr-appointments'),
			'customerSignedIn' => __('Signed in as', 'vachr-appointments'),
			'customerLogout' => __('Sign out', 'vachr-appointments'),
			'customerReservations' => __('Your reservations', 'vachr-appointments'),
			'customerNoReservations' => __('No reservations found.', 'vachr-appointments'),
			'customerError' => __('Unable to connect. Please try again.', 'vachr-appointments'),
			'prev' => __('Previous month', 'vachr-appointments'),
			'next' => __('Next month', 'vachr-appointments'),
			'pickService' => __('1. Choose a service', 'vachr-appointments'),
			'pickProvider' => __('2. Choose who will serve you', 'vachr-appointments'),
			'anyProvider' => __('Anyone available', 'vachr-appointments'),
			'providerLabel' => __('Your provider', 'vachr-appointments'),
			'chooseProviderAtTime' => __('Choose a provider for this time', 'vachr-appointments'),
			'providerUnavailable' => __('Not available', 'vachr-appointments'),
			'occupiedTime' => __('Booked', 'vachr-appointments'),
			'breakTime' => __('Break', 'vachr-appointments'),
			'pickDay' => __('3. Choose a day', 'vachr-appointments'),
			/* translators: 1: provider name, 2: delay in minutes */
			'delayNotice' => __('%1$s is running about %2$d minutes late today. Times right now are blocked; a visit today may start later than booked.', 'vachr-appointments'),
			'overtimeDay' => __('Overtime times are available on this day', 'vachr-appointments'),
			'overtime' => __('Overtime', 'vachr-appointments'),
			'overtimeApproval' => __('This is an overtime appointment. The provider must approve your request before it is confirmed.', 'vachr-appointments'),
			// translators: %s is the overtime surcharge amount, including its currency.
			'overtimeApprovalPaid' => __('This overtime appointment has a surcharge of %s and needs provider approval before confirmation.', 'vachr-appointments'),
			'overtimeSurcharge' => __('Overtime surcharge', 'vachr-appointments'),
			'pickTime' => __('4. Choose a time', 'vachr-appointments'),
			'yourDetails' => __('5. Your details', 'vachr-appointments'),
			'minutes' => __('min', 'vachr-appointments'),
			'noTimes' => __('No free times on this day.', 'vachr-appointments'),
			'full' => __('fully booked', 'vachr-appointments'),
			'firstName' => __('First name', 'vachr-appointments'),
			'lastName' => __('Last name', 'vachr-appointments'),
			'email' => __('Email', 'vachr-appointments'),
			'phone' => __('Phone', 'vachr-appointments'),
			'phonePrefix' => __('Country calling code', 'vachr-appointments'),
			'phoneCustom' => __('Other (custom)', 'vachr-appointments'),
			'search' => __('Search…', 'vachr-appointments'),
			'chooseCountry' => __('Choose a country', 'vachr-appointments'),
			'country' => __('Country', 'vachr-appointments'),
			'street' => __('Street', 'vachr-appointments'),
			'customerLanguage' => __('Language', 'vachr-appointments'),
			'note' => __('Note', 'vachr-appointments'),
			'consent' => __('I agree with the processing of my personal data for the purpose of this reservation.', 'vachr-appointments'),
			'total' => __('Price', 'vachr-appointments'),
			'submit' => __('Reserve', 'vachr-appointments'),
			'loading' => __('Loading…', 'vachr-appointments'),
			'payment' => __('Payment method', 'vachr-appointments'),
			'methods' => [
				'online' => __('Pay online by card', 'vachr-appointments'),
				'bank' => __('Bank transfer', 'vachr-appointments'),
				'cash' => __('Cash on the spot', 'vachr-appointments'),
			],
			'redirecting' => __('Redirecting to the payment gateway…', 'vachr-appointments'),
			'bankIntro' => __('Please pay by bank transfer:', 'vachr-appointments'),
			'bankReference' => __('Payment reference', 'vachr-appointments'),
			'bankQr' => __('Bank transfer (QR)', 'vachr-appointments'),
			'paymentSuccess' => __('Thank you! Your payment is being processed and your reservation will be confirmed by email shortly.', 'vachr-appointments'),
			'paymentCancel' => __('The payment was cancelled. Your time is held for a short while; you can choose a time and try again.', 'vachr-appointments'),
			'waitTitle' => __('Waiting list', 'vachr-appointments'),
			'waitIntro' => __('This time is booked. Select it to join the waiting list. If it becomes available, we will email you a link to confirm the reservation.', 'vachr-appointments'),
			'waitInfo' => __('We will email you a link to confirm the reservation if one of the selected times becomes free. You can select more taken times in the calendar above.', 'vachr-appointments'),
			'waitNone' => __('There are no free times this month.', 'vachr-appointments'),
			'waitAnytime' => __('Notify me when any time becomes free', 'vachr-appointments'),
			'waitSelect' => __('Waiting list', 'vachr-appointments'),
			'waitSelected' => __('✓ Watching', 'vachr-appointments'),
			'waitChosen' => __('Times you are waiting for', 'vachr-appointments'),
			'waitRemove' => __('Remove', 'vachr-appointments'),
			'waitContinue' => __('Continue to the waiting list', 'vachr-appointments'),
			'waitLimit' => __('You cannot wait for more times.', 'vachr-appointments'),
			'waitAnyTimeSummary' => __('Any free time', 'vachr-appointments'),
			'waitingFor' => __('Waiting for', 'vachr-appointments'),
			'waitSubmit' => __('Join the waiting list', 'vachr-appointments'),
			'waitJoined' => __('You are on the waiting list. If one of the times becomes free, we will email you a link to confirm it. A confirmation of your waiting list entry was sent to your email.', 'vachr-appointments'),
			'success' => __('Thank you! Your reservation is confirmed. A confirmation was sent to your email.', 'vachr-appointments'),
			'awaitingApproval' => __('Your reservation request was sent to the provider. You will receive an email after it is reviewed.', 'vachr-appointments'),
			'depositPending' => __('Your reservation is held while we wait for the deposit. Pay by the deadline to confirm it.', 'vachr-appointments'),
			'depositAmount' => __('Deposit', 'vachr-appointments'),
			'depositDeadline' => __('Deposit payment deadline', 'vachr-appointments'),
			'depositPortal' => __('Open reservation and payment details', 'vachr-appointments'),
			'depositMailFailed' => __('The payment email could not be sent. Save the reservation link below or contact us.', 'vachr-appointments'),
			'errors' => [
				'customer_sign_in_required' => __('Sign in with the email used for this reservation to book this service or provider.', 'vachr-appointments'),
				'captcha_invalid' => __('The security answer is wrong.', 'vachr-appointments'),
				'slot_taken' => __('This time was just taken. Please choose another.', 'vachr-appointments'),
				'invalid_phone' => __('Please enter a valid phone number.', 'vachr-appointments'),
				'invalid_contact' => __('Please fill in your name and a valid email.', 'vachr-appointments'),
				'custom_fields_required' => __('Please complete the required custom fields.', 'vachr-appointments'),
				'invalid_custom_field' => __('Please check the custom field values.', 'vachr-appointments'),
				'consent_required' => __('Please accept the consent.', 'vachr-appointments'),
				'invalid_payment' => __('Please choose a payment method.', 'vachr-appointments'),
				'deposit_payment_required' => __('This reservation requires a deposit. Please select online payment or bank transfer.', 'vachr-appointments'),
				'currency_amount_invalid' => __('The service price is invalid for this currency. Please contact us.', 'vachr-appointments'),
				'payment_failed' => __('The payment gateway could not be reached. Please try again or choose another payment method.', 'vachr-appointments'),
				'provider_email_missing' => __('The provider cannot receive approval requests right now. Please contact us to arrange this appointment.', 'vachr-appointments'),
				'approval_email_failed' => __('The provider could not be notified. Please try again later or contact us.', 'vachr-appointments'),
				'slot_free' => __('One of the times is free now. Please book it instead of waiting.', 'vachr-appointments'),
				'too_many_slots' => __('You selected too many times.', 'vachr-appointments'),
				'no_slots' => __('Choose at least one time or select any time.', 'vachr-appointments'),
				'waitlist_unavailable' => __('The waiting list is not available for this service.', 'vachr-appointments'),
				'generic' => __('The reservation could not be saved. Please try again.', 'vachr-appointments'),
			],
		];
	}

	/** Selectable customer languages as code + name (names in the form language). */
	private static function contact_languages($language) {
		$locale = $language !== '' ? $language : determine_locale();
		$out = [];
		foreach (Vachr_Appointment_Util::languages() as $code) $out[] = ['code' => $code, 'name' => Vachr_Appointment_Countries::language_name($code, $locale)];
		return $out;
	}

	/** Country of the site locale (cs_CZ -> CZ), used to preselect the country and calling prefix. */
	private static function locale_country() {
		return preg_match('/[_-]([A-Za-z]{2})$/', determine_locale(), $m) ? strtoupper($m[1]) : '';
	}

	public static function shortcode($atts) {
		$atts = shortcode_atts(self::defaults(), $atts, 'vachr_appointment_form');
		return self::render($atts);
	}

	private static function defaults() {
		return ['provider' => 0, 'service' => 0, 'language' => '', 'currency' => '', 'provider_choice' => '1', 'providers_on_times' => '0', 'show_country' => '0', 'show_street' => '0', 'show_language' => '0', 'require_phone' => '0', 'require_country' => '0', 'require_street' => '0', 'require_language' => '0'];
	}

	/** Render the booking app. */
	public static function render($atts) {
		$atts = wp_parse_args($atts, self::defaults());
		$language = Vachr_Appointment_Util::lang_code($atts['language']) ?: Vachr_Appointment_Util::lang_code(determine_locale());
		$provider_filter = Vachr_Appointment_Util::record_ids($atts['provider']);
		$service_filter = Vachr_Appointment_Util::record_ids($atts['service']);

		$providers = [];
		$services = [];
		foreach (Vachr_Appointment_Data::services(true) as $service) {
			if ($service_filter && !in_array($service['id'], $service_filter, true)) continue;
			$offers = [];
			foreach (Vachr_Appointment_Data::offers_for_service($service['id'], 0, $provider_filter) as [$provider, $offer]) {
				$currency = Vachr_Appointment_Data::resolve_currency($offer, $atts['currency']);
				$offers[] = ['provider_id' => $provider['id'], 'duration' => (int) $offer['duration'], 'price' => (float) ($offer['prices'][$currency] ?? 0), 'currency' => $currency, 'registeredOnly' => !empty($provider['registered_only'])];
				$providers[$provider['id']] = $provider;
			}
			if (!$offers) continue;
			$services[] = ['id' => $service['id'], 'label' => Vachr_Appointment_Util::text($service, $language), 'description' => wp_strip_all_tags(Vachr_Appointment_Util::text($service, $language, 'description')), 'waitlist' => !empty($service['waitlist_enabled']), 'registeredOnly' => !empty($service['registered_only']), 'customFields' => $service['custom_field_keys'], 'offers' => $offers];
		}
		if (!$services) {
			return current_user_can('manage_options') ? '<p>' . esc_html__('No bookable services found. Add a provider with at least one service and working hours.', 'vachr-appointments') . '</p>' : '';
		}

		self::register_assets();
		wp_enqueue_style('vachr-appointments');
		wp_enqueue_script('vachr-appointments');
		wp_enqueue_script('vachr-appointment-qrcode');
		wp_enqueue_script('vachr-appointment-payment-qr');
		static $localized = false;
		if (!$localized) {
			$localized = true;
			wp_localize_script('vachr-appointments', 'VAPAppointments', [
				'restUrl' => esc_url_raw(rest_url('vachr-appointments/v1/')),
				'weekStart' => (int) get_option('start_of_week', 1),
				'waitlistMaxSlots' => Vachr_Appointment_Waitlist::settings()['max_slots'],
				'phoneCodes' => Vachr_Appointment_Countries::phone_codes(),
				'countries' => Vachr_Appointment_Countries::all(),
			]);
		}

		$people = [];
		$methods = [];
		$bank_currencies = [];
		foreach ($providers as $id => $provider) {
			$people[$id] = ['name' => Vachr_Appointment_Util::text($provider, $language), 'bio' => wp_strip_all_tags(Vachr_Appointment_Util::text($provider, $language, 'bio')), 'photo' => $provider['photo_url'], 'link' => esc_url_raw((string) ($provider['link_url'] ?? ''))];
			$methods[$id] = Vachr_Appointment_Data::payment_methods($provider);
			$bank_currencies[$id] = Vachr_Appointment_Payment_QR::covered_currencies((int) $id);
		}
		$payload = [
			'language' => $language,
			'currency' => strtoupper((string) $atts['currency']),
			'allowProviderChoice' => $atts['provider_choice'] !== '0',
			'showProvidersOnTimes' => $atts['providers_on_times'] === '1',
			'contactFields' => [
				'country' => $atts['show_country'] === '1',
				'street' => $atts['show_street'] === '1',
				'language' => $atts['show_language'] === '1',
			],
			'contactRequired' => [
				'phone' => $atts['require_phone'] === '1',
				'country' => $atts['show_country'] === '1' && $atts['require_country'] === '1',
				'street' => $atts['show_street'] === '1' && $atts['require_street'] === '1',
				'language' => $atts['show_language'] === '1' && $atts['require_language'] === '1',
			],
			'contactLanguages' => self::contact_languages($language),
			'defaultCountry' => self::locale_country(),
			'locale' => str_replace('_', '-', $language !== '' ? $language : determine_locale()),
			'services' => $services,
			'providers' => (object) $people,
			'providerIds' => $provider_filter,
			'methods' => (object) $methods,
			'bankCurrencies' => (object) $bank_currencies,
			'customFields' => Vachr_Appointment_Settings::booking_custom_fields_for_language($language),
			'i18n' => Vachr_Appointment_Util::in_language($language, static function () { return self::strings(); }),
		];
		return '<div class="vachr-appointment" style="' . esc_attr(Vachr_Appointment_Settings::appearance_style()) . '" data-config="' . esc_attr(wp_json_encode($payload)) . '"><div class="vachr-appointment-app"></div></div>';
	}
}
Vachr_Appointment_Frontend::init();
