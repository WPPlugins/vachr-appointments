# Vachr Appointments

Online appointment booking for doctors, salons, independent professionals and small service teams. Vachr Appointments lets clients book a service and provider from your WordPress site while you manage availability, reservations, payments and customer history in one place.

It suits doctors and private practices, hairdressers, barbers, massage therapists, beauty and wellness studios, and other appointment-based businesses. Reduce the time spent coordinating bookings by phone or message, let clients choose from available times online, and offer newly freed appointments to people on your waiting list.

[Watch the Vachr Appointments video on YouTube](https://youtu.be/cpkkTJ2zPtQ).

## Screenshots

### Customer booking

| Choose a service and provider | Select a date and time |
| --- | --- |
| ![Booking form: choose a service and provider](../assets/screenshot-1.png) | ![Booking form: choose a date and time](../assets/screenshot-2.png) |

![Booking form: customer details and appointment price](../assets/screenshot-3.png)

### Manage appointments

| Reservations | Provider setup |
| --- | --- |
| ![Appointment reservations](../assets/screenshot-4.png) | ![Provider setup](../assets/screenshot-5.png) |

| Waiting list | Customers |
| --- | --- |
| ![Waiting list](../assets/screenshot-6.png) | ![Customer directory](../assets/screenshot-7.png) |

### Settings and payments

| Payment settings | Bank payment email import |
| --- | --- |
| ![Payment settings and bank accounts](../assets/screenshot-8.png) | ![IMAP bank payment import settings](../assets/screenshot-9.png) |

![General settings, provider approval and custom fields](../assets/screenshot-10.png)

## Features

- **Booking:** public form (`[vachr_appointment_form]`) and block; per-provider calendars, working hours and services; overtime surcharge; provider hover cards with photo, link and phone.
- **Staff widget:** `[vachr_appointment_staff]` to book on behalf of customers.
- **Reception desk:** `[vachr_appointment_desk]` week calendar with existing reservations and one-click walk-in booking; works behind a password-protected page.
- **Payments:** Stripe, Mollie, bank transfer (an account per currency, QR codes for CZ, SK, CH/LI and SEPA IBANs), cash and IMAP email payment matching.
- **Customers:** records linked by email, searchable directory, contact cards, notes, history, archiving and typed custom fields that can be assigned per service.
- **Waiting list:** customers wait for taken or any times and confirm freed slots by email.
- **Customer reservation page:** the confirmation email links to a private page with the appointment details, status, price, payment (bank transfer instructions with QR code, online card payment, cash), a change of payment method and the proforma invoice or receipt. Optional self-service cancellation with fee levels by notice time.
- **Webhooks:** call an SMS gateway, CRM, Zapier or another system when a reservation is created, confirmed, paid, cancelled, declined or changed, or a delay is announced. URL, method, headers and body are configurable and can contain variables.
- **Invoicing:** printable receipts and proforma invoices with configurable numbering and tax details.
- **Multilingual, multi-currency:** 13 translations, multiple currencies with a base currency.
- **Customizable:** accent and surface colors, corner radius, maximum width; built-in CAPTCHA.

## License

GPLv2 or later. See https://www.gnu.org/licenses/gpl-2.0.html.

## Release notes

### 1.0.10

- Removed unused license-key activation. Appointment booking features no longer require a license key or contact a license server.
- Rewrote the introduction to highlight doctors, salons, independent professionals and small teams the plugin is designed for.

### 1.0.9

- The provider edit page has Save and Archive (with confirmation; archived providers are hidden from booking forms and can be restored) in a toolbar at the top, like services. The step buttons sit between the setup guide and the form, and the Basic information and Calendar rules steps use the cleaner field layout with a photo preview (removing the photo asks for confirmation).
- Providers have a new optional phone number.

### 1.0.8

- Hovering a provider icon on the time slots shows a small card with an enlarged photo and the full name. Providers have a new optional link, shown in the card as a clickable link.

### 1.0.7

- The phone field has a searchable country calling code list (with a custom option), the country field is a searchable list and the language field shows language names. Phones are stored as `+` and digits only, so they can be matched to customers. Each of phone, street, country and language can be made required with the block toggles or `require_phone`, `require_street`, `require_country` and `require_language` shortcode attributes.

### 1.0.6

- Customers can store a country, street and language. The booking form can ask for each of them (off by default): enable them per form with the block toggles or the `show_country`, `show_street` and `show_language` shortcode attributes.

### 1.0.5

- Services have a waiting list (on by default, can be switched off per service). Customers can wait for several taken times or for any time; when a time is freed they get an email with a confirmation link and the first to confirm gets it.
- Waiting list settings: notify one after another or all at once, confirmation time, people notified at once, entry lifetime and maximum times per entry. A new Waiting list admin page lists the entries.

### 1.0.4

- Reservations now link to customer records matched by email, with a searchable customer directory, contact cards, provider preferences and reservation history.
- Customer cards separate upcoming reservations from past appointment history.
- Customer cards can be edited, store additional information and contact windows, and can be archived or restored.
- Visits support notes and custom fields. Booking forms can use typed custom fields with translated labels, descriptions and dropdown choices.

### 1.0.3

- Providers can set an optional overtime surcharge per currency and per started 30-minute service block. The fee appears in the booking price, reservation emails and receipts.
- Overtime dates remain visually marked in the calendar without an extra label on each day.

## Install

Copy this repository into `wp-content/plugins/vachr-appointments` and activate **Vachr Appointments** in WordPress. Activation creates the plugin's appointment tables.

The plugin includes Czech, German, Spanish, French, Italian, Japanese, Dutch, Polish, Portuguese, Russian, Simplified Chinese, Slovak and Ukrainian translations. English is the source language.

## Configure

Open **Appointments → Settings** to configure the plugin. Separate tabs cover general defaults, payments, invoicing, email payment import and the public booking form's appearance. General settings define available currencies, the base currency and content languages. Appearance controls the form's accent and surface colors, corner radius and maximum width.

The Invoicing tab controls the numbering format and document language as well as supplier and tax details for printable receipts and proforma invoices.

Payment methods are configured here:

- **Stripe:** add the secret key and register the displayed webhook URL in Stripe. Subscribe to checkout completion/expiry and payment-intent success/failure events.
- **Mollie:** add the API key and use the displayed webhook URL. The plugin retrieves the payment from Mollie before trusting its status.
- **Bank transfer:** add one account per currency (IBAN, BIC, holder) and the transfer instructions for each content language; leave the texts empty to generate them from the account. The QR code format follows the country of the IBAN and the currency (CZ, SK + EUR, CH/LI + CHF/EUR, other SEPA + EUR). A bank transfer is offered only for currencies that have an account (or when an account without a currency exists).
- **Cash:** available without gateway credentials.
- **Email payments:** optionally connect an IMAP inbox to match bank notifications to appointments by reservation number, exact amount and currency. Create one parser profile per bank under **Email Payments**; the sender address or domain selects the profile, which has its own reference, amount and currency patterns. Automatic import requires a profile with an allowed sender.

Supplier and tax details for printable receipts can also be entered in the same settings page.

## Use

### Customer reservation page

The confirmation email contains a private link (`admin-post.php?action=vachr_appointment_portal`, signed with a key derived from the reservation and the WordPress salts; no page needs to be created). It shows the appointment, its status, the price breakdown, the payment state and the provider's contact, plus a link to the proforma invoice or receipt. While a reservation is unpaid the customer can choose from the payment methods configured for the provider: online card payment (Stripe or Mollie keys set), bank transfer (an account exists for the reservation currency; the QR code appears when the IBAN is valid and its country and currency have a QR format) or cash. The page is not indexed and is shown in the language of the reservation.

### Cancellation by the customer

Settings > Cancellation lets customers cancel from their reservation page (off by default). Fee levels read "cancelled at least N hours before the start: fee P % of the total"; the level with the longest notice that the customer still meets applies. Shorter notice can be refused or allowed for a fixed percentage; after the start cancelling is never possible. The customer sees the levels, the cost of cancelling now and confirms; the time is freed for the waiting list, and the customer, the site owner and the provider are emailed the refund or fee amount. Refunds and fees are not moved automatically.

When a reservation needs the provider's approval (overtime, or provider confirmation enabled), the customer immediately gets an email saying that the reservation awaits confirmation or decline, with this link. After the provider decides, the customer receives a second email: payment instructions if approved, or a notice that the request was declined.

Create providers, working hours and services under the Appointments menu, then add this shortcode to a page:

```text
[vachr_appointment_form]
```

Optional attributes restrict the form or override its language and currency:

```text
[vachr_appointment_form provider="1" service="2" language="cs" currency="CZK"]
```

### Booking for customers (staff widget)

Put this shortcode on a page that staff can open while logged in:

```text
[vachr_appointment_staff]
```

It works like the public form (optional `provider`, `service`, `language`, `currency`), but is shown only to administrators and users with the **Appointment staff** role (capability `vachr_appointment_staff`; filter `vachr_appointment_staff_can` overrides the check). There is no CAPTCHA, consent or provider approval, and online payment is not offered. The caller is either found by searching existing customers, or entered as just a name: such a reservation has no customer record. Later, open Reservations -> Edit and either link it to a customer by search or add an email, which creates the customer.

The public REST API is under `/wp-json/vachr-appointments/v1/`. Reservation data is stored in this plugin's own `vachr_appointment_*` tables and options. WordPress's configured database prefix (for example `wp_`) is placed before these names.


### Webhooks

Appointments -> Settings -> Webhooks. Each webhook has a name, an on/off switch, the events that trigger it, a method (GET, POST, PUT, PATCH, DELETE), a URL, headers (one `Name: value` per line) and a body.

Events: `booking_created`, `booking_confirmed`, `booking_paid`, `booking_cancelled`, `booking_declined`, `booking_updated`, `delay_notice` (one call per affected reservation).

Variables (in the URL, headers and body): `{event}` `{booking_id}` `{status}` `{payment_status}` `{payment_method}` `{customer_name}` `{customer_first_name}` `{customer_last_name}` `{customer_email}` `{customer_phone}` `{note}` `{service_name}` `{provider_name}` `{provider_email}` `{provider_phone}` `{date}` `{start_time}` `{end_time}` `{start}` `{total_price}` `{currency}` `{cancel_fee}` `{language}` `{reservation_url}` `{custom_fields}` `{custom_<key>}` `{delay_minutes}` `{delay_expected_time}` `{site_name}` `{site_url}` `{timestamp}`. Values are URL-encoded in the URL, JSON-escaped when the `Content-Type` header is JSON and URL-encoded for `application/x-www-form-urlencoded`. An empty body sends all variables as JSON (not for GET and DELETE).

```
GET https://sms.example.com/send?key=SECRET&to={customer_phone}&text=Reservation+{date}+{start_time}

POST  Content-Type: application/json
{"phone": "{customer_phone}", "text": "{service_name}, {date} {start_time}"}
```

Requests are queued with WP-Cron, so they never delay a booking, and a failed one (error or a status other than 2xx) is retried after 1 and 5 minutes. The settings tab lists the last 30 calls (the query string of the URL is not logged) and has a "Send a test request" button that uses the values in the form and sample data.

### Reception desk

```
[vachr_appointment_desk provider="3" service="2"]
```

A week calendar of the provider with every reservation (name, service, phone, note) and all free times. Click a free time and save: name, phone and note are optional (an empty name is stored as "Walk-in"), no email is sent and the time may start right now (minimum notice is ignored). Several providers in `provider` give a provider switcher. The calendar refreshes every minute.

**Cancel day.** The "Cancel day" button cancels all open reservations of the provider for today (default) or a range of days of up to 90 days, e.g. when the provider is ill. An optional explanation is added to the email sent to the customers (on by default, in each customer's language). Paid reservations are cancelled as well but not refunded automatically. The days are added to the provider's closed days, so nothing can be booked and the waiting list sends nothing while they are closed.

**Reopening.** The same dialog lists the closed days with a "Reopen" button. When reopening, customers can be asked to confirm their cancelled reservation (on by default, 24 hours by default): the time is held for them and they get a confirmation link. After the deadline the unconfirmed reservations are cancelled for good and the freed times go to the waiting list. Reservations that cannot be offered back (no email, already started, awaiting approval or online payment, time taken meanwhile) are released immediately.

Access: administrators / Appointment staff, **or anybody who unlocked a password-protected page** holding the shortcode (page Visibility -> Password protected), so staff need no WordPress account. The page hands the browser a token valid 12 hours, limited to the providers/services of the shortcode and invalidated when the page password changes. Everyone who knows the page password sees the customers' names and phones in the calendar. An unprotected page shows the calendar only to logged-in staff.

**Step by step**

1. Create a page for the reception, for example "Reception - Anna".
2. Add the shortcode `[vachr_appointment_desk provider="1"]` (the provider ID is in Appointments -> Providers). Without `provider` all providers are shown with a switcher.
3. Set the page Visibility to **Password protected** and choose a password. Give it to the people who work with this calendar.
4. Open the page, enter the password. The calendar shows the current week: coloured blocks are reservations (service, customer, phone), free times light up when you hover over them.
5. Click a free time, optionally fill in a name, phone and note, and press Reserve. Click a reservation to see its details.

To keep each provider's calendar private, make one page with its own password per provider. Tips: the service selector above the calendar sets the length of the time offered; a time that is already taken cannot be double-booked, the calendar is refreshed and tells you.

**Block editor and Elementor**

Every shortcode is also available without typing it: the Gutenberg blocks *Vachr Appointments* (booking form), *Appointment staff booking* and *Appointment reception desk*, and the same three widgets in Elementor (search for "Appointment"). Choose providers and services in the sidebar. In the Elementor editor a placeholder is shown instead of the live widget.
