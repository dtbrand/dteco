<?php

namespace DTBrand;

/**
 * WhatsAppCloud — real Meta WhatsApp Cloud API sender using WHATSAPP_* from .env.
 */
class WhatsAppCloud
{
    public static function config(): array
    {
        return [
            'phone_number_id' => trim((string)getenv('WHATSAPP_PHONE_ID')),
            'access_token' => trim((string)getenv('WHATSAPP_ACCESS_TOKEN')),
            'api_version' => trim((string)(getenv('WHATSAPP_API_VERSION') ?: 'v19.0')),
            'language' => trim((string)(getenv('WHATSAPP_TEMPLATE_LANG') ?: 'en')),
        ];
    }

    public static function isConfigured(): bool
    {
        $c = self::config();
        return $c['phone_number_id'] !== '' && $c['access_token'] !== '';
    }

    public static function missingReason(): string
    {
        return 'WhatsApp is not configured yet: add WHATSAPP_PHONE_ID and WHATSAPP_ACCESS_TOKEN.';
    }

    public static function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if (strlen($digits) === 10) {
            $digits = '91' . $digits;
        }
        return $digits;
    }

    /** Approved template message (required for business-initiated alerts). */
    public static function sendTemplate(string $to, string $template, array $bodyParams = []): array
    {
        $c = self::config();
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => self::normalizePhone($to),
            'type' => 'template',
            'template' => [
                'name' => $template,
                'language' => ['code' => $c['language']],
            ],
        ];
        if ($bodyParams) {
            $payload['template']['components'] = [[
                'type' => 'body',
                'parameters' => array_map(fn($v) => ['type' => 'text', 'text' => (string)$v], array_values($bodyParams)),
            ]];
        }
        return self::post($payload);
    }

    public static function sendText(string $to, string $text): array
    {
        return self::post([
            'messaging_product' => 'whatsapp',
            'to' => self::normalizePhone($to),
            'type' => 'text',
            'text' => ['preview_url' => true, 'body' => $text],
        ]);
    }

    public static function probe(): array
    {
        if (!self::isConfigured()) {
            return ['success' => false, 'error' => self::missingReason(), 'latency_ms' => null];
        }
        $c = self::config();
        $t = microtime(true);
        [$code, $body, $err] = self::request('GET', "https://graph.facebook.com/{$c['api_version']}/{$c['phone_number_id']}?fields=display_phone_number", null);
        $ms = (int)round((microtime(true) - $t) * 1000);
        if ($code === 200) {
            return ['success' => true, 'error' => null, 'latency_ms' => $ms];
        }
        return ['success' => false, 'error' => self::errorText($code, $body, $err), 'latency_ms' => $ms];
    }

    private static function post(array $payload): array
    {
        if (!self::isConfigured()) {
            return ['success' => false, 'error' => self::missingReason(), 'message_id' => null];
        }
        if (strlen((string)$payload['to']) < 11) {
            return ['success' => false, 'error' => 'Invalid recipient phone number.', 'message_id' => null];
        }
        $c = self::config();
        [$code, $body, $err] = self::request('POST', "https://graph.facebook.com/{$c['api_version']}/{$c['phone_number_id']}/messages", $payload);
        if ($code >= 200 && $code < 300) {
            $json = json_decode((string)$body, true);
            return ['success' => true, 'error' => null, 'message_id' => $json['messages'][0]['id'] ?? null];
        }
        return ['success' => false, 'error' => self::errorText($code, $body, $err), 'message_id' => null];
    }

    private static function request(string $method, string $url, ?array $payload): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::config()['access_token'], 'Content-Type: application/json'],
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
        }
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return [$code, $body, $err];
    }

    private static function errorText(int $code, $body, string $err): string
    {
        $json = json_decode((string)$body, true);
        $msg = $json['error']['message'] ?? ($err ?: 'HTTP ' . $code);
        return 'WhatsApp API error: ' . $msg;
    }
}
