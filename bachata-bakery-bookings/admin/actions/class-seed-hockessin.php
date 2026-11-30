<?php
/**
 * admin/actions/class-seed-hockessin.php
 * Seed the Jan 11 2027 Hockessin Cookie Decorating Class if missing.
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
        'slug' => 'cookie-decorating-hockessin-2027-01-11',
        'title' => 'Cookie Decorating Class',
        'subtitle' => 'Snuggles & Snowflakes · all ages',
        'venue' => 'Hockessin Recreation Center, Hockessin, DE',
        'starts_at' => '2027-01-11 18:00:00',
        'ends_at' => '2027-01-11 20:00:00',
        'age_policy' => 'All ages',
        'capacity' => 30,
        'status' => 'open',
        'description' => 'Cookie decorating class at Hockessin Recreation Center. Six cookies, icing, a recipe card, a practice sheet, complimentary refreshments, and a take-home box. No alcohol is served. All ages welcome.',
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
    error_log('[bachata-bakery] class-seed-hockessin: ' . $e->getMessage());
    header('Location: ' . adminUrl('classes.php?msg=error'));
    exit;
}

header('Location: ' . adminUrl('classes.php?msg=seeded-hockessin'));
exit;
