<?php
/**
 * scripts/price_drop_alerts.php — run by the platform cron (via backend/server.py) or by hand.
 * Usage: php scripts/price_drop_alerts.php <run_id>
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/../src/PriceDropManager.php';

use DTBrand\Database;
use DTBrand\PriceDropManager;

$runId = substr(preg_replace('/[^A-Za-z0-9_.:-]/', '', (string)($argv[1] ?? ('cli-' . date('YmdHis')))), 0, 100);
$pdo = Database::getConnection();
if ($pdo === null) {
    fwrite(STDERR, "database unavailable\n");
    exit(1);
}
$stmt = $pdo->prepare("INSERT IGNORE INTO cron_runs (run_id, job, started_at) VALUES (?, 'price_drops', NOW())");
$stmt->execute([$runId]);
if ($stmt->rowCount() === 0) {
    echo "duplicate run $runId skipped\n";
    exit(0);
}
$summary = PriceDropManager::runAlerts();
$pdo->prepare('UPDATE cron_runs SET finished_at = NOW(), result = ? WHERE run_id = ?')->execute([json_encode($summary), $runId]);
echo json_encode($summary), "\n";
