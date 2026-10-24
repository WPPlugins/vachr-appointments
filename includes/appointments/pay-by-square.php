<?php
/**
 * Slovak PAY by square payload encoder.
 *
 * The payment data is tab-separated, prefixed with its CRC32, compressed with raw LZMA1
 * (lc=3, lp=0, pb=2, 128 KiB dictionary) and encoded as base32hex. The compressor is a
 * minimal literal-only LZMA encoder: the payload is only ~100 bytes, so compression ratio
 * does not matter, and it avoids depending on the PHP lzma extension or the xz binary.
 *
 * @package Vachr Appointments
 * @license GPLv2 or later
 */

if (!defined('ABSPATH')) exit;

class Vachr_Appointment_Pay_By_Square {
	const LC = 3;
	const PB = 2;
	const DICT_SIZE = 131072;

	private $out = '';
	private $low = 0;
	private $range = 0xFFFFFFFF;
	private $cache = 0;
	private $cache_size = 1;
	private $probs = [];

	public static function payload($amount, $currency, $variable_symbol, $note, $iban, $beneficiary) {
		$fields = [
			'',                                   // invoice id
			'1',                                  // number of payments
			'1',                                  // payment order
			number_format((float) $amount, 2, '.', ''),
			strtoupper((string) $currency),
			gmdate('Ymd'),                        // due date
			(string) $variable_symbol,
			'',                                   // constant symbol
			'',                                   // specific symbol
			'',                                   // originator reference
			(string) $note,
			'1',                                  // number of bank accounts
			(string) $iban,
			'',                                   // BIC
			'0',                                  // standing order extension
			'0',                                  // direct debit extension
			(string) $beneficiary,
			'',
			'',
		];
		$data = implode("\t", $fields);

		$checksum = pack('V', crc32($data));
		$raw = $checksum . $data;

		$encoder = new self();
		$compressed = $encoder->compress($raw);

		return self::base32hex("\x00\x00" . pack('v', strlen($raw)) . $compressed);
	}

	public static function base32hex($bytes) {
		$alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUV';
		$bits = '';
		$length = strlen($bytes);
		for ($i = 0; $i < $length; $i++) {
			$bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
		}
		$bits .= str_repeat('0', (5 - strlen($bits) % 5) % 5);

		$result = '';
		foreach (str_split($bits, 5) as $chunk) {
			$result .= $alphabet[bindec($chunk)];
		}
		return $result;
	}

	/**
	 * Raw LZMA1 stream (no header) made of literals followed by an end-of-payload marker.
	 */
	public function compress($data) {
		$this->out = '';
		$this->low = 0;
		$this->range = 0xFFFFFFFF;
		$this->cache = 0;
		$this->cache_size = 1;
		$this->probs = [];

		$pos_mask = (1 << self::PB) - 1;
		$previous = 0;
		$length = strlen($data);

		for ($pos = 0; $pos < $length; $pos++) {
			$pos_state = $pos & $pos_mask;
			$this->bit('match0_' . $pos_state, 0);

			$byte = ord($data[$pos]);
			$base = 'lit_' . ($previous >> (8 - self::LC)) . '_';
			$symbol = 1;
			for ($i = 7; $i >= 0; $i--) {
				$bit = ($byte >> $i) & 1;
				$this->bit($base . $symbol, $bit);
				$symbol = ($symbol << 1) | $bit;
			}
			$previous = $byte;
		}

		// End-of-payload marker: match, not rep, length 2, distance 0xFFFFFFFF.
		$pos_state = $length & $pos_mask;
		$this->bit('match0_' . $pos_state, 1);
		$this->bit('rep0', 0);
		$this->bit('len_choice', 0);
		$this->tree('len_low_' . $pos_state . '_', 3, 0);
		$this->tree('slot_', 6, 63);
		$this->direct_bits(0x3FFFFFF, 26);
		$this->reverse_tree('align_', 4, 15);

		for ($i = 0; $i < 5; $i++) {
			$this->shift_low();
		}
		return $this->out;
	}

	private function bit($key, $bit) {
		$p = $this->probs[$key] ?? 1024;
		$bound = ($this->range >> 11) * $p;
		if ($bit === 0) {
			$this->range = $bound;
			$this->probs[$key] = $p + ((2048 - $p) >> 5);
		} else {
			$this->low += $bound;
			$this->range -= $bound;
			$this->probs[$key] = $p - ($p >> 5);
		}
		$this->normalize();
	}

	private function tree($prefix, $bits, $symbol) {
		$m = 1;
		for ($i = $bits - 1; $i >= 0; $i--) {
			$bit = ($symbol >> $i) & 1;
			$this->bit($prefix . $m, $bit);
			$m = ($m << 1) | $bit;
		}
	}

	private function reverse_tree($prefix, $bits, $symbol) {
		$m = 1;
		for ($i = 0; $i < $bits; $i++) {
			$bit = ($symbol >> $i) & 1;
			$this->bit($prefix . $m, $bit);
			$m = ($m << 1) | $bit;
		}
	}

	private function direct_bits($value, $bits) {
		for ($i = $bits - 1; $i >= 0; $i--) {
			$this->range >>= 1;
			if (($value >> $i) & 1) {
				$this->low += $this->range;
			}
			$this->normalize();
		}
	}

	private function normalize() {
		while ($this->range < 0x1000000) {
			$this->range = ($this->range << 8) & 0xFFFFFFFF;
			$this->shift_low();
		}
	}

	private function shift_low() {
		if ($this->low < 0xFF000000 || $this->low > 0xFFFFFFFF) {
			$carry = $this->low >> 32;
			$temp = $this->cache;
			do {
				$this->out .= chr(($temp + $carry) & 0xFF);
				$temp = 0xFF;
			} while (--$this->cache_size !== 0);
			$this->cache = ($this->low >> 24) & 0xFF;
		}
		$this->cache_size++;
		$this->low = ($this->low & 0x00FFFFFF) << 8;
	}
}
