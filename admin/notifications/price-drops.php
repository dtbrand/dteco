<?php
/**
 * admin/notifications/price-drops.php — Wishlist price-drop alerts (site, email, WhatsApp)
 * DT Brand's & Jai Hanuman Tex
 */
$__dtg = __DIR__ . '/../includes/adminguard.php';
if (!is_file($__dtg)) {
    $__dtg = $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/adminguard.php';
}
if (is_file($__dtg)) require_once $__dtg;

require_once __DIR__ . '/../../src/PriceDropManager.php';

use DTBrand\PriceDropManager;

$page_title = 'Price Drop Alerts';
$active_nav = 'notifications';
$active_subnav = 'price-drops';
$o = PriceDropManager::adminOverview();
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$lastRun = $o['last_run'];
$lastResult = $lastRun ? (json_decode((string)$lastRun['result'], true) ?: []) : [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Price Drop Alerts — DT Brand's Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/admin/assets/css/admin.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="/admin/notifications/notifications.css?v=<?php echo time(); ?>">
    <style>
        .pd-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
        .pd-channels { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
        .pd-channel { display: flex; gap: 12px; align-items: flex-start; justify-content: space-between; }
        .pd-channel h4 { margin: 0 0 4px; font: 800 14px 'Inter', sans-serif; color: #111827; }
        .pd-channel p { margin: 0; font: 600 12px/1.5 'Inter', sans-serif; color: #64748B; }
        .pd-state { display: inline-flex; margin-top: 8px; padding: 3px 9px; border-radius: 999px; font: 800 11px 'Inter', sans-serif; }
        .pd-state.ok { background: #DCFCE7; color: #15803D; }
        .pd-state.off { background: #FEF3C7; color: #92400E; }
        .pd-switch { position: relative; width: 42px; height: 24px; flex: 0 0 auto; }
        .pd-switch input { opacity: 0; width: 0; height: 0; }
        .pd-switch span { position: absolute; inset: 0; border-radius: 999px; background: #CBD5E1; cursor: pointer; transition: background-color 0.2s ease; }
        .pd-switch span::after { content: ''; position: absolute; top: 3px; left: 3px; width: 18px; height: 18px; border-radius: 50%; background: #fff; transition: transform 0.2s ease; }
        .pd-switch input:checked + span { background: #B8860B; }
        .pd-switch input:checked + span::after { transform: translateX(18px); }
        .pd-price-now { color: #15803D; font-weight: 800; }
        .pd-price-was { color: #94A3B8; text-decoration: line-through; margin-left: 6px; }
        .pd-empty { padding: 26px; text-align: center; color: #64748B; font: 600 13px 'Inter', sans-serif; }
        .pd-run-result { margin-top: 8px; font: 600 12px 'Inter', sans-serif; color: #475569; }
        @media (max-width: 1100px) { .pd-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .pd-channels { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="adm-layout">
    <?php include_once __DIR__ . '/../includes/adminsidebar.php'; ?>
    <div class="adm-main">
        <?php include_once __DIR__ . '/../includes/adminheader.php'; ?>
        <main class="adm-content">
            <div class="adm-page-head">
                <div class="adm-page-title-group">
                    <h1 class="adm-page-title"><span>Price Drop Alerts</span><span class="adm-badge gold">Wishlist</span></h1>
                    <p class="adm-page-subtitle">When a saved item becomes cheaper than the price it was saved at, shoppers see it on the site, and signed-in shoppers also get an email and a WhatsApp message (once per new lower price). Checks run every 30 minutes.</p>
                </div>
                <div class="adm-page-actions">
                    <button type="button" class="dt-btn dt-btn-gold" id="pdRunBtn" data-testid="price-drop-run-now">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>
                        <span>Check &amp; send now</span>
                    </button>
                </div>
            </div>

            <div class="pd-grid">
                <?php foreach ([
                    ['Shoppers watching', $o['watching_customers'], 'watching'],
                    ['Saved items watched', $o['watched_items'], 'watched'],
                    ['Prices dropped now', $o['active_drops'], 'active'],
                    ['Alerts sent (30 days)', $o['alerts_30d'], 'sent30'],
                ] as [$label, $val, $id]): ?>
                <div class="dt-notif-kpi-card">
                    <div class="adm-kpi-top"><span class="adm-kpi-label"><?= $e($label) ?></span></div>
                    <div class="adm-kpi-val" data-testid="price-drop-kpi-<?= $id ?>"><?= number_format((int)$val) ?></div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="pd-channels">
                <section class="adm-card pd-channel">
                    <div>
                        <h4>On the website</h4>
                        <p>Banner and "Price dropped" tags in the wishlist for every shopper, guests included.</p>
                        <span class="pd-state ok">Always on</span>
                    </div>
                </section>
                <section class="adm-card pd-channel">
                    <div>
                        <h4>Email</h4>
                        <p>Sent to signed-in shoppers with an email address.</p>
                        <span class="pd-state <?= $o['email_ready'] ? 'ok' : 'off' ?>" data-testid="price-drop-email-status"><?= $o['email_ready'] ? 'Mail account connected' : 'Mail account not connected — add SMTP details' ?></span>
                    </div>
                    <label class="pd-switch" title="Send email alerts"><input type="checkbox" id="pdEmail" data-testid="price-drop-email-toggle" <?= $o['email_enabled'] ? 'checked' : '' ?>><span></span></label>
                </section>
                <section class="adm-card pd-channel">
                    <div>
                        <h4>WhatsApp</h4>
                        <p>Uses the approved Meta template <strong>dt_price_drop_alert</strong> (editable in Templates Studio).</p>
                        <span class="pd-state <?= $o['whatsapp_ready'] ? 'ok' : 'off' ?>" data-testid="price-drop-whatsapp-status"><?= $o['whatsapp_ready'] ? 'WhatsApp connected' : 'WhatsApp not connected — add Cloud API keys' ?></span>
                    </div>
                    <label class="pd-switch" title="Send WhatsApp alerts"><input type="checkbox" id="pdWhatsapp" data-testid="price-drop-whatsapp-toggle" <?= $o['whatsapp_enabled'] ? 'checked' : '' ?>><span></span></label>
                </section>
            </div>

            <section class="adm-card" style="margin-bottom:18px">
                <div class="adm-card-head">
                    <h3 class="adm-card-title">Last check</h3>
                </div>
                <div class="pd-run-result" id="pdLastRun" data-testid="price-drop-last-run">
                    <?php if ($lastRun): ?>
                        <?= $e($lastRun['started_at']) ?> — <?= (int)($lastResult['customers'] ?? 0) ?> shopper(s), <?= (int)($lastResult['items'] ?? 0) ?> item(s); email sent <?= (int)($lastResult['email_sent'] ?? 0) ?> / failed <?= (int)($lastResult['email_failed'] ?? 0) ?>; WhatsApp sent <?= (int)($lastResult['whatsapp_sent'] ?? 0) ?> / failed <?= (int)($lastResult['whatsapp_failed'] ?? 0) ?>.
                    <?php else: ?>
                        No check has run yet.
                    <?php endif; ?>
                </div>
            </section>

            <section class="adm-card" style="margin-bottom:18px">
                <div class="adm-card-head"><h3 class="adm-card-title">Saved items that are cheaper now</h3></div>
                <?php if (!$o['drops']): ?>
                    <div class="pd-empty" data-testid="price-drop-empty">No saved item is cheaper than its saved price right now.</div>
                <?php else: ?>
                <div class="adm-table-responsive">
                    <table class="adm-table" data-testid="price-drop-table">
                        <thead><tr><th>Shopper</th><th>Product</th><th>Price</th><th>Drop</th><th>Alerted</th></tr></thead>
                        <tbody>
                        <?php foreach ($o['drops'] as $d): ?>
                            <tr>
                                <td><strong><?= $e($d['customer_name']) ?></strong><br><small><?= $e($d['customer_email'] ?: $d['customer_phone']) ?></small></td>
                                <td><a href="<?= $e($d['url']) ?>" target="_blank" rel="noopener"><?= $e($d['name']) ?></a></td>
                                <td><span class="pd-price-now">₹<?= number_format($d['price']) ?></span><span class="pd-price-was">₹<?= number_format($d['saved_price']) ?></span></td>
                                <td>₹<?= number_format($d['drop_amount']) ?> (<?= (int)$d['drop_percent'] ?>%)</td>
                                <td><?= $d['alerted_at'] ? $e($d['alerted_at']) : '<span class="adm-badge">Pending</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>

            <section class="adm-card">
                <div class="adm-card-head"><h3 class="adm-card-title">Recent email &amp; WhatsApp alerts</h3></div>
                <?php if (!$o['logs']): ?>
                    <div class="pd-empty">No email or WhatsApp alert has been sent yet.</div>
                <?php else: ?>
                <div class="adm-table-responsive">
                    <table class="adm-table" data-testid="price-drop-log-table">
                        <thead><tr><th>Time</th><th>Channel</th><th>Recipient</th><th>Status</th><th>Details</th></tr></thead>
                        <tbody>
                        <?php foreach ($o['logs'] as $l): ?>
                            <tr>
                                <td><?= $e($l['sent_at']) ?></td>
                                <td><?= $e(ucfirst($l['channel'])) ?></td>
                                <td><?= $e($l['recipient_name']) ?><br><small><?= $e($l['recipient']) ?></small></td>
                                <td><span class="dt-status-badge <?= $e($l['status']) ?>"><?= $e(ucfirst($l['status'])) ?></span></td>
                                <td><small><?= $e($l['error_message'] ?: 'Delivered to provider') ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>
        </main>
        <?php include_once __DIR__ . '/../includes/adminfooter.php'; ?>
    </div>
</div>
<script>
(function () {
    function call(body) {
        return fetch('/api/price-drops.php', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body)
        }).then(function (r) { return r.json(); });
    }
    function toast(msg, err) { if (typeof window.showToast === 'function') window.showToast(msg, err ? 'error' : 'success'); }
    function saveChannels() {
        call({ action: 'admin_settings', email: document.getElementById('pdEmail').checked, whatsapp: document.getElementById('pdWhatsapp').checked })
            .then(function (r) { toast(r.success ? 'Alert channels saved.' : (r.message || 'Could not save.'), !r.success); });
    }
    document.getElementById('pdEmail').addEventListener('change', saveChannels);
    document.getElementById('pdWhatsapp').addEventListener('change', saveChannels);
    var btn = document.getElementById('pdRunBtn');
    btn.addEventListener('click', function () {
        btn.disabled = true;
        btn.querySelector('span').textContent = 'Checking…';
        call({ action: 'admin_run' }).then(function (r) {
            if (!r.success) throw new Error(r.message || 'Check failed');
            var s = r.summary;
            toast('Checked: ' + s.customers + ' shopper(s), ' + s.items + ' item(s) alerted.');
            setTimeout(function () { window.location.reload(); }, 700);
        }).catch(function (err) {
            toast(err.message, true);
            btn.disabled = false;
            btn.querySelector('span').textContent = 'Check & send now';
        });
    });
})();
</script>
<script src="/admin/assets/js/admin.js?v=<?php echo time(); ?>"></script>
</body>
</html>
