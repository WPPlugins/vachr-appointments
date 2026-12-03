<?php
/** Pure evaluation of reservation deposit rules. */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Deposit_Rules {
	const OPTION = 'vachr_appointment_deposit_rules';
	const HOLD_OPTION = 'vachr_appointment_deposit_hold_minutes';
	const ENABLED_OPTION = 'vachr_appointment_deposit_processing_enabled';
	const PROVIDER_OPTION_PREFIX = 'vachr_appointment_deposit_provider_';

	/** Currencies whose charges must be whole units. */
	public static function whole_unit_currency($currency) {
		return in_array(strtoupper((string) $currency), ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'], true);
	}

	public static function provider_settings($provider_id) {
		$value = get_option(self::PROVIDER_OPTION_PREFIX . (int) $provider_id, []);
		$value = is_array($value) ? $value : [];
		$mode = in_array($value['mode'] ?? '', ['inherit', 'override', 'disabled'], true) ? $value['mode'] : 'inherit';
		$hold_minutes = max(0, min(43200, (int) ($value['hold_minutes'] ?? 0)));
		return ['mode' => $mode, 'rules' => self::sanitize($value['rules'] ?? []), 'hold_minutes' => $hold_minutes];
	}

	public static function hold_minutes($provider_id) {
		$provider = self::provider_settings($provider_id);
		if ($provider['hold_minutes'] > 0) return $provider['hold_minutes'];
		return max(1, min(43200, (int) get_option(self::HOLD_OPTION, 1440)));
	}

	public static function calculate_configured($provider_id, array $booking) {
		$global = self::sanitize(get_option(self::OPTION, []));
		return self::calculate($global, self::provider_settings($provider_id), $booking);
	}
	/** Render one reusable rule editor for the global and provider settings. */
	public static function render_editor($name, array $rules, array $services, array $currencies) {
		echo '<input type="hidden" name="' . esc_attr($name) . '_present" value="1">';
		echo '<div data-vap-repeater data-next-index="' . count($rules) . '">';
		foreach (array_values($rules) as $index => $rule) self::render_row($name, $index, $rule, $services, $currencies);
		echo '</div><template data-vap-repeater-template>';
		self::render_row($name, '__INDEX__', [], $services, $currencies);
		echo '</template><p><button type="button" class="button" data-vap-repeater-add>' . esc_html__('Add deposit rule', 'vachr-appointments') . '</button></p>';
	}

	private static function render_row($name, $index, array $rule, array $services, array $currencies) {
		$prefix = $name . '[' . $index . ']';
		$select = static function ($key, $label, array $choices) use ($prefix, $rule) {
			echo '<label>' . esc_html($label) . ' <select name="' . esc_attr($prefix . '[' . $key . ']') . '">';
			foreach ($choices as $value => $text) echo '<option value="' . esc_attr((string) $value) . '"' . selected((string) ($rule[$key] ?? ''), (string) $value, false) . '>' . esc_html($text) . '</option>';
			echo '</select></label> ';
		};
		echo '<div class="vap-repeater__item" data-vap-deposit-rule style="border:1px solid #ccd0d4;padding:12px;margin:8px 0">';
		echo '<label><input type="checkbox" name="' . esc_attr($prefix . '[enabled]') . '" value="1"' . checked(!isset($rule['enabled']) || !empty($rule['enabled']), true, false) . '> ' . esc_html__('Enabled', 'vachr-appointments') . '</label><br>';
		$service_choices = ['0' => __('Any service', 'vachr-appointments')];
		foreach ($services as $service) $service_choices[(string) $service['id']] = $service['name'];
		$select('service_id', __('Service', 'vachr-appointments'), $service_choices);
		$select('complexity', __('Complexity', 'vachr-appointments'), ['' => __('Any', 'vachr-appointments')] + Vachr_Appointment_Data::complexity_labels());
		$select('reliability', __('Reliability', 'vachr-appointments'), ['' => __('Any', 'vachr-appointments'), 'unassessed' => __('Not assessed', 'vachr-appointments'), 'unreliable' => __('Unreliable', 'vachr-appointments'), 'normal' => __('Normal reliability', 'vachr-appointments'), 'reliable' => __('Reliable', 'vachr-appointments')]);
		echo '<br><label>' . esc_html__('Price greater than', 'vachr-appointments') . ' <input type="number" min="0" step="0.01" name="' . esc_attr($prefix . '[minimum_price]') . '" value="' . esc_attr((string) ($rule['minimum_price'] ?? '')) . '"></label> ';
		$choices = ['' => __('Choose currency', 'vachr-appointments')];
		foreach ($currencies as $currency) $choices[$currency] = $currency;
		if (!empty($rule['currency']) && !isset($choices[$rule['currency']])) $choices[$rule['currency']] = $rule['currency'];
		$select('currency', __('Currency', 'vachr-appointments'), $choices);
		$select('type', __('Deposit', 'vachr-appointments'), ['full' => __('Full price', 'vachr-appointments'), 'percent' => __('Percentage', 'vachr-appointments'), 'fixed' => __('Fixed amount', 'vachr-appointments')]);
		echo '<label>' . esc_html__('Amount or percent', 'vachr-appointments') . ' <input type="number" min="0" step="0.01" name="' . esc_attr($prefix . '[value]') . '" value="' . esc_attr((string) ($rule['value'] ?? '')) . '"></label> ';
		echo '<button type="button" class="button" data-vap-repeater-remove>' . esc_html__('Remove', 'vachr-appointments') . '</button></div>';
	}
	/** Normalize administrator input before persisting a set of rules. */
	public static function sanitize($rules) {
		$result = [];
		foreach (array_slice(is_array($rules) ? $rules : [], 0, 100) as $rule) {
			if (!is_array($rule)) continue;
			$type = is_string($rule['type'] ?? null) ? $rule['type'] : '';
			if (!in_array($type, ['full', 'percent', 'fixed'], true)) continue;
			$value = is_numeric($rule['value'] ?? null) ? max(0, min(99999999, (float) $rule['value'])) : 0;
			if ($type === 'percent') $value = min(100, $value);
			$currency = strtoupper(is_string($rule['currency'] ?? null) ? trim($rule['currency']) : '');
			if (!preg_match('/^[A-Z]{3}$/', $currency)) $currency = '';
			$minimum = is_numeric($rule['minimum_price'] ?? null) ? max(0, min(99999999, (float) $rule['minimum_price'])) : 0;
			// Currency is mandatory whenever a rule contains a monetary value.
			if (($type === 'fixed' || $minimum > 0) && $currency === '') continue;
			if ($type !== 'full' && $value <= 0) continue;
			$complexity = is_string($rule['complexity'] ?? null) ? $rule['complexity'] : '';
			$reliability = is_string($rule['reliability'] ?? null) ? $rule['reliability'] : '';
			// Invalid conditions must not silently broaden a rule.
			if ($complexity !== '' && !in_array($complexity, ['simple', 'medium', 'complex'], true)) continue;
			if ($reliability !== '' && !in_array($reliability, ['unreliable', 'normal', 'reliable', 'unassessed'], true)) continue;
			$service_id = $rule['service_id'] ?? 0;
			if (!is_scalar($service_id) || !preg_match('/^\d+$/', (string) $service_id)) continue;
			$result[] = [
				'enabled' => empty($rule['enabled']) ? 0 : 1,
				'service_id' => (int) $service_id,
				'complexity' => $complexity,
				'reliability' => $reliability,
				'type' => $type,
				'value' => round($value, 2),
				'currency' => $currency,
				'minimum_price' => round($minimum, 2),
			];
		}
		return $result;
	}
	/**
	 * Evaluate all applicable rules and return the largest required deposit.
	 * Fixed amounts and price thresholds are in the rule's explicit currency.
	 * Provider rules replace the global rules when the provider uses override mode.
	 */
	public static function calculate(array $global, array $provider, array $booking) {
		$mode = $provider['mode'] ?? 'inherit';
		if ($mode === 'disabled') return 0.0;
		$rules = $mode === 'override' ? ($provider['rules'] ?? []) : $global;
		$total = max(0.0, (float) ($booking['total'] ?? 0));
		$currency = strtoupper((string) ($booking['currency'] ?? ''));
		$maximum = 0.0;
		foreach ((array) $rules as $rule) {
			if (!is_array($rule) || empty($rule['enabled'])) continue;
			if (!empty($rule['service_id']) && (int) $rule['service_id'] !== (int) ($booking['service_id'] ?? 0)) continue;
			if (!empty($rule['complexity']) && $rule['complexity'] !== ($booking['complexity'] ?? '')) continue;
			$reliability = (string) ($booking['reliability'] ?? '');
			if ($reliability === '') $reliability = 'unassessed';
			if (!empty($rule['reliability']) && $rule['reliability'] !== $reliability) continue;
			$rule_currency = strtoupper((string) ($rule['currency'] ?? ''));
			$type = $rule['type'] ?? '';
			$minimum = (float) ($rule['minimum_price'] ?? 0);
			if (($type === 'fixed' || $minimum > 0) && ($rule_currency === '' || $rule_currency !== $currency)) continue;
			if ($minimum > 0 && $total <= $minimum) continue;
			$value = max(0.0, (float) ($rule['value'] ?? 0));
			if ($type === 'full') $amount = $total;
			elseif ($type === 'percent') $amount = $total * min(100.0, $value) / 100;
			elseif ($type === 'fixed') $amount = $value;
			else continue;
			$maximum = max($maximum, round($amount, 2));
		}
		if (self::whole_unit_currency($currency) && $maximum > 0) $maximum = ceil($maximum - 0.000001);
		return min($total, $maximum);
	}
}
