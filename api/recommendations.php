<?php
/**
 * api/recommendations.php — Personalised "Recommended For You" picks
 * DT Brand's & Jai Hanuman Tex
 *
 * POST JSON (or GET): { viewed: [ids], wishlist: [ids], cart: [ids], limit: 12 }
 * Signed-in customers also get their past orders factored in server-side.
 */
require_once __DIR__ . '/cors.php';
cors_json();

require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/RecommendationEngine.php';

use DTBrand\Auth;
use DTBrand\RecommendationEngine;

try {
    Auth::initSession();
    $user = Auth::getCurrentUser();
    $role = Auth::isAdminLoggedIn()
        ? 'admin'
        : ($user ? strtolower(trim((string)($user['type'] ?? ($user['role'] ?? 'customer')))) : 'guest');

    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_GET;
    }

    $signals = [
        'viewed' => $input['viewed'] ?? [],
        'wishlist' => $input['wishlist'] ?? [],
        'cart' => $input['cart'] ?? [],
    ];
    $limit = min(24, max(4, (int)($input['limit'] ?? 12)));
    $customerId = ($user && !empty($user['id'])) ? (int)$user['id'] : null;

    echo json_encode(
        ['success' => true] + RecommendationEngine::recommend($role, $signals, $customerId, $limit),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
} catch (\Throwable $e) {
    error_log('[recommendations] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Recommendations are unavailable right now.']);
}
