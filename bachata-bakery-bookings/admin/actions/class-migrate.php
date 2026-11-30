<?php
/**
 * admin/actions/class-migrate.php — apply schema-classes.sql if tables are missing.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/auth.php';
require_once dirname(__DIR__, 2) . '/api/helpers/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . adminUrl('classes.php'));
    exit;
}

verifyCsrf();

$pdo = db();
$check = $pdo->query("SHOW TABLES LIKE 'classes'")->fetch();
if ($check) {
    header('Location: ' . adminUrl('classes.php?msg=seeded'));
    exit;
}

$sqlPath = dirname(__DIR__, 2) . '/schema-classes.sql';
if (!is_file($sqlPath)) {
    header('Location: ' . adminUrl('classes.php?msg=error'));
    exit;
}

$sql = (string) file_get_contents($sqlPath);
// Strip comments / SET lines that some hosts reject mid-multi-query.
$statements = array_filter(array_map('trim', preg_split('/;\s*\n/', $sql) ?: []));

try {
    foreach ($statements as $stmt) {
        if ($stmt === '' || str_starts_with($stmt, '--') || preg_match('/^SET\s+/i', $stmt)) {
            continue;
        }
        $pdo->exec($stmt);
    }
    header('Location: ' . adminUrl('classes.php?msg=seeded'));
    exit;
} catch (Throwable $e) {
    error_log('[bachata-bakery] class-migrate: ' . $e->getMessage());
    header('Location: ' . adminUrl('classes.php?msg=error'));
    exit;
}
