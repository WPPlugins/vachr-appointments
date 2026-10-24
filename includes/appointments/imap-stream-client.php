<?php
/**
 * Minimal IMAP client implemented with PHP streams for hosts without ext-imap.
 *
 * @package Vachr Appointments
 */
if (!defined('ABSPATH')) exit;

final class Vachr_Appointment_IMAP_Stream_Client {
	private $stream = null;
	private $tag_number = 0;

	public function __construct($host, $port, $encryption, $username, $password, $folder) {
		if (!function_exists('stream_socket_client')) throw new RuntimeException('PHP stream_socket_client() is unavailable or disabled by the hosting provider.');
		$target_host = strpos($host, ':') !== false && $host[0] !== '[' ? '[' . $host . ']' : $host;
		$context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
		$address = $encryption === 'ssl' ? 'ssl://' . $target_host . ':' . (int) $port : 'tcp://' . $target_host . ':' . (int) $port;
		$error_code = 0;
		$error_message = '';
		error_clear_last();
		$this->stream = @stream_socket_client($address, $error_code, $error_message, 20, STREAM_CLIENT_CONNECT, $context);
		if (!$this->stream) {
			$last_error = error_get_last();
			$reason = $error_message ?: (!empty($last_error['message']) ? sanitize_text_field($last_error['message']) : 'PHP provided no socket error details');
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is logged or shown in an admin notice and is escaped by its renderer, not HTML output here.
			throw new RuntimeException(sprintf('Socket connection to %s:%d failed (code %d): %s', $target_host, (int) $port, (int) $error_code, $reason));
		}
		stream_set_timeout($this->stream, 30);
		$greeting = fgets($this->stream, 8192);
		if ($greeting === false || stripos($greeting, '* OK') !== 0 && stripos($greeting, '* PREAUTH') !== 0) {
			$reason = $greeting === false ? $this->stream_failure_reason() : sanitize_text_field(trim($greeting));
			$this->close();
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This is diagnostic exception text, not HTML output.
			throw new RuntimeException('IMAP greeting failed: ' . ($reason !== '' ? $reason : 'server returned an unexpected response'));
		}
		if ($encryption === 'tls') {
			$this->command('STARTTLS');
			error_clear_last();
			if (!stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
				$last_error = error_get_last();
				$this->close();
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This is diagnostic exception text, not HTML output.
				throw new RuntimeException('STARTTLS negotiation failed: ' . (!empty($last_error['message']) ? sanitize_text_field($last_error['message']) : 'TLS handshake was rejected'));
			}
		}
		if (stripos($greeting, '* PREAUTH') !== 0) {
			$this->command('LOGIN ' . $this->quote($username) . ' ' . $this->quote($password));
		}
		$this->command('SELECT ' . $this->quote($folder));
	}

	public function search_unseen($limit) {
		$response = $this->command('UID SEARCH UNSEEN');
		if (!preg_match('/^\* SEARCH(?:\s+([0-9 ]+))?/mi', $response['text'], $matches)) throw new RuntimeException('IMAP SEARCH failed: server returned no SEARCH result line.');
		$uids = !empty($matches[1]) ? preg_split('/\s+/', trim($matches[1])) : [];
		return array_slice(array_values(array_filter(array_map('intval', $uids))), 0, (int) $limit);
	}

	public function fetch_message($uid) {
		$response = $this->command('UID FETCH ' . (int) $uid . ' (UID BODY.PEEK[])');
		if (!isset($response['literals'][0]) || $response['literals'][0] === '') throw new RuntimeException('IMAP FETCH failed: server returned an empty email body.');
		return $response['literals'][0];
	}

	public function mark_seen($uid) {
		$this->command('UID STORE ' . (int) $uid . ' +FLAGS.SILENT (\\Seen)');
	}

	public function close() {
		if (is_resource($this->stream)) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- WP_Filesystem does not manage network socket streams.
			@fclose($this->stream);
		}
		$this->stream = null;
	}

	public function __destruct() {
		$this->close();
	}

	private function command($command) {
		if (!is_resource($this->stream)) throw new RuntimeException('IMAP command failed: connection is already closed.');
		$tag = 'V' . str_pad((string) ++$this->tag_number, 4, '0', STR_PAD_LEFT);
		$command_name = preg_match('/^UID\s+([A-Z]+)/i', $command, $command_parts)
			? 'UID ' . strtoupper($command_parts[1])
			: strtoupper((string) strtok($command, ' '));
		$payload = $tag . ' ' . $command . "\r\n";
		$written = 0;
		while ($written < strlen($payload)) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- IMAP commands must be written to the network socket stream.
			$count = @fwrite($this->stream, substr($payload, $written));
			if ($count === false || $count === 0) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This is diagnostic exception text, not HTML output.
				throw new RuntimeException('IMAP ' . $command_name . ' write failed: ' . $this->stream_failure_reason());
			}
			$written += $count;
		}
		$text = '';
		$literals = [];
		while (!feof($this->stream)) {
			$line = fgets($this->stream, 65536);
			if ($line === false) break;
			$text .= $line;
			if (preg_match('/\{([0-9]+)\+?\}\r?\n$/', $line, $literal_match)) {
				$remaining = (int) $literal_match[1];
				$literal = '';
				while ($remaining > 0 && !feof($this->stream)) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- IMAP response literals must be read from the network socket stream.
					$chunk = fread($this->stream, min(8192, $remaining));
					if ($chunk === false || $chunk === '') break;
					$literal .= $chunk;
					$remaining -= strlen($chunk);
				}
				if ($remaining !== 0) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This is diagnostic exception text, not HTML output.
					throw new RuntimeException('IMAP ' . $command_name . ' read failed: ' . $this->stream_failure_reason());
				}
				$literals[] = $literal;
				$text .= $literal;
				continue;
			}
			if (preg_match('/^' . preg_quote($tag, '/') . '\s+(OK|NO|BAD)\b/i', $line, $status)) {
				if (strtoupper($status[1]) !== 'OK') {
					$reason = trim(preg_replace('/^' . preg_quote($tag, '/') . '\s+(?:NO|BAD)\s*/i', '', trim($line)));
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Server response is sanitized and this exception is not HTML output.
					throw new RuntimeException('IMAP ' . $command_name . ' rejected: ' . ($reason !== '' ? substr(sanitize_text_field($reason), 0, 180) : 'server returned NO/BAD without a reason'));
				}
				return ['text' => $text, 'literals' => $literals];
			}
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This is diagnostic exception text, not HTML output.
		throw new RuntimeException('IMAP ' . $command_name . ' did not complete: ' . $this->stream_failure_reason());
	}

	private function stream_failure_reason() {
		if (!is_resource($this->stream)) return 'socket is closed';
		$meta = stream_get_meta_data($this->stream);
		if (!empty($meta['timed_out'])) return 'connection timed out while waiting for the server';
		if (!empty($meta['eof'])) return 'server closed the connection';
		return 'no response received from the server';
	}

	private function quote($value) {
		$value = (string) $value;
		if (preg_match('/[\r\n\x00]/', $value)) throw new RuntimeException('IMAP command rejected locally: mailbox credentials or folder contain invalid control characters.');
		return '"' . addcslashes($value, "\\\"") . '"';
	}
}

