<?php
/**
 * api/classes.php
 *
 * GET — Public cookie-class catalog (open + sold_out) with tiers and add-ons.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

require_once __DIR__ . '/helpers/class_catalog.php';

try {
    $pdo = db();
    $classes = listPublicClasses($pdo);

    echo json_encode([
        'classes' => $classes,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[bachata-bakery] classes.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'server_error']);
}
