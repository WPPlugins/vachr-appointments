<?php
/**
 * IMAP importer for incoming bank payment notifications for Appointments.
 * Raw email content is parsed in memory and never written to the database.
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

// IMAP import records and appointment payment state use plugin-owned tables and transactional SQL.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

require_once __DIR__ . '/imap-stream-client.php';

class Vachr_Appointment_Email_Payment_Import {
	const CRON_HOOK = 'vachr_appointment_email_payment_import_cron';
	const PASSWORD_OPTION = 'vachr_appointment_email_payment_imap_password';
	const OPTION_PREFIX = 'vachr_appointment_email_payment_';
	const TEMPLATES = ['generic', 'czech', 'international'];

	public static function init() {
		add_filter('cron_schedules', [__CLASS__, 'cron_schedules']);
		add_action(self::CRON_HOOK, [__CLASS__, 'cron_import']);
		add_action('admin_post_vachr_appointment_email_payment_action', [__CLASS__, 'handle_admin_action']);
		add_action('plugins_loaded', [__CLASS__, 'schedule']);
	}

	public static function cron_schedules($schedules) {
		if (!isset($schedules['vachr_appointment_fifteen_minutes'])) {
			$schedules['vachr_appointment_fifteen_minutes'] = [
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display' => __('Every 15 minutes', 'vachr-appointments'),
			];
		}
		return $schedules;
	}

	public static function schedule() {
		if (!get_option(self::OPTION_PREFIX . 'enabled', 0)) {
			wp_clear_scheduled_hook(self::CRON_HOOK);
			return;
		}
		if (!wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_event(time() + 5 * MINUTE_IN_SECONDS, 'vachr_appointment_fifteen_minutes', self::CRON_HOOK);
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook(self::CRON_HOOK);
	}

	public static function cron_import() {
		if (!get_option(self::OPTION_PREFIX . 'enabled', 0)) return self::result_error(__('Email payment import is disabled.', 'vachr-appointments'));
		$result = self::import_mailbox();
		self::save_last_result($result);
		return $result;
	}

	private static function config() {
		return [
			'enabled' => (bool) get_option(self::OPTION_PREFIX . 'enabled', 0),
			'host' => (string) get_option(self::OPTION_PREFIX . 'host', ''),
			'port' => max(1, min(65535, (int) get_option(self::OPTION_PREFIX . 'port', 993))),
			'encryption' => (string) get_option(self::OPTION_PREFIX . 'encryption', 'ssl'),
			'folder' => (string) get_option(self::OPTION_PREFIX . 'folder', 'INBOX'),
			'username' => (string) get_option(self::OPTION_PREFIX . 'username', ''),
			'password' => (string) get_option(self::PASSWORD_OPTION, ''),
			'profiles' => self::profiles(),
			'mark_seen' => (bool) get_option(self::OPTION_PREFIX . 'mark_seen', 1),
			'max_messages' => max(1, min(100, (int) get_option(self::OPTION_PREFIX . 'max_messages', 30))),
		];
	}

	/**
	 * Bank parser profiles. Each bank has its own sender, reference templates and patterns, because banks do not share
	 * one email layout. Sites configured before profiles existed get one profile made from the former single settings.
	 */
	private static function profiles() {
		$profiles = get_option(self::OPTION_PREFIX . 'profiles', null);
		if (is_array($profiles)) return array_values($profiles);
		return [[
			'name' => __('Default bank parser', 'vachr-appointments'),
			'sender_allowlist' => (string) get_option(self::OPTION_PREFIX . 'senders', ''),
			'templates' => (array) get_option(self::OPTION_PREFIX . 'templates', self::TEMPLATES),
			'reference_patterns' => (string) get_option(self::OPTION_PREFIX . 'reference_patterns', ''),
			'amount_patterns' => (string) get_option(self::OPTION_PREFIX . 'amount_patterns', ''),
			'currency_patterns' => (string) get_option(self::OPTION_PREFIX . 'currency_patterns', ''),
		]];
	}

	/** Parser settings of one profile merged into the mailbox configuration. */
	private static function profile_config(array $config, $index) {
		$profile = $config['profiles'][$index] ?? null;
		if (!is_array($profile)) return null;
		$config['active_profile'] = $profile;
		$config['senders'] = (string) ($profile['sender_allowlist'] ?? '');
		$config['templates'] = (array) ($profile['templates'] ?? []);
		$config['reference_patterns'] = (string) ($profile['reference_patterns'] ?? '');
		$config['amount_patterns'] = (string) ($profile['amount_patterns'] ?? '');
		$config['currency_patterns'] = (string) ($profile['currency_patterns'] ?? '');
		return $config;
	}

	private static function profile_detail($config, $detail) {
		$name = trim((string) ($config['active_profile']['name'] ?? ''));
		return $name !== '' ? $name . ': ' . $detail : (string) $detail;
	}

	public static function handle_admin_action() {
		if (!current_user_can('manage_options')) wp_die(esc_html__('Permission denied.', 'vachr-appointments'), 403);
		check_admin_referer('vachr_appointment_email_payment_settings');
		$post = wp_unslash($_POST);
		self::save_settings($post);
		$action = sanitize_key($post['email_action'] ?? 'save');
		$result = null;
		if ($action === 'test') {
			$text = sanitize_textarea_field($post['sample'] ?? '');
			$config = self::profile_config(self::config(), absint($post['test_profile'] ?? 0));
			if (!$config) {
				set_transient('vachr_appointment_email_payment_result_' . get_current_user_id(), ['type' => 'error', 'message' => __('Add a bank profile before testing the parser.', 'vachr-appointments')], 90);
				wp_safe_redirect(add_query_arg(['page' => Vachr_Appointment_Settings::PAGE, 'tab' => 'email-payments'], admin_url('admin.php')));
				exit;
			}
			$reference = self::parse_reference($text, $config);
			$amount = self::parse_amount($text, $config);
			$currency = self::parse_currency($text, $config);
			if ($reference !== '') {
				$message = sprintf(
					/* translators: 1: parsed payment reference, 2: parsed amount or "not found", 3: parsed currency or "not found". */
					__('Parser found reference %1$s, amount %2$s, currency %3$s.', 'vachr-appointments'),
					$reference,
					$amount === null ? __('not found', 'vachr-appointments') : number_format($amount, 2, '.', ''),
					$currency !== '' ? $currency : __('not found', 'vachr-appointments')
				);
				$result = ['type' => 'success', 'message' => $message];
			} else {
				$result = ['type' => 'error', 'message' => __('No payment reference was found. Adjust the templates or regular expressions.', 'vachr-appointments')];
			}
		} elseif ($action === 'import') {
			$result = self::import_mailbox();
			self::save_last_result($result);
		}
		if ($result) set_transient('vachr_appointment_email_payment_result_' . get_current_user_id(), $result, 90);
		wp_safe_redirect(add_query_arg(['page' => Vachr_Appointment_Settings::PAGE, 'tab' => 'email-payments'], admin_url('admin.php')));
		exit;
	}

	private static function save_settings(array $post) {
		$prefix = self::OPTION_PREFIX;
		$host = strtolower(trim(sanitize_text_field($post['imap_host'] ?? '')));
		$host = preg_replace('/[^a-z0-9.:\-\[\]]/', '', $host);
		$port = absint($post['imap_port'] ?? 993);
		$encryption = sanitize_key($post['imap_encryption'] ?? 'ssl');
		if (!in_array($encryption, ['ssl', 'tls', 'none'], true)) $encryption = 'ssl';
		$folder = trim(str_replace(['{', '}'], '', sanitize_text_field($post['imap_folder'] ?? 'INBOX')));
		if ($folder === '') $folder = 'INBOX';
		update_option($prefix . 'enabled', isset($post['enabled']) ? 1 : 0);
		update_option($prefix . 'host', $host);
		update_option($prefix . 'port', $port >= 1 && $port <= 65535 ? $port : 993);
		update_option($prefix . 'encryption', $encryption);
		update_option($prefix . 'folder', $folder);
		update_option($prefix . 'username', trim(sanitize_text_field($post['imap_username'] ?? '')));
		update_option($prefix . 'profiles', self::sanitize_profiles($post['profiles'] ?? []));
		update_option($prefix . 'mark_seen', isset($post['mark_seen']) ? 1 : 0);
		update_option($prefix . 'max_messages', max(1, min(100, absint($post['max_messages'] ?? 30))));
		$password = (string) ($post['imap_password'] ?? '');
		if ($password !== '') update_option(self::PASSWORD_OPTION, $password, false);
		self::schedule();
	}

	private static function sanitize_profiles($raw_profiles) {
		if (!is_array($raw_profiles)) return [];
		$profiles = [];
		foreach (array_slice(array_values($raw_profiles), 0, 20) as $raw) {
			if (!is_array($raw)) continue;
			$templates = isset($raw['templates']) && is_array($raw['templates']) ? array_map('sanitize_key', $raw['templates']) : [];
			$profile = [
				'name' => sanitize_text_field((string) ($raw['name'] ?? '')),
				'sender_allowlist' => self::sanitize_sender_allowlist($raw['sender_allowlist'] ?? ''),
				'templates' => array_values(array_intersect(self::TEMPLATES, $templates)),
				'reference_patterns' => self::sanitize_patterns($raw['reference_patterns'] ?? ''),
				'amount_patterns' => self::sanitize_patterns($raw['amount_patterns'] ?? ''),
				'currency_patterns' => self::sanitize_patterns($raw['currency_patterns'] ?? ''),
			];
			if ($profile['name'] === '' && $profile['sender_allowlist'] === '' && $profile['reference_patterns'] === '' && $profile['amount_patterns'] === '' && $profile['currency_patterns'] === '') continue;
			if ($profile['name'] === '') {
				/* translators: %d: number of the bank profile */
				$profile['name'] = sprintf(__('Bank profile %d', 'vachr-appointments'), count($profiles) + 1);
			}
			$profiles[] = $profile;
		}
		return $profiles;
	}

	private static function sanitize_sender_allowlist($value) {
		$clean = [];
		foreach (preg_split('/[\r\n,]+/', (string) $value) as $item) {
			$item = strtolower(trim(sanitize_text_field($item)));
			if (strpos($item, '@') === 0) $item = substr($item, 1);
			if (preg_match('/^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$/', $item) || preg_match('/^[a-z0-9.\-]+\.[a-z]{2,}$/', $item)) $clean[] = $item;
		}
		return implode("\n", array_unique($clean));
	}

	private static function sanitize_patterns($value) {
		$clean = [];
		foreach (preg_split('/\r\n|\r|\n/', (string) $value) as $line) {
			$line = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $line));
			if ($line === '' || strlen($line) > 500 || count($clean) >= 20) continue;
			if (@preg_match($line, '') !== false) $clean[] = $line;
		}
		return implode("\n", $clean);
	}

	/** One bank parser profile of the settings form; also rendered with the index __INDEX__ as the template for new profiles. */
	private static function render_profile_fieldset(array $profile, $index) {
		$name = 'profiles[' . $index . ']';
		$templates = (array) ($profile['templates'] ?? []);
		$labels = ['generic' => __('Generic reference labels', 'vachr-appointments'), 'czech' => __('Czech variable symbol (VS)', 'vachr-appointments'), 'international' => __('International bank labels', 'vachr-appointments')];
		?>
		<fieldset class="vap-repeater__item vap-bank-profile">
			<div class="vap-repeater__header">
				<label><strong><?php esc_html_e('Profile name', 'vachr-appointments'); ?></strong> <input type="text" name="<?php echo esc_attr($name); ?>[name]" value="<?php echo esc_attr((string) ($profile['name'] ?? '')); ?>" placeholder="Revolut"></label>
				<button type="button" class="button-link button-link-delete" data-vap-repeater-remove><?php esc_html_e('Remove', 'vachr-appointments'); ?></button>
			</div>
			<label class="vap-repeater__wide"><span><?php esc_html_e('Allowed sender emails or domains, one per line', 'vachr-appointments'); ?></span><textarea class="large-text" rows="2" name="<?php echo esc_attr($name); ?>[sender_allowlist]" placeholder="notifications@bank.example&#10;bank.example"><?php echo esc_textarea((string) ($profile['sender_allowlist'] ?? '')); ?></textarea></label>
			<div class="vap-repeater__wide vap-repeater__checks"><span><strong><?php esc_html_e('Reference templates', 'vachr-appointments'); ?></strong></span><br>
				<?php foreach ($labels as $key => $label) : ?>
				<label><input type="checkbox" name="<?php echo esc_attr($name); ?>[templates][]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key, $templates, true)); ?>> <?php echo esc_html($label); ?></label>
				<?php endforeach; ?>
			</div>
			<div class="vap-repeater__grid vap-repeater__wide">
				<label><span><?php esc_html_e('Reference pattern', 'vachr-appointments'); ?></span><textarea class="code large-text" rows="3" name="<?php echo esc_attr($name); ?>[reference_patterns]" placeholder="~Appointment\s*#(?&lt;reference&gt;\d+)~iu"><?php echo esc_textarea((string) ($profile['reference_patterns'] ?? '')); ?></textarea></label>
				<label><span><?php esc_html_e('Amount pattern', 'vachr-appointments'); ?></span><textarea class="code large-text" rows="3" name="<?php echo esc_attr($name); ?>[amount_patterns]" placeholder="~Amount:\s*(?&lt;amount&gt;[0-9\s.,]+)~iu"><?php echo esc_textarea((string) ($profile['amount_patterns'] ?? '')); ?></textarea></label>
				<label><span><?php esc_html_e('Currency pattern', 'vachr-appointments'); ?></span><textarea class="code large-text" rows="3" name="<?php echo esc_attr($name); ?>[currency_patterns]" placeholder="~Currency:\s*(?&lt;currency&gt;[A-Z]{3})~iu"><?php echo esc_textarea((string) ($profile['currency_patterns'] ?? '')); ?></textarea></label>
			</div>
			<p class="description"><?php esc_html_e('One pattern per line with delimiters. Capture the values as (?<reference>...), (?<amount>...) and (?<currency>...). Amounts such as 1 234,50 and 1,234.50 and symbols such as €89.00 are recognised automatically.', 'vachr-appointments'); ?></p>
		</fieldset>
		<?php
	}

	public static function render_settings() {
		$config = self::config();
		$result = get_transient('vachr_appointment_email_payment_result_' . get_current_user_id());
		delete_transient('vachr_appointment_email_payment_result_' . get_current_user_id());
		$last_run = (string) get_option(self::OPTION_PREFIX . 'last_run_at', '');
		$last_result = (string) get_option(self::OPTION_PREFIX . 'last_result', '');
		global $wpdb;
		$table = Vachr_Appointment_DB::tables()['email_payment_messages'];
		$table = esc_sql($table); // Table name comes from the plugin's fixed table map.
		$messages = $wpdb->get_results("SELECT * FROM {$table} ORDER BY id DESC LIMIT 30", ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed internal table name; admin audit listing is intentionally uncached.
		if (is_array($result)) echo '<div class="notice notice-' . esc_attr(($result['type'] ?? '') === 'success' ? 'success' : 'error') . '"><p>' . esc_html((string) ($result['message'] ?? '')) . '</p></div>';
		?>
		<form class="vap-settings-editor" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
			<input type="hidden" name="action" value="vachr_appointment_email_payment_action">
			<?php wp_nonce_field('vachr_appointment_email_payment_settings'); ?>
			<div class="vap-settings-intro"><span class="vstrb-unit-wizard__eyebrow"><?php esc_html_e('Payments', 'vachr-appointments'); ?></span><h2><?php esc_html_e('Bank payment email import', 'vachr-appointments'); ?></h2><p><?php esc_html_e('Checks unread bank notifications over IMAP and marks a matching bank-transfer appointment as paid only when its reference, amount and currency match. Message bodies are not stored.', 'vachr-appointments'); ?></p></div>
			<div class="vap-settings-grid">
				<section class="vap-settings-card vap-settings-card--wide"><div class="vap-settings-card__heading"><div><h3><?php esc_html_e('Automatic import', 'vachr-appointments'); ?></h3><p><?php esc_html_e('WordPress checks the mailbox every 15 minutes when this option is enabled.', 'vachr-appointments'); ?></p></div><label class="vap-settings-toggle"><input type="checkbox" name="enabled" value="1" <?php checked($config['enabled']); ?>><span><?php esc_html_e('Enabled', 'vachr-appointments'); ?></span></label></div></section>
				<section class="vap-settings-card vap-settings-card--wide"><div class="vap-settings-card__heading"><div><h3><?php esc_html_e('IMAP connection', 'vachr-appointments'); ?></h3><p><?php esc_html_e('Enter the connection details for the mailbox receiving your bank notifications.', 'vachr-appointments'); ?></p></div></div>
					<div class="vap-settings-fields vap-settings-fields--connection">
						<label class="vap-settings-field"><span><?php esc_html_e('Server', 'vachr-appointments'); ?></span><input id="vap-imap-host" name="imap_host" type="text" value="<?php echo esc_attr($config['host']); ?>" placeholder="imap.example.com"></label>
						<label class="vap-settings-field"><span><?php esc_html_e('Port', 'vachr-appointments'); ?></span><input type="number" name="imap_port" min="1" max="65535" value="<?php echo (int) $config['port']; ?>"></label>
						<label class="vap-settings-field"><span><?php esc_html_e('Security', 'vachr-appointments'); ?></span><select name="imap_encryption"><option value="ssl" <?php selected($config['encryption'], 'ssl'); ?>>SSL</option><option value="tls" <?php selected($config['encryption'], 'tls'); ?>>TLS</option><option value="none" <?php selected($config['encryption'], 'none'); ?>><?php esc_html_e('None', 'vachr-appointments'); ?></option></select></label>
					</div>
					<div class="vap-settings-fields vap-settings-fields--mailbox">
						<label class="vap-settings-field"><span><?php esc_html_e('Folder', 'vachr-appointments'); ?></span><input type="text" name="imap_folder" value="<?php echo esc_attr($config['folder']); ?>" placeholder="INBOX"></label>
						<label class="vap-settings-field"><span><?php esc_html_e('Username', 'vachr-appointments'); ?></span><input type="text" name="imap_username" autocomplete="username" value="<?php echo esc_attr($config['username']); ?>"></label>
						<label class="vap-settings-field"><span><?php esc_html_e('Password / app password', 'vachr-appointments'); ?></span><input type="password" name="imap_password" autocomplete="new-password" value="" placeholder="<?php echo esc_attr($config['password'] !== '' ? __('Stored; fill only to replace', 'vachr-appointments') : ''); ?>"></label>
					</div>
				</section>
				<section class="vap-settings-card vap-settings-card--wide"><div class="vap-settings-card__heading"><div><h3><?php esc_html_e('Bank parser profiles', 'vachr-appointments'); ?></h3><p><?php esc_html_e('Create one profile per bank. The sender address selects the profile, which has its own reference, amount and currency patterns. Automatic imports need at least one profile with an allowed sender.', 'vachr-appointments'); ?></p></div></div>
					<div class="vap-repeater" data-vap-repeater data-next-index="<?php echo esc_attr((string) count($config['profiles'])); ?>">
						<?php foreach ($config['profiles'] as $index => $profile) self::render_profile_fieldset($profile, $index); ?>
					</div>
					<template data-vap-repeater-template><?php self::render_profile_fieldset(['name' => '', 'sender_allowlist' => '', 'templates' => self::TEMPLATES, 'reference_patterns' => '', 'amount_patterns' => '', 'currency_patterns' => ''], '__INDEX__'); ?></template>
					<p><button type="button" class="button" data-vap-repeater-add><?php esc_html_e('Add bank profile', 'vachr-appointments'); ?></button></p>
				</section>
				<section class="vap-settings-card"><div class="vap-settings-card__heading"><div><h3><?php esc_html_e('Import behavior', 'vachr-appointments'); ?></h3><p><?php esc_html_e('Control how many unread messages are processed in one run.', 'vachr-appointments'); ?></p></div></div>
					<label class="vap-settings-option"><input type="checkbox" name="mark_seen" value="1" <?php checked($config['mark_seen']); ?>><span><?php esc_html_e('Mark evaluated messages as read.', 'vachr-appointments'); ?></span></label>
					<label class="vap-settings-field vap-settings-field--compact"><span><?php esc_html_e('Maximum messages per run', 'vachr-appointments'); ?></span><input type="number" name="max_messages" min="1" max="100" value="<?php echo (int) $config['max_messages']; ?>"></label>
				</section>
				<section class="vap-settings-card"><div class="vap-settings-card__heading"><div><h3><?php esc_html_e('Test parser', 'vachr-appointments'); ?></h3><p><?php esc_html_e('Paste a sample bank email to check which values the parser finds.', 'vachr-appointments'); ?></p></div></div>
					<label class="vap-settings-field"><span><?php esc_html_e('Bank profile', 'vachr-appointments'); ?></span><select name="test_profile"><?php foreach ($config['profiles'] as $index => $profile) : ?><option value="<?php echo esc_attr((string) $index); ?>"><?php echo esc_html((string) ($profile['name'] ?? '')); ?></option><?php endforeach; ?></select></label>
						<label class="vap-settings-field"><span><?php esc_html_e('Sample message', 'vachr-appointments'); ?></span><textarea rows="4" name="sample" placeholder="Variabilní symbol: 1234&#10;Částka: 1 200,00 Kč"></textarea></label>
					<div class="vap-settings-actions"><button class="button" name="email_action" value="test"><?php esc_html_e('Test parser', 'vachr-appointments'); ?></button><button class="button" name="email_action" value="import"><?php esc_html_e('Import unread mail now', 'vachr-appointments'); ?></button><button class="button button-primary" name="email_action" value="save"><?php esc_html_e('Save settings', 'vachr-appointments'); ?></button></div>
				</section>
				<section class="vap-settings-card vap-settings-card--wide vap-settings-last-run"><div><h3><?php esc_html_e('Last import', 'vachr-appointments'); ?></h3><p><?php echo $last_run !== '' ? esc_html($last_run) : esc_html__('Not run yet.', 'vachr-appointments'); ?></p></div><?php if ($last_result !== '') : ?><p class="vap-settings-last-run__result"><?php echo esc_html($last_result); ?></p><?php endif; ?></section>
			</div>
		</form>
		<section class="vap-settings-audit"><div class="vap-settings-audit__heading"><div><span class="vstrb-unit-wizard__eyebrow"><?php esc_html_e('Activity', 'vachr-appointments'); ?></span><h2><?php esc_html_e('Recent import results', 'vachr-appointments'); ?></h2></div><p><?php esc_html_e('The audit records parsed fields and outcomes; raw email content is not retained.', 'vachr-appointments'); ?></p></div>
		<?php if ($messages) : ?><div class="vap-settings-table-wrap"><table class="widefat striped"><thead><tr><th><?php esc_html_e('Processed', 'vachr-appointments'); ?></th><th><?php esc_html_e('Sender', 'vachr-appointments'); ?></th><th><?php esc_html_e('Subject', 'vachr-appointments'); ?></th><th><?php esc_html_e('Reference', 'vachr-appointments'); ?></th><th><?php esc_html_e('Amount', 'vachr-appointments'); ?></th><th><?php esc_html_e('Appointment', 'vachr-appointments'); ?></th><th><?php esc_html_e('Result', 'vachr-appointments'); ?></th></tr></thead><tbody>
		<?php foreach ($messages as $message) : ?><tr><td><?php echo esc_html($message['processed_at']); ?></td><td><?php echo esc_html($message['sender'] ?: '—'); ?></td><td><?php echo esc_html($message['subject'] ?: '—'); ?></td><td><code><?php echo esc_html($message['parsed_reference'] ?: '—'); ?></code></td><td><?php echo esc_html($message['parsed_amount'] !== null ? $message['parsed_amount'] . ($message['parsed_currency'] ? ' ' . $message['parsed_currency'] : '') : '—'); ?></td><td><?php echo !empty($message['reservation_id']) ? '#' . (int) $message['reservation_id'] : '—'; ?></td><td><?php echo esc_html($message['status'] . ($message['details'] !== '' ? ': ' . $message['details'] : '')); ?></td></tr><?php endforeach; ?>
		</tbody></table></div><?php else : ?><p class="vap-settings-audit__empty"><?php esc_html_e('No email messages have been evaluated yet.', 'vachr-appointments'); ?></p><?php endif; ?>
		</section>
		<?php
	}

	private static function import_mailbox() {
		$config = self::config();
		if ($config['host'] === '' || $config['username'] === '' || $config['password'] === '') return self::result_error(__('Enter the IMAP server, username and password before importing.', 'vachr-appointments'));
		$has_sender = false;
		foreach ($config['profiles'] as $profile) if (trim((string) ($profile['sender_allowlist'] ?? '')) !== '') $has_sender = true;
		if (!$has_sender) return self::result_error(__('Add a bank profile with an allowed sender address or domain before importing payments.', 'vachr-appointments'));
		$client = null;
		$lock = 'vap_email_payment_import';
		global $wpdb;
		if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) return self::result_error(__('Another email import is already running.', 'vachr-appointments'));
		try {
			$client = new Vachr_Appointment_IMAP_Stream_Client($config['host'], $config['port'], $config['encryption'], $config['username'], $config['password'], $config['folder']);
			$uids = $client->search_unseen($config['max_messages']);
			$result = ['type' => 'success', 'processed' => 0, 'matched' => 0, 'unmatched' => 0, 'ignored' => 0, 'message' => ''];
			foreach ($uids as $uid) {
				$outcome = self::process_message($client, (int) $uid, $config);
				if ($outcome === 'matched') $result['matched']++;
				elseif ($outcome === 'ignored' || $outcome === 'duplicate') $result['ignored']++;
				else $result['unmatched']++;
				$result['processed']++;
				if ($config['mark_seen'] && $outcome !== 'error') $client->mark_seen((int) $uid);
			}
			/* translators: 1: messages checked, 2: payments matched, 3: unmatched messages, 4: ignored messages. */
			$result['message'] = sprintf(__('Import complete: %1$d checked, %2$d paid, %3$d unmatched, %4$d ignored.', 'vachr-appointments'), $result['processed'], $result['matched'], $result['unmatched'], $result['ignored']);
			return $result;
		} catch (Throwable $error) {
			/* translators: %s: reason the mailbox connection or import failed. */
			return self::result_error(sprintf(__('Mailbox connection failed: %s', 'vachr-appointments'), $error->getMessage()));
		} finally {
			if ($client) $client->close();
			$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
	}

	private static function process_message($client, $uid, $config) {
		$email = self::parse_raw_email($client->fetch_message($uid));
		if (!$email) return 'error';
		$sender = self::email_from_value($email['from']);
		$key = hash('sha256', self::mailbox_key($config) . '|' . ($email['message_id'] !== '' ? $email['message_id'] : $uid . '|' . $sender . '|' . $email['subject']));
		if (self::message_exists($key)) return 'duplicate';
		// The most specific sender match selects the bank profile: an exact address beats a domain.
		$profile_indices = [];
		$best_specificity = 0;
		foreach ($config['profiles'] as $index => $profile) {
			$allowlist = (string) ($profile['sender_allowlist'] ?? '');
			if (trim($allowlist) === '' || !self::sender_allowed($sender, $allowlist)) continue;
			$specificity = self::sender_specificity($sender, $allowlist);
			if ($specificity > $best_specificity) {
				$profile_indices = [$index];
				$best_specificity = $specificity;
			} elseif ($specificity === $best_specificity) {
				$profile_indices[] = $index;
			}
		}
		if (count($profile_indices) !== 1) {
			$details = count($profile_indices) > 1 ? __('Sender matches more than one bank profile.', 'vachr-appointments') : __('Sender is not on the allowed list.', 'vachr-appointments');
			self::log_message($key, $uid, $email, $sender, '', null, '', 0, 'ignored', $details);
			return 'ignored';
		}
		$config = self::profile_config($config, $profile_indices[0]);
		$body = $email['subject'] . "\n" . $email['body'];
		$reference = self::parse_reference($body, $config);
		$amount = self::parse_amount($body, $config);
		$currency = self::parse_currency($body, $config);
		$id = self::reference_reservation_id($reference);
		if (!$id) {
			self::log_message($key, $uid, $email, $sender, $reference, $amount, $currency, 0, 'unmatched', self::profile_detail($config, __('Reference is not a valid appointment number.', 'vachr-appointments')));
			return 'unmatched';
		}
		global $wpdb;
		$table = esc_sql(Vachr_Appointment_DB::tables()['reservations']);
		$booking = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d", $id), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ($booking && $booking['payment_method'] === 'bank' && (float) ($booking['deposit_amount'] ?? 0) > 0) {
			if ($amount === null || $amount <= 0 || $currency === '' || strtoupper($currency) !== strtoupper($booking['currency'])) {
				self::log_message($key, $uid, $email, $sender, $reference, $amount, $currency, $id, 'unmatched', self::profile_detail($config, __('Payment amount or currency is missing or does not exactly match the appointment.', 'vachr-appointments')));
				return 'unmatched';
			}
			$settled = Vachr_Appointment_Deposit_Payments::settle($id, $amount, $currency, 'bank-email:' . $key);
			if ($settled === 'error') return 'error';
			if ($settled === 'duplicate') return 'duplicate';
			if ($settled !== 'recorded') {
				self::log_message($key, $uid, $email, $sender, $reference, $amount, $currency, $id, 'unmatched', self::profile_detail($config, __('The payment could not be matched to the reservation state.', 'vachr-appointments')));
				return 'unmatched';
			}
			self::log_message($key, $uid, $email, $sender, $reference, $amount, $currency, $id, 'matched', self::profile_detail($config, __('Payment matched and recorded.', 'vachr-appointments')));
			return 'matched';
		}
		if (!$booking || $booking['payment_method'] !== 'bank' || !in_array($booking['status'], ['pending', 'confirmed'], true)) {
			self::log_message($key, $uid, $email, $sender, $reference, $amount, $currency, 0, 'unmatched', self::profile_detail($config, __('No active bank-transfer appointment matches this number.', 'vachr-appointments')));
			return 'unmatched';
		}
		if ($booking['payment_status'] === 'paid') {
			self::log_message($key, $uid, $email, $sender, $reference, $amount, $currency, $id, 'ignored', self::profile_detail($config, __('Appointment is already paid.', 'vachr-appointments')));
			return 'ignored';
		}
		if (!in_array($booking['payment_status'], ['unpaid', 'pending'], true) || $amount === null || $currency === '' || abs($amount - (float) $booking['total_price']) > 0.009 || strtoupper($currency) !== strtoupper($booking['currency'])) {
			self::log_message($key, $uid, $email, $sender, $reference, $amount, $currency, $id, 'unmatched', self::profile_detail($config, __('Payment amount or currency is missing or does not exactly match the appointment.', 'vachr-appointments')));
			return 'unmatched';
		}
		$updated = $wpdb->query($wpdb->prepare(
			"UPDATE {$table} SET payment_status='paid', paid_at=%s, status=IF(status='pending','confirmed',status), payment_ref=%s WHERE id=%d AND payment_method='bank' AND payment_status IN ('unpaid','pending') AND status IN ('pending','confirmed')",
			current_time('mysql'), $reference, $id
		)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ($updated !== 1) return 'error';
		self::log_message($key, $uid, $email, $sender, $reference, $amount, $currency, $id, 'matched', self::profile_detail($config, __('Payment matched and appointment marked paid.', 'vachr-appointments')));
		Vachr_Appointment_Booking::send_emails($id);
		Vachr_Appointment_Webhooks::fire('booking_paid', $id);
		if ($booking['status'] === 'pending') Vachr_Appointment_Webhooks::fire('booking_confirmed', $id);
		return 'matched';
	}

	private static function mailbox_key($config) {
		return '{' . $config['host'] . ':' . (int) $config['port'] . '/' . $config['encryption'] . '}' . $config['folder'] . '|' . hash('sha256', (string) $config['username']);
	}

	private static function reference_reservation_id($reference) {
		$reference = trim((string) $reference);
		if ($reference === '' || !preg_match('/^0*[0-9]{1,18}$/', $reference)) return 0;
		$id = (int) $reference;
		return $id > 0 ? $id : 0;
	}

	private static function message_exists($key) {
		global $wpdb;
		$table = esc_sql(Vachr_Appointment_DB::tables()['email_payment_messages']);
		return (bool) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE message_key=%s LIMIT 1", $key)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	private static function log_message($key, $uid, $email, $sender, $reference, $amount, $currency, $reservation_id, $status, $details) {
		global $wpdb;
		$table = esc_sql(Vachr_Appointment_DB::tables()['email_payment_messages']);
		$date = !empty($email['date']) && strtotime($email['date']) ? gmdate('Y-m-d H:i:s', strtotime($email['date'])) : null;
		$wpdb->insert($table, [
			'message_key' => $key, 'mailbox_uid' => $uid ?: null, 'message_date' => $date,
			'sender' => substr($sender, 0, 190), 'subject' => substr(sanitize_text_field($email['subject']), 0, 255),
			'parsed_reference' => substr($reference, 0, 190), 'parsed_amount' => $amount !== null ? number_format((float) $amount, 2, '.', '') : null,
			'parsed_currency' => preg_match('/^[A-Z]{3}$/', $currency) ? $currency : '', 'reservation_id' => $reservation_id ?: null,
			'status' => $status, 'details' => substr(sanitize_text_field($details), 0, 255),
		], ['%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s']); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	}

	private static function sender_specificity($sender, $allowlist) {
		$sender = strtolower(trim((string) $sender));
		$domain = strpos($sender, '@') !== false ? substr(strrchr($sender, '@'), 1) : '';
		$best = 0;
		foreach (preg_split('/[\r\n,]+/', (string) $allowlist) as $allowed) {
			$allowed = strtolower(trim($allowed));
			if ($allowed === '') continue;
			if ($sender === $allowed) $best = 2;
			elseif ($domain === $allowed) $best = max($best, 1);
		}
		return $best;
	}

	private static function sender_allowed($sender, $allowlist) {
		if (trim((string) $allowlist) === '') return true;
		$sender = strtolower(trim($sender));
		$domain = strpos($sender, '@') !== false ? substr(strrchr($sender, '@'), 1) : '';
		foreach (preg_split('/[\r\n,]+/', $allowlist) as $allowed) {
			$allowed = strtolower(trim($allowed));
			if ($allowed !== '' && ($sender === $allowed || $domain === $allowed)) return true;
		}
		return false;
	}

	private static function parse_reference($text, $config) {
		$text = trim(html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES, 'UTF-8'));
		foreach (self::reference_patterns($config) as $pattern) {
			$matches = [];
			if (@preg_match($pattern, $text, $matches) !== 1) continue;
			$value = trim((string) ($matches['reference'] ?? ($matches[1] ?? '')));
			$value = preg_replace('/\s+/u', '', $value);
			$value = preg_replace('/[^A-Za-z0-9._\/-]/', '', $value);
			if ($value !== '') return substr($value, 0, 190);
		}
		return '';
	}

	private static function reference_patterns($config) {
		$patterns = [];
		foreach ((array) $config['templates'] as $template) {
			if ($template === 'generic') $patterns[] = '~\b(?:payment\s*(?:reference|ref\.?)|reference|ref\.?)\b(?:\s|[:#=\-\\`])*(?<reference>[A-Z0-9][A-Z0-9._/\-]{0,118})~iu';
			if ($template === 'czech') $patterns[] = '~\b(?:variabiln(?:í|y)\s*symbol|var\.?\s*sym\.?|VS)\s*[:#=\-]?\s*(?<reference>\d{1,18})\b~iu';
			if ($template === 'international') $patterns[] = '~\b(?:Verwendungszweck|Zahlungsreferenz|Kundenreferenz|référence(?:\s+de\s+paiement)?|réf\.?|referencia(?:\s+de\s+pago)?|número\s+de\s+referencia|concepto|causale|referência|referencia\s+pagamento|payment\s*(?:reference|ref\.?|identifier)|transaction\s*reference|betalingskenmerk|betalingsreferentie|KID(?:-nummer)?|OCR(?:-?(?:referen[cs]e|nummer))?|viitenumero|viite|betalings-ID|tytuł\s+przelewu|tytułem|poziv\s+na\s+broj|közlemény)\s*[:#=\-]?\s*(?<reference>[A-Z0-9][A-Z0-9._/\-]{0,118})~iu';
		}
		foreach (preg_split('/\r\n|\r|\n/', $config['reference_patterns']) as $pattern) if ($pattern !== '' && @preg_match($pattern, '') !== false) $patterns[] = $pattern;
		return $patterns;
	}

	private static function parse_amount($text, $config) {
		$value = self::parse_value($text, $config['amount_patterns'], 'amount');
		if ($value === '') $value = self::parse_currency_symbol_amount($text)['amount'];
		if ($value === '') return null;
		$value = preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $value);
		$value = preg_replace('/[^0-9,.\-]/', '', $value);
		$comma = strrpos($value, ','); $dot = strrpos($value, '.');
		if ($comma !== false && $dot !== false) $value = $comma > $dot ? str_replace('.', '', $value) : str_replace(',', '', $value);
		if (strpos($value, ',') !== false) $value = str_replace(',', '.', $value);
		return is_numeric($value) && (float) $value >= 0 ? (float) $value : null;
	}

	private static function parse_currency($text, $config) {
		$value = strtoupper(self::parse_value($text, $config['currency_patterns'], 'currency'));
		if (preg_match('/^[A-Z]{3}$/', $value)) return $value;
		return self::parse_currency_symbol_amount($text)['currency'];
	}

	private static function parse_currency_symbol_amount($text) {
		$number = '[+-]?(?:[0-9]{1,3}(?:[\s\x{00A0}\x{202F},.][0-9]{3})+|[0-9]+)(?:[,.][0-9]{1,2})?';
		$pattern = '~(?:(?<symbol>€|£|\$|¥|₹|Kč|zł)\s*(?<amount>' . $number . ')|(?<amount_after>' . $number . ')\s*(?<symbol_after>€|£|\$|¥|₹|Kč|zł))~iu';
		$matches = [];
		if (@preg_match($pattern, wp_strip_all_tags((string) $text), $matches) !== 1) return ['amount' => '', 'currency' => ''];
		$symbol = (string) (!empty($matches['symbol']) ? $matches['symbol'] : ($matches['symbol_after'] ?? ''));
		$amount = (string) (!empty($matches['amount']) ? $matches['amount'] : ($matches['amount_after'] ?? ''));
		$currencies = ['€' => 'EUR', '£' => 'GBP', '$' => 'USD', '¥' => 'JPY', '₹' => 'INR', 'Kč' => 'CZK', 'kč' => 'CZK', 'zł' => 'PLN', 'ZŁ' => 'PLN'];
		return ['amount' => trim($amount), 'currency' => $currencies[$symbol] ?? ''];
	}

	private static function parse_value($text, $patterns, $capture) {
		$text = trim(html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES, 'UTF-8'));
		foreach (preg_split('/\r\n|\r|\n/', (string) $patterns) as $pattern) {
			$matches = [];
			if ($pattern === '' || @preg_match($pattern, $text, $matches) !== 1) continue;
			$value = trim(wp_strip_all_tags((string) ($matches[$capture] ?? ($matches[1] ?? ''))));
			if ($value !== '') return $value;
		}
		return '';
	}

	private static function parse_raw_email($raw) {
		$separator = strpos($raw, "\r\n\r\n"); $length = 4;
		if ($separator === false) { $separator = strpos($raw, "\n\n"); $length = 2; }
		if ($separator === false) return false;
		$headers = self::parse_headers(substr($raw, 0, $separator));
		$body = substr($raw, $separator + $length);
		$parts = self::decode_mime_part($headers, $body, 0);
		return ['from' => self::decode_header($headers['from'] ?? ''), 'subject' => self::decode_header($headers['subject'] ?? ''), 'date' => $headers['date'] ?? '', 'message_id' => trim((string) ($headers['message-id'] ?? ''), "<> \t\r\n"), 'body' => substr(implode("\n", $parts), 0, 512000)];
	}

	private static function parse_headers($raw) {
		$raw = preg_replace('/\r?\n[ \t]+/', ' ', (string) $raw); $headers = [];
		foreach (preg_split('/\r?\n/', $raw) as $line) {
			$colon = strpos($line, ':'); if ($colon === false) continue;
			$name = strtolower(trim(substr($line, 0, $colon))); if ($name === '') continue;
			$value = trim(substr($line, $colon + 1)); $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
		}
		return $headers;
	}

	private static function decode_mime_part($headers, $body, $depth) {
		if ($depth > 8 || stripos((string) ($headers['content-disposition'] ?? ''), 'attachment') === 0) return [];
		$type = (string) ($headers['content-type'] ?? 'text/plain');
		if (preg_match('/^multipart\/[^;]+.*?boundary\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $type, $match)) {
			$boundary = $match[1] !== '' ? $match[1] : $match[2]; $parts = [];
			foreach (explode('--' . $boundary, (string) $body) as $chunk) {
				$chunk = ltrim($chunk, "\r\n"); if ($chunk === '' || strpos($chunk, '--') === 0) continue;
				$split = strpos($chunk, "\r\n\r\n"); $length = 4;
				if ($split === false) { $split = strpos($chunk, "\n\n"); $length = 2; }
				if ($split !== false) $parts = array_merge($parts, self::decode_mime_part(self::parse_headers(substr($chunk, 0, $split)), substr($chunk, $split + $length), $depth + 1));
			}
			return $parts;
		}
		if (!preg_match('/^text\/(plain|html)\b/i', $type, $match)) return [];
		$encoding = strtolower(trim((string) ($headers['content-transfer-encoding'] ?? '')));
		if ($encoding === 'base64') $body = base64_decode((string) $body, true) ?: '';
		elseif ($encoding === 'quoted-printable') $body = quoted_printable_decode((string) $body);
		if (preg_match('/charset\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $type, $charset)) {
			$charset = $charset[1] !== '' ? $charset[1] : $charset[2];
			if (function_exists('iconv')) { $converted = @iconv($charset, 'UTF-8//IGNORE', (string) $body); if ($converted !== false) $body = $converted; }
		}
		if (strtolower($match[1]) === 'html') $body = html_entity_decode(wp_strip_all_tags($body), ENT_QUOTES, 'UTF-8');
		return trim((string) $body) !== '' ? [preg_replace('/[ \t]+/', ' ', (string) $body)] : [];
	}

	private static function decode_header($value) {
		return preg_replace_callback('/=\?([^?]+)\?([bq])\?([^?]*)\?=/i', static function ($match) {
			$decoded = strtolower($match[2]) === 'b' ? base64_decode($match[3], true) : quoted_printable_decode(str_replace('_', ' ', $match[3]));
			if ($decoded === false) return $match[0];
			if (strtolower($match[1]) !== 'utf-8' && function_exists('iconv')) { $converted = @iconv($match[1], 'UTF-8//IGNORE', $decoded); if ($converted !== false) $decoded = $converted; }
			return $decoded;
		}, (string) $value);
	}

	private static function email_from_value($from) {
		if (preg_match('/<([^>]+)>/', (string) $from, $match)) return sanitize_email($match[1]);
		return sanitize_email($from);
	}

	private static function save_last_result($result) {
		update_option(self::OPTION_PREFIX . 'last_run_at', current_time('mysql'));
		update_option(self::OPTION_PREFIX . 'last_result', sanitize_text_field((string) ($result['message'] ?? '')));
	}

	private static function result_error($message) {
		return ['type' => 'error', 'processed' => 0, 'matched' => 0, 'unmatched' => 0, 'ignored' => 0, 'message' => $message];
	}
}

Vachr_Appointment_Email_Payment_Import::init();
