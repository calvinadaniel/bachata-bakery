<?php
/**
 * admin/actions/class-save.php — create/update class + replace tiers/addons.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/auth.php';
require_once dirname(__DIR__, 2) . '/api/helpers/db.php';
require_once dirname(__DIR__, 2) . '/api/helpers/time_gate.php';
require_once dirname(__DIR__, 2) . '/api/helpers/class_catalog.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . adminUrl('classes.php'));
    exit;
}

verifyCsrf();

$pdo = db();
$id = isset($_POST['id']) && ctype_digit((string) $_POST['id']) ? (int) $_POST['id'] : 0;

$title = trim((string) ($_POST['title'] ?? ''));
$slug = strtolower(trim((string) ($_POST['slug'] ?? '')));
$subtitle = trim((string) ($_POST['subtitle'] ?? ''));
$venue = trim((string) ($_POST['venue'] ?? ''));
$age = trim((string) ($_POST['age_policy'] ?? ''));
$desc = trim((string) ($_POST['description'] ?? ''));
$capacity = (int) ($_POST['capacity'] ?? 0);
$status = (string) ($_POST['status'] ?? 'draft');
$startsRaw = (string) ($_POST['starts_at'] ?? '');
$endsRaw = (string) ($_POST['ends_at'] ?? '');

$okStatus = in_array($status, ['draft', 'open', 'closed', 'sold_out'], true);
$slugOk = (bool) preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug);
$starts = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $startsRaw, _bakeryTz())
    ?: DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $startsRaw, _bakeryTz());
$ends = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $endsRaw, _bakeryTz())
    ?: DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $endsRaw, _bakeryTz());

if ($title === '' || $venue === '' || !$slugOk || $capacity < 1 || $capacity > 200
    || !$okStatus || $starts === false || $ends === false || $ends <= $starts) {
    header('Location: ' . adminUrl('classes.php?msg=error'));
    exit;
}

$tiers = [];
$codes = $_POST['tier_code'] ?? [];
$labels = $_POST['tier_label'] ?? [];
$prices = $_POST['tier_price'] ?? [];
if (is_array($codes) && is_array($labels) && is_array($prices)) {
    foreach ($codes as $i => $code) {
        $code = strtolower(trim((string) $code));
        $label = trim((string) ($labels[$i] ?? ''));
        $price = (float) ($prices[$i] ?? 0);
        if ($code === '' || $label === '') {
            continue;
        }
        if (!preg_match('/^[a-z0-9\-]+$/', $code) || $price < 0) {
            header('Location: ' . adminUrl('classes.php?msg=error'));
            exit;
        }
        $tiers[] = [
            'code' => $code,
            'label' => $label,
            'price_cents' => (int) round($price * 100),
            'sort_order' => count($tiers),
        ];
    }
}
if ($tiers === []) {
    header('Location: ' . adminUrl('classes.php?msg=error'));
    exit;
}

$addons = [];
$ac = $_POST['addon_code'] ?? [];
$al = $_POST['addon_label'] ?? [];
$ap = $_POST['addon_price'] ?? [];
$am = $_POST['addon_max'] ?? [];
if (is_array($ac) && is_array($al) && is_array($ap)) {
    foreach ($ac as $i => $code) {
        $code = strtolower(trim((string) $code));
        $label = trim((string) ($al[$i] ?? ''));
        if ($code === '' && $label === '') {
            continue;
        }
        $price = (float) ($ap[$i] ?? 0);
        $max = (int) ($am[$i] ?? 10);
        if (!preg_match('/^[a-z0-9\-]+$/', $code) || $label === '' || $price < 0 || $max < 1) {
            header('Location: ' . adminUrl('classes.php?msg=error'));
            exit;
        }
        $addons[] = [
            'code' => $code,
            'label' => $label,
            'price_cents' => (int) round($price * 100),
            'max_qty' => min(50, $max),
            'sort_order' => count($addons),
        ];
    }
}

$startsSql = $starts->format('Y-m-d H:i:s');
$endsSql = $ends->format('Y-m-d H:i:s');

try {
    $pdo->beginTransaction();

    if ($id > 0) {
        $existing = getClassRow($pdo, $id);
        if ($existing === null) {
            throw new RuntimeException('missing');
        }
        // Don't lower capacity below seats already sold.
        if ($capacity < (int) $existing['seats_sold']) {
            throw new RuntimeException('capacity');
        }
        $pdo->prepare(
            'UPDATE classes SET slug=?, title=?, subtitle=?, venue=?, starts_at=?, ends_at=?,
                age_policy=?, capacity=?, status=?, description=? WHERE id=?'
        )->execute([
            $slug, $title, $subtitle !== '' ? $subtitle : null, $venue,
            $startsSql, $endsSql, $age !== '' ? $age : null, $capacity, $status,
            $desc !== '' ? $desc : null, $id,
        ]);
        $pdo->prepare('DELETE FROM class_price_tiers WHERE class_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM class_addons WHERE class_id = ?')->execute([$id]);
        $classId = $id;
    } else {
        $pdo->prepare(
            'INSERT INTO classes
               (slug, title, subtitle, venue, starts_at, ends_at, age_policy, capacity, seats_sold, status, description)
             VALUES (?,?,?,?,?,?,?,?,0,?,?)'
        )->execute([
            $slug, $title, $subtitle !== '' ? $subtitle : null, $venue,
            $startsSql, $endsSql, $age !== '' ? $age : null, $capacity, $status,
            $desc !== '' ? $desc : null,
        ]);
        $classId = (int) $pdo->lastInsertId();
    }

    $tierIns = $pdo->prepare(
        'INSERT INTO class_price_tiers (class_id, code, label, price_cents, sort_order) VALUES (?,?,?,?,?)'
    );
    foreach ($tiers as $t) {
        $tierIns->execute([$classId, $t['code'], $t['label'], $t['price_cents'], $t['sort_order']]);
    }

    $addonIns = $pdo->prepare(
        'INSERT INTO class_addons (class_id, code, label, price_cents, max_qty, sort_order) VALUES (?,?,?,?,?,?)'
    );
    foreach ($addons as $a) {
        $addonIns->execute([$classId, $a['code'], $a['label'], $a['price_cents'], $a['max_qty'], $a['sort_order']]);
    }

    if ($status === 'open' || $status === 'sold_out') {
        syncClassStatus($pdo, $classId);
    }

    $pdo->commit();
    header('Location: ' . adminUrl('classes.php?msg=saved'));
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[bachata-bakery] class-save: ' . $e->getMessage());
    header('Location: ' . adminUrl('classes.php?msg=error'));
    exit;
}
