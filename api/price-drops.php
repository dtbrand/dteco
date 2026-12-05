<?php
/**
 * api/price-drops.php — Wishlist price-drop alerts
 * DT Brand's & Jai Hanuman Tex
 *
 * POST JSON { action: 'check', items: [{id, price}], first_sync }  -> drops (+ account wishlist when signed in)
 * POST JSON { action: 'save' | 'unsave', id }                        -> keeps a signed-in wishlist in the account
 * Admin: action 'admin_overview' | 'admin_run' | 'admin_settings' { email, whatsapp }
 */
require_once __DIR__ . '/cors.php';
cors_json();

require_once __DIR__ . '/_guard.php';
require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/PriceDropManager.php';

use DTBrand\Auth;
use DTBrand\Database;
use DTBrand\PriceDropManager;

function pd_out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    Auth::initSession();
    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_GET;
    }
    $action = (string)($input['action'] ?? 'check');
    $isWrite = $action !== 'check' && $action !== 'admin_overview';
    if ($isWrite && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
        pd_out(['success' => false, 'message' => 'Missing request header.'], 400);
    }

    if (str_starts_with($action, 'admin_')) {
        dt_api_require_admin('manage price-drop alerts');
        if ($action === 'admin_overview') {
            pd_out(['success' => true] + PriceDropManager::adminOverview());
        }
        if ($action === 'admin_settings') {
            foreach (['email' => 'price_drop_alerts_email', 'whatsapp' => 'price_drop_alerts_whatsapp'] as $field => $key) {
                if (array_key_exists($field, $input)) {
                    Database::execute(
                        'INSERT INTO settings (key_name, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
                        [$key, !empty($input[$field]) ? '1' : '0']
                    );
                }
            }
            pd_out(['success' => true, 'message' => 'Alert channels saved.'] + PriceDropManager::adminOverview());
        }
        if ($action === 'admin_run') {
            $runId = 'manual-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
            Database::execute("INSERT INTO cron_runs (run_id, job, started_at) VALUES (?, 'price_drops', NOW())", [$runId]);
            $summary = PriceDropManager::runAlerts();
            Database::execute('UPDATE cron_runs SET finished_at = NOW(), result = ? WHERE run_id = ?', [json_encode($summary), $runId]);
            pd_out(['success' => true, 'summary' => $summary] + PriceDropManager::adminOverview());
        }
        pd_out(['success' => false, 'message' => 'Unknown action.'], 400);
    }

    $user = Auth::getCurrentUser();
    $customerId = (!Auth::isAdminLoggedIn() && $user && !empty($user['id'])) ? (int)$user['id'] : 0;
    $role = PriceDropManager::roleFor($user, Auth::isAdminLoggedIn());

    if ($action === 'save' || $action === 'unsave') {
        $id = (int)($input['id'] ?? 0);
        if ($customerId === 0 || $id <= 0) {
            pd_out(['success' => true, 'synced' => false]);
        }
        if ($action === 'save') {
            PriceDropManager::save($customerId, $id, $role);
        } else {
            PriceDropManager::remove($customerId, $id);
        }
        pd_out(['success' => true, 'synced' => true]);
    }

    $items = PriceDropManager::cleanItems($input['items'] ?? []);
    if ($customerId > 0) {
        if (!empty($input['first_sync'])) {
            PriceDropManager::merge($customerId, $items, $role);
        }
        pd_out([
            'success' => true,
            'signed_in' => true,
            'customer_id' => $customerId,
            'items' => PriceDropManager::accountItems($customerId, $role),
            'drops' => PriceDropManager::drops(PriceDropManager::savedPrices($customerId), $role),
        ]);
    }
    pd_out(['success' => true, 'signed_in' => false, 'drops' => PriceDropManager::drops($items, $role)]);
} catch (\Throwable $e) {
    error_log('[price-drops] ' . $e->getMessage());
    pd_out(['success' => false, 'message' => 'Price alerts are unavailable right now.'], 500);
}
