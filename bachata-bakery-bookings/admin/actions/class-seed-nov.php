<?php
/**
 * admin/actions/class-seed-nov.php — seed the two Nov 2026 cookie classes if missing.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/auth.php';
require_once dirname(__DIR__, 2) . '/api/helpers/db.php';
require_once dirname(__DIR__, 2) . '/api/helpers/time_gate.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . adminUrl('classes.php'));
    exit;
}

verifyCsrf();
$pdo = db();

$seeds = [
    [
        'slug' => 'warm-fuzzy-2026-11-06',
        'title' => 'Warm & Fuzzy',
        'subtitle' => 'Decorate & sip · 21+',
        'venue' => 'Social at Main, Smyrna, DE',
        'starts_at' => '2026-11-06 19:00:00',
        'ends_at' => '2026-11-06 21:00:00',
        'age_policy' => '21+',
        'capacity' => 12,
        'status' => 'open',
        'description' => 'Beginner-friendly cookie decorating class. Decorate six cookies and take them home.',
        'tiers' => [
            ['code' => 'adult', 'label' => 'Adult (21+)', 'price_cents' => 6000],
        ],
        'addons' => [
            ['code' => 'diy-kit', 'label' => 'DIY cookie kit', 'price_cents' => 2000, 'max_qty' => 5],
            ['code' => 'cutters', 'label' => 'Cookie cutters', 'price_cents' => 500, 'max_qty' => 10],
        ],
    ],
    [
        'slug' => 'pumpkin-patch-2026-11-20',
        'title' => 'Pumpkin Patch Party',
        'subtitle' => 'All ages welcome',
        'venue' => 'Social at Main, Smyrna, DE',
        'starts_at' => '2026-11-20 18:30:00',
        'ends_at' => '2026-11-20 20:30:00',
        'age_policy' => 'All ages',
        'capacity' => 16,
        'status' => 'open',
        'description' => 'Family-friendly cookie decorating. Kids under 12 welcome with an adult.',
        'tiers' => [
            ['code' => 'adult', 'label' => 'Adult', 'price_cents' => 6000],
            ['code' => 'under-12', 'label' => 'Under 12', 'price_cents' => 4000],
        ],
        'addons' => [
            ['code' => 'diy-kit', 'label' => 'DIY cookie kit', 'price_cents' => 2000, 'max_qty' => 5],
            ['code' => 'cutters', 'label' => 'Cookie cutters', 'price_cents' => 500, 'max_qty' => 10],
        ],
    ],
];

try {
    $pdo->beginTransaction();
    $exists = $pdo->prepare('SELECT id FROM classes WHERE slug = ?');
    $insClass = $pdo->prepare(
        'INSERT INTO classes
           (slug, title, subtitle, venue, starts_at, ends_at, age_policy, capacity, seats_sold, status, description)
         VALUES (?,?,?,?,?,?,?,?,0,?,?)'
    );
    $insTier = $pdo->prepare(
        'INSERT INTO class_price_tiers (class_id, code, label, price_cents, sort_order) VALUES (?,?,?,?,?)'
    );
    $insAddon = $pdo->prepare(
        'INSERT INTO class_addons (class_id, code, label, price_cents, max_qty, sort_order) VALUES (?,?,?,?,?,?)'
    );

    foreach ($seeds as $s) {
        $exists->execute([$s['slug']]);
        if ($exists->fetch()) {
            continue;
        }
        $insClass->execute([
            $s['slug'], $s['title'], $s['subtitle'], $s['venue'],
            $s['starts_at'], $s['ends_at'], $s['age_policy'], $s['capacity'],
            $s['status'], $s['description'],
        ]);
        $classId = (int) $pdo->lastInsertId();
        foreach ($s['tiers'] as $i => $t) {
            $insTier->execute([$classId, $t['code'], $t['label'], $t['price_cents'], $i]);
        }
        foreach ($s['addons'] as $i => $a) {
            $insAddon->execute([$classId, $a['code'], $a['label'], $a['price_cents'], $a['max_qty'], $i]);
        }
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[bachata-bakery] class-seed-nov: ' . $e->getMessage());
    header('Location: ' . adminUrl('classes.php?msg=error'));
    exit;
}

header('Location: ' . adminUrl('classes.php?msg=seeded'));
exit;
