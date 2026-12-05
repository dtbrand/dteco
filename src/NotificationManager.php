<?php
namespace DTBrand;

use PDO;
use Exception;

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/WhatsAppCloud.php';

/**
 * NotificationManager — Central Multi-Channel Notification Engine
 * Section 31 (Notification Admin)
 * DT Brand's & Jai Hanuman Tex
 *
 * Every message is really dispatched (SMTP email, Meta WhatsApp Cloud API) and its real
 * outcome is recorded in notification_logs. Channels without credentials fail with a clear reason.
 */
class NotificationManager
{
    /** Kept for older callers; there is no demo data any more. */
    public static function initMockDataIfNeeded(): void
    {
    }

    public static function resetMockData(): void
    {
    }

    private static function db(): ?PDO
    {
        $db = Database::getConnection();
        return ($db !== null && !Database::isMockMode()) ? $db : null;
    }

    // ─────────────────────────────────────────────────────────────
    // 1. TEMPLATES STUDIO & VARIABLE SUBSTITUTION
    // ─────────────────────────────────────────────────────────────

    public static function getTemplates(array $filters = []): array
    {
        $db = self::db();
        if ($db === null) {
            return [];
        }
        try {
            $where = [];
            $params = [];
            if (!empty($filters['channel']) && $filters['channel'] !== 'all') {
                $where[] = "channel = ?";
                $params[] = $filters['channel'];
            }
            if (!empty($filters['category']) && $filters['category'] !== 'all') {
                $where[] = "category = ?";
                $params[] = $filters['category'];
            }
            if (isset($filters['active_only']) && $filters['active_only']) {
                $where[] = "is_active = 1";
            }
            if (!empty($filters['search'])) {
                $term = '%' . trim($filters['search']) . '%';
                $where[] = "(title LIKE ? OR template_key LIKE ? OR content LIKE ?)";
                array_push($params, $term, $term, $term);
            }
            $whereSql = $where ? "WHERE " . implode(" AND ", $where) : "";
            $stmt = $db->prepare("SELECT * FROM notification_templates $whereSql ORDER BY id ASC");
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log("NotificationManager::getTemplates error: " . $e->getMessage());
            return [];
        }
    }

    public static function getTemplateByKey(string $key): ?array
    {
        $db = self::db();
        if ($db === null || $key === '') {
            return null;
        }
        try {
            $stmt = $db->prepare("SELECT * FROM notification_templates WHERE template_key = ? LIMIT 1");
            $stmt->execute([$key]);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Exception $e) {
            return null;
        }
    }

