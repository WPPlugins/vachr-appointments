<?php
/**
 * Create a Gutenberg page containing the appointment booking block.
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Page_Wizard {
	const PAGE = 'vachr-appointment-create-page';
	const ACTION = 'vachr_appointment_create_page';

	public static function init() {
		add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
		add_action('admin_post_' . self::ACTION, [__CLASS__, 'handle']);
	}

	public static function enqueue($hook) {
		if (strpos((string) $hook, self::PAGE) === false) return;
		$css = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointments.css';
		$js = VACHR_APPOINTMENTS_PLUGIN_DIR . 'assets/appointment-page-wizard.js';
		wp_enqueue_style('vachr-appointments-admin', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointments.css', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($css));
		wp_enqueue_script('vachr-appointment-page-wizard', VACHR_APPOINTMENTS_PLUGIN_URL . 'assets/appointment-page-wizard.js', [], VACHR_APPOINTMENTS_VERSION . '.' . (string) @filemtime($js), true);
		wp_localize_script('vachr-appointment-page-wizard', 'VachrAppointmentPageWizard', [
			'providers' => self::provider_options(),
			'serviceProviders' => self::service_provider_map(),
			'titles' => [
				'default' => __('Book an appointment', 'vachr-appointments'),
				/* translators: %s: provider name inserted by the page wizard in JavaScript. */
				'provider' => sprintf(__('Book with %s', 'vachr-appointments'), '%s'),
				/* translators: %s: service name inserted by the page wizard in JavaScript. */
				'service' => sprintf(__('Book %s', 'vachr-appointments'), '%s'),
			],
		]);
	}

	private static function provider_options() {
		$out = [];
		$language = Vachr_Appointment_Util::lang_code(determine_locale());
		$active_services = array_fill_keys(array_keys(Vachr_Appointment_Data::services(true)), true);
		foreach (Vachr_Appointment_Data::providers(true) as $provider) {
			if (!array_intersect_key($provider['offers'], $active_services)) continue;
			$out[] = ['value' => (int) $provider['id'], 'label' => Vachr_Appointment_Util::text($provider, $language)];
		}
		return $out;
	}

	private static function service_provider_map() {
		$map = [];
		foreach (Vachr_Appointment_Data::providers(true) as $provider) {
			foreach (array_keys($provider['offers']) as $service_id) {
				$service_id = (int) $service_id;
				$service = Vachr_Appointment_Data::get_service($service_id);
				if (!$service || $service['status'] !== 'active') continue;
				$map[$service_id][] = (int) $provider['id'];
			}
		}
		return $map;
	}

	private static function available_services() {
		$services = Vachr_Appointment_Data::services(true);
		$map = self::service_provider_map();
		$language = Vachr_Appointment_Util::lang_code(determine_locale());
		$out = [];
		foreach ($services as $service) {
			if (empty($map[$service['id']])) continue;
			$out[] = ['id' => (int) $service['id'], 'label' => Vachr_Appointment_Util::text($service, $language)];
		}
		return $out;
	}

	public static function render() {
		if (!current_user_can('edit_pages')) return;
		$providers = self::provider_options();
		$services = self::available_services();
		$languages = Vachr_Appointment_Util::languages();
		$currencies = Vachr_Appointment_Util::available_currencies();
		$base_currency = Vachr_Appointment_Util::base_currency();
		$selected_language = Vachr_Appointment_Util::lang_code(determine_locale());
		if (!isset($languages[$selected_language])) $selected_language = (string) reset($languages);
		$intro_default = __('Choose a service and a time that suits you. We will confirm your appointment by email.', 'vachr-appointments');
		?>
		<div class="wrap vachr-appointment-page-wizard-wrap">
			<h1><?php esc_html_e('Create appointment page', 'vachr-appointments'); ?></h1>
			<p><?php esc_html_e('Create an editable WordPress page with the Vachr Appointments booking form. You can continue editing its content in Gutenberg.', 'vachr-appointments'); ?></p>
			<?php if (!$providers || !$services) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e('Add an active provider and assign at least one active service before creating a booking page.', 'vachr-appointments'); ?> <a href="<?php echo esc_url(add_query_arg(['page' => Vachr_Appointment_Admin::EDIT_PAGE], admin_url('admin.php'))); ?>"><?php esc_html_e('Add provider', 'vachr-appointments'); ?></a> · <a href="<?php echo esc_url(add_query_arg(['page' => Vachr_Appointment_Admin::SERVICES_PAGE], admin_url('admin.php'))); ?>"><?php esc_html_e('Manage services', 'vachr-appointments'); ?></a></p></div>
			<?php else : ?>
			<form class="vstrb-page-wizard vap-page-wizard" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
				<?php wp_nonce_field(self::ACTION, self::ACTION . '_nonce'); ?>
				<ol class="vstrb-page-wizard__progress" aria-label="<?php esc_attr_e('Page creation progress', 'vachr-appointments'); ?>">
					<li class="is-active" data-vap-page-progress="0"><span>1</span><?php esc_html_e('Booking options', 'vachr-appointments'); ?></li>
					<li data-vap-page-progress="1"><span>2</span><?php esc_html_e('Language and currency', 'vachr-appointments'); ?></li>
					<li data-vap-page-progress="2"><span>3</span><?php esc_html_e('Page content', 'vachr-appointments'); ?></li>
				</ol>
				<section data-vap-page-step="0">
					<h2><?php esc_html_e('Choose what visitors can book', 'vachr-appointments'); ?></h2>
					<p><label><strong><?php esc_html_e('Page title', 'vachr-appointments'); ?></strong><br><input type="text" name="page_title" class="regular-text" required value="<?php echo esc_attr__('Book an appointment', 'vachr-appointments'); ?>" data-vap-page-title></label></p>
					<div class="vstrb-page-wizard__fields"><p><label><strong><?php esc_html_e('Provider', 'vachr-appointments'); ?></strong><br><select name="provider"><option value="0" data-title=""><?php esc_html_e('All providers', 'vachr-appointments'); ?></option><?php foreach ($providers as $provider) : ?><option value="<?php echo (int) $provider['value']; ?>" data-title="<?php echo esc_attr($provider['label']); ?>"><?php echo esc_html($provider['label']); ?></option><?php endforeach; ?></select></label></p>
						<p><label><strong><?php esc_html_e('Service', 'vachr-appointments'); ?></strong><br><select name="service" data-vap-page-service><option value="0" data-title=""><?php esc_html_e('All services', 'vachr-appointments'); ?></option><?php foreach ($services as $service) : ?><option value="<?php echo (int) $service['id']; ?>" data-title="<?php echo esc_attr($service['label']); ?>"><?php echo esc_html($service['label']); ?></option><?php endforeach; ?></select></label></p></div>
					<p class="description"><?php esc_html_e('Leave either option at its default to let visitors choose from all active providers or services.', 'vachr-appointments'); ?></p>
				</section>
				<section data-vap-page-step="1" hidden>
					<h2><?php esc_html_e('Set the form language and currency', 'vachr-appointments'); ?></h2>
					<div class="vstrb-page-wizard__fields"><p><label><strong><?php esc_html_e('Language', 'vachr-appointments'); ?></strong><br><select name="language" required><?php foreach ($languages as $language) : ?><option value="<?php echo esc_attr($language); ?>" <?php selected($selected_language, $language); ?>><?php echo esc_html(strtoupper($language)); ?></option><?php endforeach; ?></select></label></p>
					<p><label><strong><?php esc_html_e('Currency', 'vachr-appointments'); ?></strong><br><select name="currency" required><?php foreach ($currencies as $currency) : ?><option value="<?php echo esc_attr($currency); ?>" <?php selected($base_currency, $currency); ?>><?php echo esc_html($currency); ?></option><?php endforeach; ?></select></label></p></div>
					<p class="description"><?php esc_html_e('These values are stored on the booking form block and can be changed later in the page editor.', 'vachr-appointments'); ?></p>
				</section>
				<section data-vap-page-step="2" hidden>
					<h2><?php esc_html_e('Choose the page content', 'vachr-appointments'); ?></h2>
					<fieldset class="vap-page-wizard__layouts"><legend><strong><?php esc_html_e('Starting layout', 'vachr-appointments'); ?></strong></legend>
						<label><input type="radio" name="layout" value="form_only" checked><span><strong><?php esc_html_e('Booking form only', 'vachr-appointments'); ?></strong><small><?php esc_html_e('A clean page focused on choosing a service and appointment time.', 'vachr-appointments'); ?></small></span></label>
						<label><input type="radio" name="layout" value="intro_form"><span><strong><?php esc_html_e('Introduction and booking form', 'vachr-appointments'); ?></strong><small><?php esc_html_e('Add a short editable introduction above the booking form.', 'vachr-appointments'); ?></small></span></label>
					</fieldset>
					<p data-vap-page-intro hidden><label><strong><?php esc_html_e('Introduction text', 'vachr-appointments'); ?></strong><br><textarea class="large-text" rows="4" name="intro" disabled><?php echo esc_textarea($intro_default); ?></textarea></label></p>
					<?php if (current_user_can('publish_pages')) : ?><p><label><input type="checkbox" name="publish_page" value="1"> <?php esc_html_e('Publish the page immediately', 'vachr-appointments'); ?></label></p><p class="description"><?php esc_html_e('If left unchecked, the page will be created as a draft.', 'vachr-appointments'); ?></p><?php else : ?><p class="description"><?php esc_html_e('The page will be created as a draft.', 'vachr-appointments'); ?></p><?php endif; ?>
				</section>
				<div class="vstrb-page-wizard__actions"><button type="button" class="button" data-vap-page-prev hidden><?php esc_html_e('Previous step', 'vachr-appointments'); ?></button><span></span><button type="button" class="button button-primary" data-vap-page-next><?php esc_html_e('Next step', 'vachr-appointments'); ?></button><button type="submit" class="button button-primary" data-vap-page-create hidden><?php esc_html_e('Create and edit page', 'vachr-appointments'); ?></button></div>
			</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function handle() {
		if (!current_user_can('edit_pages')) wp_die(esc_html__('You are not allowed to create pages.', 'vachr-appointments'), 403);
		check_admin_referer(self::ACTION, self::ACTION . '_nonce');
		$providers = Vachr_Appointment_Data::providers(true);
		$services = Vachr_Appointment_Data::services(true);
		$provider_raw = isset($_POST['provider']) && is_scalar($_POST['provider']) ? wp_unslash($_POST['provider']) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Converted to an absolute integer below.
		$service_raw = isset($_POST['service']) && is_scalar($_POST['service']) ? wp_unslash($_POST['service']) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Converted to an absolute integer below.
		$provider_id = absint($provider_raw);
		$service_id = absint($service_raw);
		if ($provider_id && !isset($providers[$provider_id])) wp_die(esc_html__('Select a valid active provider.', 'vachr-appointments'));
		if ($service_id && (!isset($services[$service_id]) || !Vachr_Appointment_Data::offers_for_service($service_id, $provider_id))) wp_die(esc_html__('Select an active service available from the chosen provider.', 'vachr-appointments'));
		$languages = Vachr_Appointment_Util::languages();
		$language_raw = isset($_POST['language']) && is_scalar($_POST['language']) ? wp_unslash($_POST['language']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated against the supported language list below.
		$language = Vachr_Appointment_Util::lang_code($language_raw);
		if (!isset($languages[$language])) $language = (string) reset($languages);
		$currencies = Vachr_Appointment_Util::available_currencies();
		$currency_raw = isset($_POST['currency']) && is_scalar($_POST['currency']) ? wp_unslash($_POST['currency']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized and checked against supported currency codes below.
		$currency = strtoupper(sanitize_text_field($currency_raw));
		if (!in_array($currency, $currencies, true)) $currency = Vachr_Appointment_Util::base_currency();
		$title_raw = isset($_POST['page_title']) && is_scalar($_POST['page_title']) ? wp_unslash($_POST['page_title']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized as plain text below.
		$title = sanitize_text_field($title_raw);
		if ($title === '') $title = __('Book an appointment', 'vachr-appointments');
		$layout_raw = isset($_POST['layout']) && is_scalar($_POST['layout']) ? wp_unslash($_POST['layout']) : 'form_only'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized and allowlisted below.
		$layout = sanitize_key($layout_raw);
		if (!in_array($layout, ['form_only', 'intro_form'], true)) $layout = 'form_only';
		$content = '';
		if ($layout === 'intro_form') {
			$intro_raw = isset($_POST['intro']) && is_scalar($_POST['intro']) ? wp_unslash($_POST['intro']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized as plain text below.
			$intro = sanitize_textarea_field($intro_raw);
			if ($intro !== '') $content .= '<!-- wp:paragraph --><p>' . nl2br(esc_html($intro)) . "</p><!-- /wp:paragraph -->\n\n";
		}
		$attributes = ['provider' => $provider_id, 'service' => $service_id, 'language' => $language, 'currency' => $currency];
		$content .= '<!-- wp:' . Vachr_Appointment_Block::NAME . ' ' . wp_json_encode($attributes) . ' /-->';
		$publish = !empty($_POST['publish_page']) && current_user_can('publish_pages');
		$page_id = wp_insert_post([
			'post_type' => 'page',
			'post_status' => $publish ? 'publish' : 'draft',
			'post_title' => $title,
			'post_content' => $content,
			'post_author' => get_current_user_id(),
		], true);
		if (is_wp_error($page_id)) wp_die(esc_html($page_id->get_error_message()));
		update_post_meta($page_id, '_vachr_appointment_page', 1);
		update_post_meta($page_id, '_vachr_appointment_page_provider', $provider_id);
		update_post_meta($page_id, '_vachr_appointment_page_service', $service_id);
		wp_safe_redirect(add_query_arg(['post' => (int) $page_id, 'action' => 'edit', 'vap_page_created' => '1'], admin_url('post.php')));
		exit;
	}
}

Vachr_Appointment_Page_Wizard::init();
