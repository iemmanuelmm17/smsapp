<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use RuntimeException;
use Throwable;

/** Small authenticated SMTP client using PHP streams; no delivery dependencies are vendored. */
final class NativeSmtpTransport implements SmtpTransport
{
    /** @var resource|null */
    private $socket = null;

    public function send(array $settings, string $recipient, string $subject, string $textBody, string $htmlBody): void
    {
        $this->connect($settings);
        try {
            $this->expect([220]);
            $hostname = (string) (gethostname() ?: 'localhost');
            $this->command('EHLO ' . $this->safeHeader($hostname), [250]);
            if ($settings['encryption'] === 'starttls') {
                $this->command('STARTTLS', [220]);
                $cryptoMethod = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                    $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                }
                $tls = @stream_socket_enable_crypto($this->socket, true, $cryptoMethod);
                if ($tls !== true) {
                    throw new RuntimeException('smtp_tls_failed');
                }
                $this->command('EHLO ' . $this->safeHeader($hostname), [250]);
            }
            if ($settings['username'] !== '') {
                $this->command('AUTH LOGIN', [334]);
                $this->command(base64_encode($settings['username']), [334]);
                $this->command(base64_encode($settings['password']), [235]);
            }
            $this->command('MAIL FROM:<' . $this->safeAddress($settings['from_email']) . '>', [250]);
            $this->command('RCPT TO:<' . $this->safeAddress($recipient) . '>', [250, 251]);
            $this->command('DATA', [354]);
            $headers = [
                'From: ' . $this->encodedName($settings['from_name']) . ' <' . $this->safeAddress($settings['from_email']) . '>',
                'To: <' . $this->safeAddress($recipient) . '>',
                'Subject: ' . $this->encodedSubject($subject),
                'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
                'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $this->messageDomain($settings['from_email']) . '>',
                'MIME-Version: 1.0',
                'Content-Type: multipart/alternative; boundary="smsapp-' . bin2hex(random_bytes(12)) . '"',
            ];
            $boundary = substr($headers[array_key_last($headers)], strlen('Content-Type: multipart/alternative; boundary="'), -1);
            $body = implode("\r\n", $headers) . "\r\n\r\n"
                . '--' . $boundary . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($textBody), 76, "\r\n")
                . '--' . $boundary . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($htmlBody), 76, "\r\n")
                . '--' . $boundary . "--\r\n";
            $body = preg_replace('/(^|\r\n)\./', '$1..', $body) ?? $body;
            try {
                $this->write($body . ".\r\n");
                $this->expect([250]);
            } catch (Throwable $exception) {
                throw new RuntimeException('smtp_delivery_uncertain', 0, $exception);
            }
            try {
                $this->command('QUIT', [221]);
            } catch (Throwable) {
                // The server already acknowledged DATA; a QUIT failure cannot undo that delivery.
            }
        } catch (Throwable $exception) {
            $this->close();
            throw $exception;
        }
        $this->close();
    }

    /** @param array{host:string,port:int,encryption:string,username:string,password:string,timeout:int,from_email:string,from_name:string} $settings */
    private function connect(array $settings): void
    {
        $scheme = $settings['encryption'] === 'ssl' ? 'ssl://' : 'tcp://';
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'peer_name' => $settings['host'],
                'SNI_enabled' => true,
            ],
        ]);
        $errno = 0;
        $error = '';
        $socket = @stream_socket_client(
            $scheme . $settings['host'] . ':' . $settings['port'],
            $errno,
            $error,
            max(3, min(60, $settings['timeout'])),
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!is_resource($socket)) {
            throw new RuntimeException('smtp_connect_failed');
        }
        $this->socket = $socket;
        stream_set_timeout($socket, max(3, min(60, $settings['timeout'])));
    }

    /** @param list<int> $codes */
    private function command(string $command, array $codes): string
    {
        $this->write($command . "\r\n");
        return $this->expect($codes);
    }

    /** @param list<int> $codes */
    private function expect(array $codes): string
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('smtp_connection_closed');
        }
        $response = '';
        do {
            $line = fgets($this->socket, 2048);
            if (!is_string($line)) {
                $meta = stream_get_meta_data($this->socket);
                throw new RuntimeException(!empty($meta['timed_out']) ? 'smtp_timeout' : 'smtp_read_failed');
            }
            $response .= $line;
            $code = (int) substr($line, 0, 3);
            $continuation = isset($line[3]) && $line[3] === '-';
        } while ($continuation);
        if (!in_array($code, $codes, true)) {
            throw new RuntimeException('smtp_rejected_' . $code);
        }
        return $response;
    }

    private function write(string $data): void
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('smtp_connection_closed');
        }
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $chunk = fwrite($this->socket, substr($data, $written));
            if (!is_int($chunk) || $chunk < 1) {
                throw new RuntimeException('smtp_write_failed');
            }
            $written += $chunk;
        }
    }

    private function safeAddress(string $email): string
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n<>]/', $email)) {
            throw new RuntimeException('smtp_invalid_address');
        }
        return $email;
    }

    private function safeHeader(string $value): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? 'localhost');
    }

    private function encodedName(string $name): string
    {
        $name = $this->safeHeader($name);
        if (preg_match('/[^\x20-\x7E]/', $name) === 1) {
            return '=?UTF-8?B?' . base64_encode($name) . '?=';
        }
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $name) . '"';
    }

    private function encodedSubject(string $subject): string
    {
        $subject = $this->safeHeader($subject);
        return '=?UTF-8?B?' . base64_encode($subject) . '?=';
    }

    private function messageDomain(string $email): string
    {
        $parts = explode('@', $email);
        $domain = strtolower((string) end($parts));
        return preg_match('/^[A-Za-z0-9.-]{1,253}$/', $domain) === 1 ? $domain : 'localhost';
    }

    private function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }
}
