<?php

namespace DTBrand;

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ProductCatalog.php';
require_once __DIR__ . '/NotificationManager.php';

/**
 * PriceDropManager — tells shoppers when an item they saved is now cheaper than when they saved it.
 * Guests: compared in the browser against the saved price. Signed-in customers: saved in wishlist_items
 * and alerted on the site, by email and by WhatsApp (once per new lower price).
 */
class PriceDropManager
{
    private static array $catalogs = [];

    public static function roleFor(?array $user, bool $isAdmin = false): string
    {
        if ($isAdmin) {
            return 'admin';
        }
        $role = strtolower(trim((string)($user['type'] ?? ($user['role'] ?? 'customer'))));
        return match ($role) {
            '', 'retail' => 'customer',
            'wholesaler' => 'wholesale',
            default => $role,
        };
    }

    private static function catalog(string $role): array
    {
        if (!isset(self::$catalogs[$role])) {
            $byId = [];
            foreach (ProductCatalog::getForRole($role) as $p) {
                if (!empty($p['id'])) {
                    $byId[(int)$p['id']] = $p;
                }
            }
            self::$catalogs[$role] = $byId;
        }
        return self::$catalogs[$role];
    }

    private static function money($v): float
    {
        return round((float)$v, 2);
    }

    private static function present(array $p, float $saved): array
    {
        $now = self::money($p['price'] ?? 0);
        return [
            'id' => (int)$p['id'],
            'name' => (string)($p['name'] ?? ''),
            'image' => (string)($p['image'] ?? ''),
            'category' => (string)($p['category'] ?? ''),
            'fabric' => (string)($p['fabric'] ?? ''),
            'url' => '/product.php?id=' . (int)$p['id'],
            'saved_price' => $saved,
            'price' => $now,
            'old_price' => self::money($p['old_price'] ?? 0),
            'drop_amount' => self::money($saved - $now),
            'drop_percent' => $saved > 0 ? (int)round(($saved - $now) / $saved * 100) : 0,
            'in_stock' => !empty($p['in_stock']),
        ];
    }

    /** Clean [{id, price}] from the browser. */
    public static function cleanItems($raw): array
    {
        $out = [];
        foreach ((array)$raw as $row) {
            $id = (int)(is_array($row) ? ($row['id'] ?? $row['product_id'] ?? 0) : $row);
            if ($id > 0 && !isset($out[$id])) {
                $out[$id] = is_array($row) ? self::money($row['price'] ?? 0) : 0.0;
            }
            if (count($out) >= 60) {
                break;
            }
        }
        return $out;
    }

    /** Products that now cost less than the price they were saved at. */
    public static function drops(array $savedPrices, string $role): array
    {
        $catalog = self::catalog($role);
        $drops = [];
        foreach ($savedPrices as $id => $saved) {
            $p = $catalog[$id] ?? null;
            if ($p && $saved > 0 && !empty($p['in_stock']) && self::money($p['price']) > 0 && self::money($p['price']) < $saved) {
                $drops[] = self::present($p, $saved);
            }
        }
        usort($drops, fn($a, $b) => $b['drop_amount'] <=> $a['drop_amount']);
        return $drops;
    }

