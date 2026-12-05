<?php

namespace DTBrand;

/**
 * Mailer — minimal real SMTP client (SSL on 465, STARTTLS on 587) using MAIL_* from .env.
 */
class Mailer
{
    public static function config(): array
    {
        $enc = strtolower((string)getenv('MAIL_ENCRYPTION'));
        return [
            'host' => trim((string)getenv('MAIL_HOST')),
            'port' => (int)(getenv('MAIL_PORT') ?: ($enc === 'tls' ? 587 : 465)),
            'username' => trim((string)getenv('MAIL_USERNAME')),
            'password' => (string)getenv('MAIL_PASSWORD'),
            'encryption' => $enc ?: 'ssl',
            'from_address' => trim((string)(getenv('MAIL_FROM_ADDRESS') ?: getenv('MAIL_USERNAME'))),
            'from_name' => trim((string)(getenv('MAIL_FROM_NAME') ?: "DT Brand's"), "\"' "),
        ];
    }

    public static function isConfigured(): bool
    {
        $c = self::config();
        return $c['host'] !== '' && $c['username'] !== '' && $c['password'] !== '' && $c['from_address'] !== '';
    }

    public static function missingReason(): string
    {
        return 'Email is not configured yet: add MAIL_HOST, MAIL_USERNAME, MAIL_PASSWORD and MAIL_FROM_ADDRESS.';
    }

    /** @return array{success:bool, error:?string, message_id:?string} */
    public static function send(string $to, string $subject, string $text, ?string $html = null, string $toName = ''): array
    {
        if (!self::isConfigured()) {
            return ['success' => false, 'error' => self::missingReason(), 'message_id' => null];
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'Invalid recipient email address.', 'message_id' => null];
        }
        $c = self::config();
        $domain = substr(strrchr($c['from_address'], '@') ?: '@localhost', 1);
        $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';

        try {
            $sock = self::open($c);
            self::cmd($sock, 'MAIL FROM:<' . $c['from_address'] . '>', [250]);
            self::cmd($sock, 'RCPT TO:<' . $to . '>', [250, 251]);
            self::cmd($sock, 'DATA', [354]);
            $payload = self::buildMessage($c, $to, $toName, $subject, $text, $html, $messageId);
            fwrite($sock, $payload . "\r\n.\r\n");
            self::expect($sock, [250]);
            @fwrite($sock, "QUIT\r\n");
            fclose($sock);
            return ['success' => true, 'error' => null, 'message_id' => $messageId];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'message_id' => null];
        }
    }

    /** Connect + authenticate only. */
    public static function probe(): array
    {
        if (!self::isConfigured()) {
            return ['success' => false, 'error' => self::missingReason(), 'latency_ms' => null];
        }
        $t = microtime(true);
        try {
            $sock = self::open(self::config());
            @fwrite($sock, "QUIT\r\n");
            fclose($sock);
            return ['success' => true, 'error' => null, 'latency_ms' => (int)round((microtime(true) - $t) * 1000)];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'latency_ms' => null];
        }
    }

    private static function open(array $c)
    {
        $ssl = $c['encryption'] === 'ssl' || $c['port'] === 465;
        $remote = ($ssl ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $c['port'];
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
        $sock = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            throw new \RuntimeException("SMTP connection to {$c['host']}:{$c['port']} failed: $errstr");
        }
        stream_set_timeout($sock, 20);
        self::expect($sock, [220]);
        $ehlo = 'EHLO ' . (gethostname() ?: 'localhost');
        self::cmd($sock, $ehlo, [250]);
        if (!$ssl && $c['encryption'] === 'tls') {
            self::cmd($sock, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new \RuntimeException('SMTP STARTTLS negotiation failed.');
            }
            self::cmd($sock, $ehlo, [250]);
        }
        self::cmd($sock, 'AUTH LOGIN', [334]);
        self::cmd($sock, base64_encode($c['username']), [334]);
        self::cmd($sock, base64_encode($c['password']), [235]);
        return $sock;
    }

    private static function cmd($sock, string $line, array $codes): string
    {
        fwrite($sock, $line . "\r\n");
        return self::expect($sock, $codes);
    }

    private static function expect($sock, array $codes): string
    {
        $resp = '';
        while (($line = fgets($sock, 1024)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        $code = (int)substr($resp, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new \RuntimeException('SMTP error: ' . trim($resp ?: 'no response from server'));
        }
        return $resp;
    }

    private static function encodeHeader(string $v): string
    {
        return preg_match('/[^\x20-\x7E]/', $v) ? '=?UTF-8?B?' . base64_encode($v) . '?=' : $v;
    }

    private static function buildMessage(array $c, string $to, string $toName, string $subject, string $text, ?string $html, string $messageId): string
    {
        $boundary = 'dt_' . bin2hex(random_bytes(8));
        $from = self::encodeHeader($c['from_name']) . ' <' . $c['from_address'] . '>';
        $toHeader = $toName !== '' ? self::encodeHeader($toName) . ' <' . $to . '>' : $to;
        $headers = [
            'Date: ' . date('r'),
            'From: ' . $from,
            'To: ' . $toHeader,
            'Subject: ' . self::encodeHeader($subject),
            'Message-ID: ' . $messageId,
            'MIME-Version: 1.0',
        ];
        $textPart = chunk_split(base64_encode($text));
        if ($html === null) {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: base64';
            $body = $textPart;
        } else {
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
            $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $textPart
                . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
                . "--$boundary--";
        }
        // Dot-stuffing for lines starting with "."
        $body = preg_replace('/^\./m', '..', $body);
        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }
}