    public static function saveTemplate(array $data): bool
    {
        $key = trim((string)($data['template_key'] ?? ''));
        $title = trim((string)($data['title'] ?? ''));
        $channel = trim((string)($data['channel'] ?? 'whatsapp'));
        $content = trim((string)($data['content'] ?? ''));
        if ($key === '' || $title === '' || $content === '') {
            return false;
        }
        $db = self::db();
        if ($db === null) {
            return false;
        }
        $subject = !empty($data['subject']) ? trim($data['subject']) : null;
        $category = !empty($data['category']) ? trim($data['category']) : 'Transactional';
        $vars = is_array($data['variables_json'] ?? null) ? json_encode($data['variables_json']) : ($data['variables_json'] ?? '[]');
        $isActive = isset($data['is_active']) ? (int)$data['is_active'] : 1;
        $metaId = !empty($data['meta_template_id']) ? trim($data['meta_template_id']) : null;
        $dltId = !empty($data['dlt_template_id']) ? trim($data['dlt_template_id']) : null;
        $now = date('Y-m-d H:i:s');
        try {
            $stmt = $db->prepare("
                INSERT INTO notification_templates
                    (template_key, channel, title, subject, category, content, variables_json, is_active, meta_template_id, dlt_template_id, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    title = VALUES(title), subject = VALUES(subject), category = VALUES(category),
                    content = VALUES(content), variables_json = VALUES(variables_json), is_active = VALUES(is_active),
                    meta_template_id = VALUES(meta_template_id), dlt_template_id = VALUES(dlt_template_id),
                    updated_at = VALUES(updated_at)
            ");
            return $stmt->execute([$key, $channel, $title, $subject, $category, $content, $vars, $isActive, $metaId, $dltId, $now, $now]);
        } catch (Exception $e) {
            error_log("NotificationManager::saveTemplate error: " . $e->getMessage());
            return false;
        }
    }

    public static function deleteTemplate(int $id): bool
    {
        $db = self::db();
        if ($id <= 0 || $db === null) {
            return false;
        }
        try {
            $stmt = $db->prepare("DELETE FROM notification_templates WHERE id = ?");
            $stmt->execute([$id]);
            return $stmt->rowCount() > 0;
        } catch (Exception $e) {
            error_log("NotificationManager::deleteTemplate error: " . $e->getMessage());
            return false;
        }
    }

    /** Safe variable substitution (supports {{variable}} and {variable}). */
    public static function renderTemplate(string $templateText, array $variables): string
    {
        $rendered = $templateText;
        foreach ($variables as $k => $v) {
            $val = is_scalar($v) ? (string)$v : json_encode($v);
            $rendered = str_replace(["{{" . $k . "}}", "{" . $k . "}"], $val, $rendered);
        }
        return $rendered;
    }

    // ─────────────────────────────────────────────────────────────
    // 2. DISPATCH, LOGS & RETRY ENGINE
    // ─────────────────────────────────────────────────────────────

    /**
     * Really send a message and record the true outcome.
     * Options: subject, recipient_name, order_id, provider, html, wa_params (ordered template body values).
     */
    public static function sendNotification(
        string $channel,
        string $recipient,
        string $templateKeyOrContent,
        array $variables = [],
        array $options = []
    ): array {
        $recipient = trim($recipient);
        $template = self::getTemplateByKey($templateKeyOrContent);
        $subject = $options['subject'] ?? null;
        $metaTemplate = null;
        if ($template) {
            $content = self::renderTemplate((string)$template['content'], $variables);
            $templateKey = $template['template_key'];
            $metaTemplate = $template['meta_template_id'] ?: null;
            if (!empty($template['subject']) && empty($subject)) {
                $subject = self::renderTemplate((string)$template['subject'], $variables);
            }
        } else {
            $content = self::renderTemplate($templateKeyOrContent, $variables);
            $templateKey = $options['template_key'] ?? null;
        }

        $recipientName = $options['recipient_name'] ?? ($variables['customer_name'] ?? ($variables['merchant_name'] ?? ''));
        $orderId = !empty($options['order_id']) ? (int)$options['order_id'] : null;
        $provider = $options['provider'] ?? self::getDefaultProviderForChannel($channel);

        $result = self::dispatch($channel, $recipient, (string)$recipientName, (string)($subject ?? ''), $content, $metaTemplate, $options);
        $status = $result['success'] ? 'sent' : 'failed';
        $now = date('Y-m-d H:i:s');
        $logId = 0;

        $db = self::db();
        if ($db !== null) {
            try {
                $stmt = $db->prepare("
                    INSERT INTO notification_logs (
                        channel, recipient, recipient_name, template_key, subject, message, order_id,
                        status, provider, provider_msg_id, error_message, retry_count, metadata_json, sent_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)
                ");
                $stmt->execute([
                    $channel, $recipient, $recipientName, $templateKey, $subject, $content, $orderId,
                    $status, $provider, $result['message_id'], $result['error'],
                    json_encode(['wa_params' => $options['wa_params'] ?? null, 'html' => isset($options['html'])], JSON_UNESCAPED_UNICODE),
                    $now,
                ]);
                $logId = (int)$db->lastInsertId();
            } catch (Exception $e) {
                error_log("NotificationManager::sendNotification log error: " . $e->getMessage());
            }
        }

        return [
            'success' => $result['success'],
            'log_id' => $logId,
            'message_id' => $result['message_id'],
            'status' => $status,
            'channel' => $channel,
            'rendered_message' => $content,
            'error' => $result['error'],
        ];
    }

    private static function dispatch(string $channel, string $recipient, string $name, string $subject, string $content, ?string $metaTemplate, array $options): array
    {
        if ($recipient === '') {
            return ['success' => false, 'error' => 'Recipient is empty.', 'message_id' => null];
        }
        switch ($channel) {
            case 'email':
                return Mailer::send($recipient, $subject !== '' ? $subject : "Message from DT Brand's", $content, $options['html'] ?? null, $name);
            case 'whatsapp':
                return $metaTemplate
                    ? WhatsAppCloud::sendTemplate($recipient, $metaTemplate, $options['wa_params'] ?? [])
                    : WhatsAppCloud::sendText($recipient, $content);
            case 'sms':
                return ['success' => false, 'error' => 'SMS gateway is not connected yet.', 'message_id' => null];
            case 'push':
                return ['success' => false, 'error' => 'Push notifications are not connected yet.', 'message_id' => null];
        }
        return ['success' => false, 'error' => 'Unknown channel: ' . $channel, 'message_id' => null];
    }

    public static function getLogs(array $filters = []): array
    {
        $db = self::db();
        if ($db === null) {
            return [];
        }
        try {
            $where = [];
            $params = [];
            if (!empty($filters['channel']) && $filters['channel'] !== 'all') {
                $where[] = "channel = ?";
                $params[] = $filters['channel'];
            }
            if (!empty($filters['status']) && $filters['status'] !== 'all') {
                $where[] = "status = ?";
                $params[] = $filters['status'];
            }
            if (!empty($filters['template_key'])) {
                $where[] = "template_key LIKE ?";
                $params[] = $filters['template_key'];
            }
            if (!empty($filters['recipient'])) {
                $where[] = "recipient LIKE ?";
                $params[] = '%' . trim($filters['recipient']) . '%';
            }
            if (!empty($filters['search'])) {
                $term = '%' . trim($filters['search']) . '%';
                $where[] = "(recipient LIKE ? OR recipient_name LIKE ? OR message LIKE ? OR subject LIKE ?)";
                array_push($params, $term, $term, $term, $term);
            }
            $limit = isset($filters['limit']) ? max(1, min(200, (int)$filters['limit'])) : 100;
            $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
            $whereSql = $where ? "WHERE " . implode(" AND ", $where) : "";
            $stmt = $db->prepare("SELECT * FROM notification_logs $whereSql ORDER BY id DESC LIMIT $limit OFFSET $offset");
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log("NotificationManager::getLogs error: " . $e->getMessage());
            return [];
        }
    }

    public static function getFailedMessages(array $filters = []): array
    {
        $filters['status'] = 'failed';
        return self::getLogs($filters);
    }

    /** Really re-send a logged message and record the new outcome on the same row. */
    public static function retryMessage(int $logId): array
    {
        $db = self::db();
        if ($logId <= 0 || $db === null) {
            return ['success' => false, 'message' => 'Invalid message ID'];
        }
        $stmt = $db->prepare("SELECT * FROM notification_logs WHERE id = ?");
        $stmt->execute([$logId]);
        $log = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$log) {
            return ['success' => false, 'message' => 'Log record not found'];
        }
        $meta = json_decode((string)($log['metadata_json'] ?? ''), true) ?: [];
        $template = self::getTemplateByKey((string)$log['template_key']);
        $result = self::dispatch(
            (string)$log['channel'],
            (string)$log['recipient'],
            (string)$log['recipient_name'],
            (string)$log['subject'],
            (string)$log['message'],
            $template['meta_template_id'] ?? null,
            ['wa_params' => $meta['wa_params'] ?? []]
        );
        $now = date('Y-m-d H:i:s');
        $db->prepare("
            UPDATE notification_logs
            SET status = ?, retry_count = retry_count + 1, last_retry_at = ?, provider_msg_id = COALESCE(?, provider_msg_id), error_message = ?
            WHERE id = ?
        ")->execute([$result['success'] ? 'sent' : 'failed', $now, $result['message_id'], $result['error'], $logId]);

        return [
            'success' => $result['success'],
            'log_id' => $logId,
            'status' => $result['success'] ? 'sent' : 'failed',
            'message' => $result['success'] ? 'Message re-sent successfully.' : ('Retry failed: ' . $result['error']),
        ];
    }

    public static function batchRetry(array $logIds): array
    {
        $recovered = 0;
        foreach ($logIds as $id) {
            if (!empty(self::retryMessage((int)$id)['success'])) {
                $recovered++;
            }
        }
        return [
            'success' => true,
            'recovered_count' => $recovered,
            'message' => "$recovered of " . count($logIds) . " message(s) re-sent.",
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 3. PROVIDER HEALTH (configuration comes from .env; secrets never returned)
    // ─────────────────────────────────────────────────────────────

    private static function providerConfig(string $key): array
    {
        switch ($key) {
            case 'smtp_mail':
                $c = Mailer::config();
                return [
                    'configured' => Mailer::isConfigured(),
                    'config' => ['host' => $c['host'], 'port' => $c['port'], 'encryption' => $c['encryption'], 'username' => $c['username'], 'from' => $c['from_address'], 'password' => $c['password'] !== '' ? 'set' : ''],
                    'reason' => Mailer::missingReason(),
                ];
            case 'whatsapp_cloud':
                $c = WhatsAppCloud::config();
                return [
                    'configured' => WhatsAppCloud::isConfigured(),
                    'config' => ['phone_number_id' => $c['phone_number_id'], 'api_version' => $c['api_version'], 'access_token' => $c['access_token'] !== '' ? 'set' : ''],
                    'reason' => WhatsAppCloud::missingReason(),
                ];
        }
        return ['configured' => false, 'config' => [], 'reason' => 'This gateway is not connected yet.'];
    }

    public static function getProviders(): array
    {
        $db = self::db();
        $rows = [];
        if ($db !== null) {
            try {
                $rows = $db->query("SELECT * FROM notification_providers ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
            }
        }
        foreach ($rows as &$p) {
            $cfg = self::providerConfig((string)$p['provider_key']);
            if (!$cfg['configured']) {
                $p['status'] = 'unconfigured';
                $p['last_error'] = $cfg['reason'];
            }
            $p['configured'] = $cfg['configured'];
            $p['config_json'] = self::maskSecretsInJson(json_encode($cfg['config']));
        }
        unset($p);
        return $rows;
    }

    /** Mask sensitive keys in config JSON. */
    public static function maskSecretsInJson(string $jsonStr): string
    {
        $arr = json_decode($jsonStr, true);
        if (!is_array($arr)) {
            return '{}';
        }
        $secretKeys = ['password', 'access_token', 'auth_key', 'server_key', 'api_secret', 'secret', 'token', 'private_key'];
        foreach ($arr as $k => $v) {
            if (in_array(strtolower($k), $secretKeys, true)) {
                $arr[$k] = $v !== '' ? '••••••••••••••••' : 'not set';
            }
        }
        return json_encode($arr);
    }

    /** Real connectivity check: SMTP login / WhatsApp phone-number lookup. */
    public static function testProvider(string $providerKey): array
    {
        $probe = match ($providerKey) {
            'smtp_mail' => Mailer::probe(),
            'whatsapp_cloud' => WhatsAppCloud::probe(),
            default => ['success' => false, 'error' => 'This gateway is not connected yet.', 'latency_ms' => null],
        };
        $cfg = self::providerConfig($providerKey);
        $status = $probe['success'] ? 'operational' : ($cfg['configured'] ? 'error' : 'unconfigured');

        $db = self::db();
        if ($db !== null) {
            try {
                $db->prepare("UPDATE notification_providers SET last_health_check = NOW(), latency_ms = ?, status = ?, last_error = ? WHERE provider_key = ?")
                    ->execute([$probe['latency_ms'], $status, $probe['error'], $providerKey]);
            } catch (Exception $e) {
            }
        }

        return [
            'success' => $probe['success'],
            'provider_key' => $providerKey,
            'status' => $status,
            'latency_ms' => $probe['latency_ms'],
            'message' => $probe['success'] ? "Connected successfully in {$probe['latency_ms']}ms." : $probe['error'],
        ];
    }

    public static function getNotificationStats(): array
    {
        $stats = [
            'total_dispatched' => 0,
            'dispatched_today' => 0,
            'delivery_rate' => 0,
            'failed_count' => 0,
            'active_templates' => 0,
            'active_providers' => 0,
            'channels' => ['whatsapp' => 0, 'email' => 0, 'sms' => 0, 'push' => 0],
        ];
        $db = self::db();
        if ($db === null) {
            return $stats;
        }
        try {
            $row = $db->query("
                SELECT COUNT(*) AS total,
                    SUM(DATE(sent_at) = CURDATE()) AS today,
                    SUM(status IN ('sent','delivered','read')) AS ok,
                    SUM(status = 'failed') AS failed,
                    SUM(channel = 'whatsapp') AS wa, SUM(channel = 'email') AS email,
                    SUM(channel = 'sms') AS sms, SUM(channel = 'push') AS push
                FROM notification_logs
            ")->fetch(PDO::FETCH_ASSOC) ?: [];
            $total = (int)($row['total'] ?? 0);
            $stats['total_dispatched'] = $total;
            $stats['dispatched_today'] = (int)($row['today'] ?? 0);
            $stats['delivery_rate'] = $total > 0 ? round(((int)$row['ok'] / $total) * 100, 1) : 0;
            $stats['failed_count'] = (int)($row['failed'] ?? 0);
            $stats['channels'] = ['whatsapp' => (int)($row['wa'] ?? 0), 'email' => (int)($row['email'] ?? 0), 'sms' => (int)($row['sms'] ?? 0), 'push' => (int)($row['push'] ?? 0)];
            $stats['active_templates'] = (int)$db->query("SELECT COUNT(*) FROM notification_templates WHERE is_active = 1")->fetchColumn();
            $stats['active_providers'] = count(array_filter(self::getProviders(), fn($p) => !empty($p['configured']) && !empty($p['is_enabled'])));
        } catch (Exception $e) {
            error_log("NotificationManager::getNotificationStats error: " . $e->getMessage());
        }
        return $stats;
    }

    private static function getDefaultProviderForChannel(string $channel): string
    {
        return match ($channel) {
            'email' => 'smtp_mail',
            'sms' => 'msg91_sms',
            'push' => 'fcm_push',
            default => 'whatsapp_cloud',
        };
    }
}
