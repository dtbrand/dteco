<?php

namespace DTBrand;

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ProductCatalog.php';

/**
 * RecommendationEngine — ranks the live catalogue against a shopper's real signals:
 * recently viewed, wishlist, bag (sent by the browser) and past orders (from MySQL).
 * With no signals it falls back to a popularity ranking (bestseller, rating, reviews).
 */
class RecommendationEngine
{
    private const VERBS = ['purchased' => 'bought', 'cart' => 'added', 'wishlist' => 'saved', 'viewed' => 'viewed'];
    private const WEIGHTS = ['purchased' => 4.0, 'cart' => 3.0, 'wishlist' => 3.0, 'viewed' => 2.0];

    public static function recommend(string $role, array $signals, ?int $customerId = null, int $limit = 12): array
    {
        $byId = [];
        foreach (ProductCatalog::getForRole($role) as $p) {
            if (!empty($p['id'])) {
                $byId[(int)$p['id']] = $p;
            }
        }

        $ids = [];
        foreach (['viewed', 'wishlist', 'cart'] as $kind) {
            $ids[$kind] = self::cleanIds($signals[$kind] ?? [], $byId);
        }
        $ids['purchased'] = $customerId ? self::purchasedIds($customerId, $byId) : [];

        $profile = self::buildProfile($ids, $byId);
        $personal = $profile['weight'] > 0;
        $exclude = array_flip(array_merge($ids['cart'], $ids['purchased']));
        $maxPop = 1.0;
        foreach ($byId as $p) {
            $maxPop = max($maxPop, self::popularity($p));
        }

        $seen = array_flip(array_merge($ids['viewed'], $ids['wishlist']));
        $ranked = [];
        foreach ($byId as $id => $p) {
            if (isset($exclude[$id]) || empty($p['in_stock'])) {
                continue;
            }
            $pop = self::popularity($p) / $maxPop;
            if ($personal) {
                [$affinity, $reason] = self::affinity($p, $profile);
                $score = 0.85 * $affinity + 0.15 * $pop;
            } else {
                $score = $pop;
                $reason = self::trendingReason($p);
            }
            $isSeen = $personal && isset($seen[$id]);
            $ranked[] = self::present($p, $score, $reason, $personal && !$isSeen) + ['seen' => $isSeen];
        }

        // New discoveries first; pieces the shopper already viewed/saved follow as reminders.
        usort($ranked, fn($a, $b) => [$a['seen'], $b['score']] <=> [$b['seen'], $a['score']]);
        $ranked = array_slice($ranked, 0, max(1, $limit));

        $categories = [];
        foreach ($ranked as &$item) {
            $categories[$item['category']] = ($categories[$item['category']] ?? 0) + 1;
            unset($item['score'], $item['seen']);
        }
        unset($item);
        arsort($categories);

        return [
            'mode' => $personal ? 'personal' : 'trending',
            'signals' => array_map('count', $ids),
            'categories' => array_map(fn($name, $count) => ['name' => $name, 'count' => $count], array_keys($categories), $categories),
            'products' => $ranked,
        ];
    }

