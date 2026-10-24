<?php
/**
 * Signed arithmetic challenges for the public booking form.
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */
if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Captcha {
	public static function generate() {
		$operator = wp_rand(0, 1) ? '+' : '-';
		if ($operator === '+') {
			$a = wp_rand(1, 9);
			$b = wp_rand(1, 9);
			$result = $a + $b;
		} else {
			$a = wp_rand(3, 9);
			$b = wp_rand(1, $a - 1);
			$result = $a - $b;
		}
		$expires = time() + 1800;
		$payload = $result . '|' . $expires;
		$token = $payload . '|' . hash_hmac('sha256', $payload, wp_salt('auth'));
		/* translators: 1: first number, 2: arithmetic operator, 3: second number. */
		$question = sprintf(__('Security check: %1$d %2$s %3$d = ?', 'vachr-appointments'), $a, $operator, $b);

		return ['question' => $question, 'token' => $token];
	}

	public static function verify($token, $answer) {
		$parts = explode('|', (string) $token);
		if (count($parts) !== 3) return false;
		[$result, $expires, $signature] = $parts;
		$payload = $result . '|' . $expires;
		if (!hash_equals(hash_hmac('sha256', $payload, wp_salt('auth')), $signature)) return false;
		if (time() > (int) $expires) return false;

		return (int) trim((string) $answer) === (int) $result;
	}
}