    /** Server-side wishlist of a customer: [product_id => saved_price]. */
    public static function savedPrices(int $customerId): array
    {
        $rows = Database::query('SELECT product_id, saved_price FROM wishlist_items WHERE customer_id = ? ORDER BY id ASC', [$customerId]);
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['product_id']] = self::money($r['saved_price'] ?? 0);
        }
        return $out;
    }

    /** First sync on a device: copy browser-only items into the account (keeps account deletions authoritative afterwards). */
    public static function merge(int $customerId, array $items, string $role): void
    {
        $catalog = self::catalog($role);
        $existing = self::savedPrices($customerId);
        foreach ($items as $id => $clientPrice) {
            if (isset($existing[$id]) || !isset($catalog[$id])) {
                continue;
            }
            $p = $catalog[$id];
            $cap = max(self::money($p['price']), self::money($p['old_price'] ?? 0));
            $saved = $clientPrice > 0 ? min($clientPrice, $cap) : self::money($p['price']);
            self::insert($customerId, $id, $saved);
        }
    }

    public static function save(int $customerId, int $productId, string $role): bool
    {
        $p = self::catalog($role)[$productId] ?? null;
        if (!$p) {
            return false;
        }
        if (!isset(self::savedPrices($customerId)[$productId])) {
            self::insert($customerId, $productId, self::money($p['price']));
        }
        return true;
    }

    public static function remove(int $customerId, int $productId): void
    {
        Database::execute('DELETE FROM wishlist_items WHERE customer_id = ? AND product_id = ?', [$customerId, $productId]);
    }

    private static function insert(int $customerId, int $productId, float $saved): void
    {
        Database::execute(
            'INSERT INTO wishlist_items (customer_id, product_id, saved_price, created_at) VALUES (?, ?, ?, NOW())',
            [$customerId, $productId, $saved]
        );
    }

    /** Account wishlist as full items for the browser. */
    public static function accountItems(int $customerId, string $role): array
    {
        $catalog = self::catalog($role);
        $out = [];
        foreach (self::savedPrices($customerId) as $id => $saved) {
            if (isset($catalog[$id])) {
                $out[] = self::present($catalog[$id], $saved ?: self::money($catalog[$id]['price']));
            }
        }
        return $out;
    }

    private static function setting(string $key, string $default = '1'): string
    {
        $rows = Database::query('SELECT `value` FROM settings WHERE key_name = ? LIMIT 1', [$key]);
        return $rows ? (string)$rows[0]['value'] : $default;
    }

    private static function siteUrl(): string
    {
        return rtrim((string)(getenv('APP_URL') ?: ''), '/');
    }

    /**
     * Find new drops for every signed-in customer and alert them (site + email + WhatsApp).
     * Each wishlist row is alerted once per new lower price; a price back above the saved price re-arms it.
     */
    public static function runAlerts(): array
    {
        $summary = ['customers' => 0, 'items' => 0, 'in_app' => 0, 'email_sent' => 0, 'email_failed' => 0, 'whatsapp_sent' => 0, 'whatsapp_failed' => 0, 'skipped_not_connected' => 0, 'rearmed' => 0];
        $emailOn = self::setting('price_drop_alerts_email') === '1';
        $waOn = self::setting('price_drop_alerts_whatsapp') === '1';
        $emailReady = Mailer::isConfigured();
        $waReady = WhatsAppCloud::isConfigured();

        $rows = Database::query(
            "SELECT w.id, w.customer_id, w.product_id, w.saved_price, w.alerted_price, c.name, c.email, c.phone, c.type
             FROM wishlist_items w JOIN customers c ON c.id = w.customer_id
             WHERE w.saved_price IS NOT NULL AND w.saved_price > 0 AND (c.status IS NULL OR c.status = 'active')"
        );

        $byCustomer = [];
        foreach ($rows as $r) {
            $role = self::roleFor(['type' => $r['type']]);
            $p = self::catalog($role)[(int)$r['product_id']] ?? null;
            if (!$p) {
                continue;
            }
            $now = self::money($p['price']);
            $saved = self::money($r['saved_price']);
            $alerted = $r['alerted_price'] !== null ? self::money($r['alerted_price']) : null;
            if ($now >= $saved || $now <= 0) {
                if ($alerted !== null) {
                    Database::execute('UPDATE wishlist_items SET alerted_price = NULL, alerted_at = NULL WHERE id = ?', [(int)$r['id']]);
                    $summary['rearmed']++;
                }
                continue;
            }
            if (empty($p['in_stock']) || ($alerted !== null && $now >= $alerted)) {
                continue;
            }
            $cid = (int)$r['customer_id'];
            $byCustomer[$cid]['customer'] = $r;
            $byCustomer[$cid]['items'][] = ['row_id' => (int)$r['id'], 'now' => $now] + self::present($p, $saved);
        }

        $url = self::siteUrl();
        foreach ($byCustomer as $cid => $bundle) {
            $c = $bundle['customer'];
            $items = $bundle['items'];
            $summary['customers']++;
            $summary['items'] += count($items);

            $lines = array_map(fn($i) => sprintf('• %s — was ₹%s, now ₹%s (%d%% less)%s', $i['name'], number_format($i['saved_price']), number_format($i['price']), $i['drop_percent'], $url ? "\n  " . $url . $i['url'] : ''), $items);
            $short = implode(', ', array_map(fn($i) => $i['name'] . ' now ₹' . number_format($i['price']), array_slice($items, 0, 3)));
            $vars = [
                'customer_name' => trim((string)$c['name']) ?: 'there',
                'item_count' => count($items),
                'items' => implode("\n", $lines),
                'items_short' => $short,
                'wishlist_url' => ($url ?: '') . '/wishlist',
            ];

            $first = $items[0];
            $title = count($items) === 1 ? 'Price dropped on ' . $first['name'] : 'Price dropped on ' . count($items) . ' saved items';
            $msg = count($items) === 1
                ? sprintf('Now ₹%s (was ₹%s when you saved it).', number_format($first['price']), number_format($first['saved_price']))
                : $short;
            Database::execute(
                "INSERT INTO notifications (customer_id, type, title, message, link, is_read, created_at) VALUES (?, 'price_drop', ?, ?, ?, 0, NOW())",
                [$cid, $title, $msg, $first['url']]
            );
            $summary['in_app']++;

            if (($emailOn && !$emailReady && trim((string)$c['email']) !== '') || ($waOn && !$waReady && trim((string)$c['phone']) !== '')) {
                $summary['skipped_not_connected']++;
            }
            if ($emailOn && $emailReady && trim((string)$c['email']) !== '') {
                $res = NotificationManager::sendNotification('email', (string)$c['email'], 'dt_price_drop_email', $vars, [
                    'recipient_name' => (string)$c['name'],
                    'html' => self::emailHtml($vars['customer_name'], $items, $url),
                ]);
                $summary[$res['success'] ? 'email_sent' : 'email_failed']++;
            }
            if ($waOn && $waReady && trim((string)$c['phone']) !== '') {
                $res = NotificationManager::sendNotification('whatsapp', (string)$c['phone'], 'dt_price_drop_wa', $vars, [
                    'recipient_name' => (string)$c['name'],
                    'wa_params' => [$vars['customer_name'], (string)$vars['item_count'], $short, $vars['wishlist_url']],
                ]);
                $summary[$res['success'] ? 'whatsapp_sent' : 'whatsapp_failed']++;
            }

            foreach ($items as $i) {
                Database::execute('UPDATE wishlist_items SET alerted_price = ?, alerted_at = NOW() WHERE id = ?', [$i['now'], $i['row_id']]);
            }
        }
        return $summary;
    }

    private static function emailHtml(string $name, array $items, string $url): string
    {
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $rows = '';
        foreach ($items as $i) {
            $img = $i['image'] !== '' ? ($url !== '' && $i['image'][0] === '/' ? $url . $i['image'] : $i['image']) : '';
            $rows .= '<tr><td style="padding:12px 0;border-bottom:1px solid #eee;width:84px">'
                . ($img ? '<img src="' . $e($img) . '" width="72" style="border-radius:8px;display:block" alt="">' : '')
                . '</td><td style="padding:12px;border-bottom:1px solid #eee;font-family:Arial,sans-serif">'
                . '<a href="' . $e($url . $i['url']) . '" style="color:#111;font-weight:bold;text-decoration:none">' . $e($i['name']) . '</a><br>'
                . '<span style="color:#15803D;font-weight:bold;font-size:16px">₹' . number_format($i['price']) . '</span> '
                . '<span style="color:#888;text-decoration:line-through">₹' . number_format($i['saved_price']) . '</span> '
                . '<span style="color:#B8860B;font-weight:bold">' . (int)$i['drop_percent'] . '% less</span></td></tr>';
        }
        return '<div style="max-width:560px;margin:auto;font-family:Arial,sans-serif;color:#222">'
            . '<h2 style="color:#8A681F">Good news, ' . $e($name) . '!</h2>'
            . '<p>The price has dropped on items you saved in your wishlist:</p>'
            . '<table width="100%" cellspacing="0" cellpadding="0">' . $rows . '</table>'
            . '<p style="margin-top:20px"><a href="' . $e($url . '/wishlist') . '" style="background:#B8860B;color:#fff;padding:12px 22px;border-radius:24px;text-decoration:none;font-weight:bold">Shop now</a></p>'
            . '<p style="color:#888;font-size:12px">DT Brand\'s &amp; Jai Hanuman Tex</p></div>';
    }

    /** Numbers for Admin > Notifications > Price Drop Alerts. */
    public static function adminOverview(): array
    {
        $count = fn(string $sql) => (int)(Database::query($sql)[0]['n'] ?? 0);
        $rows = Database::query(
            "SELECT w.id, w.customer_id, w.product_id, w.saved_price, w.alerted_price, w.alerted_at, c.name, c.email, c.phone, c.type
             FROM wishlist_items w JOIN customers c ON c.id = w.customer_id WHERE w.saved_price > 0 ORDER BY w.id DESC LIMIT 500"
        );
        $active = [];
        foreach ($rows as $r) {
            $p = self::catalog(self::roleFor(['type' => $r['type']]))[(int)$r['product_id']] ?? null;
            if ($p && self::money($p['price']) < self::money($r['saved_price'])) {
                $active[] = self::present($p, self::money($r['saved_price'])) + [
                    'customer_name' => (string)$r['name'],
                    'customer_email' => (string)$r['email'],
                    'customer_phone' => (string)$r['phone'],
                    'alerted_at' => $r['alerted_at'],
                ];
            }
        }
        return [
            'watching_customers' => $count('SELECT COUNT(DISTINCT customer_id) AS n FROM wishlist_items WHERE saved_price > 0'),
            'watched_items' => $count('SELECT COUNT(*) AS n FROM wishlist_items WHERE saved_price > 0'),
            'active_drops' => count($active),
            'alerts_30d' => $count("SELECT COUNT(*) AS n FROM notifications WHERE type = 'price_drop' AND created_at >= NOW() - INTERVAL 30 DAY"),
            'drops' => array_slice($active, 0, 100),
            'logs' => NotificationManager::getLogs(['template_key' => 'dt_price_drop_%', 'limit' => 50]),
            'email_enabled' => self::setting('price_drop_alerts_email') === '1',
            'whatsapp_enabled' => self::setting('price_drop_alerts_whatsapp') === '1',
            'email_ready' => Mailer::isConfigured(),
            'whatsapp_ready' => WhatsAppCloud::isConfigured(),
            'last_run' => Database::query("SELECT run_id, started_at, finished_at, result FROM cron_runs WHERE job = 'price_drops' ORDER BY started_at DESC LIMIT 1")[0] ?? null,
        ];
    }
}