    private static function cleanIds($raw, array $byId): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        $out = [];
        foreach ((array)$raw as $v) {
            $id = (int)(is_array($v) ? ($v['id'] ?? $v['product_id'] ?? 0) : $v);
            if ($id > 0 && isset($byId[$id]) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return array_slice($out, 0, 30);
    }

    private static function purchasedIds(int $customerId, array $byId): array
    {
        $rows = Database::query(
            "SELECT oi.product_id FROM order_items oi JOIN orders o ON o.id = oi.order_id
             WHERE o.customer_id = ? ORDER BY o.created_at DESC LIMIT 40",
            [$customerId]
        );
        return self::cleanIds(array_column($rows, 'product_id'), $byId);
    }

    private static function buildProfile(array $ids, array $byId): array
    {
        $profile = ['category' => [], 'fabric' => [], 'occasion' => [], 'anchors' => [], 'weight' => 0.0, 'price_sum' => 0.0];
        foreach (self::WEIGHTS as $kind => $base) {
            foreach ($ids[$kind] as $rank => $id) {
                $p = $byId[$id];
                $w = $kind === 'viewed' ? $base * max(0.4, 1 - 0.08 * $rank) : $base;
                foreach (['category', 'fabric', 'occasion'] as $attr) {
                    $key = self::key($p[$attr] ?? '');
                    if ($key !== '') {
                        $profile[$attr][$key] = ($profile[$attr][$key] ?? 0) + $w;
                    }
                }
                $profile['weight'] += $w;
                $profile['price_sum'] += $w * (float)($p['price'] ?? 0);
                $profile['anchors'][] = ['kind' => $kind, 'w' => $w, 'p' => $p];
            }
        }
        $profile['price_avg'] = $profile['weight'] > 0 ? $profile['price_sum'] / $profile['weight'] : 0;
        return $profile;
    }

    private static function affinity(array $p, array $profile): array
    {
        $share = function (string $attr) use ($p, $profile): float {
            $key = self::key($p[$attr] ?? '');
            $max = $profile[$attr] ? max($profile[$attr]) : 0;
            return ($key !== '' && $max > 0) ? ($profile[$attr][$key] ?? 0) / $max : 0.0;
        };
        $price = (float)($p['price'] ?? 0);
        $avg = (float)$profile['price_avg'];
        $priceFit = ($avg > 0 && $price > 0) ? max(0.0, 1 - abs($price - $avg) / $avg) : 0.0;

        $cat = $share('category');
        $fab = $share('fabric');
        $occ = $share('occasion');
        $affinity = 0.45 * $cat + 0.2 * $fab + 0.15 * $occ + 0.2 * $priceFit;

        $reason = null;
        foreach ($profile['anchors'] as $a) {
            if ((int)$a['p']['id'] === (int)$p['id'] && in_array($a['kind'], ['wishlist', 'viewed'], true)) {
                $reason = $a['kind'] === 'wishlist'
                    ? ['type' => 'saved', 'text' => 'Saved in your wishlist']
                    : ['type' => 'revisit', 'text' => 'You viewed this recently'];
                break;
            }
        }
        foreach (['category' => 'because', 'fabric' => 'fabric'] as $attr => $type) {
            if ($reason !== null || self::key($p[$attr] ?? '') === '') {
                continue;
            }
            foreach ($profile['anchors'] as $a) {
                if ((int)$a['p']['id'] !== (int)$p['id'] && self::key($a['p'][$attr] ?? '') === self::key($p[$attr])) {
                    $name = (string)($a['p']['name'] ?? 'a similar piece');
                    $reason = $type === 'because'
                        ? ['type' => 'because', 'text' => 'Because you ' . self::VERBS[$a['kind']] . ' ' . $name]
                        : ['type' => 'fabric', 'text' => 'Same ' . $p['fabric'] . ' as ' . $name];
                    break;
                }
            }
        }
        if ($reason === null && $priceFit >= 0.6) {
            $reason = ['type' => 'price', 'text' => 'Within the price range you browse'];
        }
        return [$affinity, $reason ?? self::trendingReason($p)];
    }

    private static function popularity(array $p): float
    {
        $rating = (float)($p['rating'] ?? 0);
        $reviews = (int)($p['reviews_count'] ?? 0);
        return 1.0
            + (!empty($p['is_bestseller']) ? 2.0 : 0.0)
            + (!empty($p['is_featured']) ? 1.0 : 0.0)
            + ($rating / 5) * log10(1 + $reviews)
            + min(1.0, (int)($p['stock_qty'] ?? 0) / 50) * 0.3;
    }

    private static function trendingReason(array $p): array
    {
        $reviews = (int)($p['reviews_count'] ?? 0);
        if ($reviews > 0 && (float)$p['rating'] >= 4) {
            return ['type' => 'rated', 'text' => 'Rated ' . number_format((float)$p['rating'], 1) . ' by ' . $reviews . ' shopper' . ($reviews === 1 ? '' : 's')];
        }
        if (!empty($p['is_bestseller'])) {
            return ['type' => 'bestseller', 'text' => 'Bestseller in ' . ($p['category'] ?: 'our store')];
        }
        return ['type' => 'new', 'text' => 'Fresh in ' . ($p['category'] ?: 'the collection')];
    }

    private static function present(array $p, float $score, array $reason, bool $personal): array
    {
        $price = (float)($p['price'] ?? 0);
        $mrp = (float)($p['old_price'] ?? 0);
        return [
            'id' => (int)$p['id'],
            'name' => (string)($p['name'] ?? ''),
            'category' => (string)($p['category'] ?? ''),
            'fabric' => (string)($p['fabric'] ?? ''),
            'price' => $price,
            'old_price' => $mrp > $price ? $mrp : 0,
            'discount' => ($mrp > $price && $price > 0) ? (int)round(($mrp - $price) / $mrp * 100) : 0,
            'rating' => (float)($p['rating'] ?? 0),
            'reviews_count' => (int)($p['reviews_count'] ?? 0),
            'image' => (string)($p['image'] ?? ''),
            'stock_qty' => (int)($p['stock_qty'] ?? 0),
            'badge' => (string)($p['badge'] ?? ''),
            'url' => '/product.php?id=' . (int)$p['id'],
            'match' => $personal ? max(1, min(99, (int)round($score * 100))) : null,
            'reason' => $reason,
            'score' => $score,
        ];
    }

    private static function key($v): string
    {
        return strtolower(trim((string)$v));
    }
}
