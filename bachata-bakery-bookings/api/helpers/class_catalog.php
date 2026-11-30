<?php
/**
 * api/helpers/class_catalog.php
 *
 * Load cookie-class offerings from MySQL for the public API and checkout.
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/time_gate.php';

/** Recompute sold_out vs open from seats_sold / capacity. */
function syncClassStatus(PDO $pdo, int $classId): void
{
    $stmt = $pdo->prepare('SELECT capacity, seats_sold, status FROM classes WHERE id = ?');
    $stmt->execute([$classId]);
    $row = $stmt->fetch();
    if ($row === false) {
        return;
    }

    $status = $row['status'];
    if ($status === 'draft' || $status === 'closed') {
        return;
    }

    $soldOut = (int) $row['seats_sold'] >= (int) $row['capacity'];
    $next = $soldOut ? 'sold_out' : 'open';
    if ($next !== $status) {
        $pdo->prepare('UPDATE classes SET status = ? WHERE id = ?')->execute([$next, $classId]);
    }
}

function fetchClassTiers(PDO $pdo, int $classId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, code, label, price_cents, sort_order
           FROM class_price_tiers WHERE class_id = ? ORDER BY sort_order, id'
    );
    $stmt->execute([$classId]);
    return array_map(static function (array $t): array {
        return [
            'id'          => (int) $t['id'],
            'code'        => $t['code'],
            'label'       => $t['label'],
            'price_cents' => (int) $t['price_cents'],
        ];
    }, $stmt->fetchAll());
}

function fetchClassAddons(PDO $pdo, int $classId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, code, label, price_cents, max_qty, sort_order
           FROM class_addons WHERE class_id = ? ORDER BY sort_order, id'
    );
    $stmt->execute([$classId]);
    return array_map(static function (array $a): array {
        return [
            'id'          => (int) $a['id'],
            'code'        => $a['code'],
            'label'       => $a['label'],
            'price_cents' => (int) $a['price_cents'],
            'max_qty'     => (int) $a['max_qty'],
        ];
    }, $stmt->fetchAll());
}

function formatClassWhen(DateTimeImmutable $starts, DateTimeImmutable $ends): array
{
    $tz = _bakeryTz();
    $starts = $starts->setTimezone($tz);
    $ends = $ends->setTimezone($tz);
    $dateLabel = $starts->format('l, M j, Y');
    $timeLabel = $starts->format('g:i A') . ' – ' . $ends->format('g:i A');
    return [
        'date_label' => $dateLabel,
        'time_label' => $timeLabel,
        'starts_at'  => $starts->format(DATE_RFC3339),
        'ends_at'    => $ends->format(DATE_RFC3339),
    ];
}

/**
 * Public list of bookable classes (open + sold_out so the UI can show scarcity).
 * Draft/closed are omitted.
 */
function listPublicClasses(PDO $pdo): array
{
    $stmt = $pdo->query(
        "SELECT id, slug, title, subtitle, venue, starts_at, ends_at, age_policy,
                capacity, seats_sold, status, description
           FROM classes
          WHERE status IN ('open', 'sold_out')
          ORDER BY starts_at ASC"
    );

    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $out[] = publicClassPayload($pdo, $row);
    }
    return $out;
}

function getClassRow(PDO $pdo, int $classId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT id, slug, title, subtitle, venue, starts_at, ends_at, age_policy,
                capacity, seats_sold, status, description
           FROM classes WHERE id = ?'
    );
    $stmt->execute([$classId]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function publicClassPayload(PDO $pdo, array $row): array
{
    $starts = new DateTimeImmutable($row['starts_at'], _bakeryTz());
    $ends = new DateTimeImmutable($row['ends_at'], _bakeryTz());
    $when = formatClassWhen($starts, $ends);
    $capacity = (int) $row['capacity'];
    $sold = (int) $row['seats_sold'];
    $remaining = max(0, $capacity - $sold);

    return [
        'id'              => (int) $row['id'],
        'slug'            => $row['slug'],
        'title'           => $row['title'],
        'subtitle'        => $row['subtitle'],
        'venue'           => $row['venue'],
        'age_policy'      => $row['age_policy'],
        'description'     => $row['description'],
        'capacity'        => $capacity,
        'seats_sold'      => $sold,
        'seats_remaining' => $remaining,
        'status'          => $row['status'],
        'date_label'      => $when['date_label'],
        'time_label'      => $when['time_label'],
        'starts_at'       => $when['starts_at'],
        'ends_at'         => $when['ends_at'],
        'tiers'           => fetchClassTiers($pdo, (int) $row['id']),
        'addons'          => fetchClassAddons($pdo, (int) $row['id']),
    ];
}
