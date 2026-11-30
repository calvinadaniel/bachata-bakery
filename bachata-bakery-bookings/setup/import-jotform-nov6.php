<?php
/**
 * CLI: one-time import of JotForm Warm & Fuzzy (2026-11-06) ticket buyers.
 *
 * Usage: php setup/import-jotform-nov6.php <env-path> [db-host-override]
 *
 * Idempotent: skips booking_ref values that already exist.
 * Source: docs/jotform-warm-fuzzy-2026-11-06.md
 */

declare(strict_types=1);

$envPath = $argv[1] ?? '';
$hostOverride = $argv[2] ?? null;
if ($envPath === '' || !is_file($envPath)) {
    fwrite(STDERR, "Usage: php setup/import-jotform-nov6.php <env-path> [db-host]\n");
    exit(1);
}

foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v] = explode('=', $line, 2);
    $v = trim($v, " \t\"'");
    $_ENV[trim($k)] = $v;
}

if ($hostOverride) {
    $_ENV['DB_HOST'] = $hostOverride;
}

$host = $_ENV['DB_HOST'] ?? 'localhost';
$name = $_ENV['DB_NAME'] ?? '';
$user = $_ENV['DB_USER'] ?? '';
$pass = $_ENV['DB_PASS'] ?? '';

$pdo = new PDO(
    "mysql:host={$host};port=3306;dbname={$name};charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$slug = 'warm-fuzzy-2026-11-06';
$class = $pdo->prepare('SELECT id, title, capacity, seats_sold, status FROM classes WHERE slug = ?');
$class->execute([$slug]);
$row = $class->fetch();
if ($row === false) {
    fwrite(STDERR, "Class not found: {$slug}. Seed Nov classes first.\n");
    exit(1);
}
$classId = (int) $row['id'];

/** @var list<array{ref:string,name:string,email:string,phone:string,seats:int,kits:int,cents:int,notes:?string}> $orders */
$orders = [
    [
        'ref'   => 'BBC-JF-20261106-001',
        'name'  => 'Tracy Smith',
        'email' => 'jotform+tracy-smith@bachatabakery.com',
        'phone' => '(302) 423-3262',
        'seats' => 1,
        'kits'  => 0,
        'cents' => 6000,
        'notes' => 'Seat with Brenda Stary & Vicky Smith. Seating group: Tracy / Brenda / Vicky (3 seats).',
    ],
    [
        'ref'   => 'BBC-JF-20261106-002',
        'name'  => 'Brenda Stary',
        'email' => 'jotform+brenda-stary@bachatabakery.com',
        'phone' => '(201) 755-0075',
        'seats' => 2,
        'kits'  => 1,
        'cents' => 14000,
        'notes' => "Guest: Vicky Smith (sister). Seat with Tracy Smith. Seating group: Tracy / Brenda / Vicky (3 seats).",
    ],
    [
        'ref'   => 'BBC-JF-20261106-003',
        'name'  => 'Donna Virdin',
        'email' => 'jotform+donna-virdin@bachatabakery.com',
        'phone' => '(302) 632-6292',
        'seats' => 3,
        'kits'  => 0,
        'cents' => 18000,
        'notes' => null,
    ],
    [
        'ref'   => 'BBC-JF-20261106-004',
        'name'  => 'Allison McBlain',
        'email' => 'jotform+allison-mcblain@bachatabakery.com',
        'phone' => '(856) 906-0402',
        'seats' => 1,
        'kits'  => 0,
        'cents' => 6000,
        'notes' => null,
    ],
    [
        'ref'   => 'BBC-JF-20261106-005',
        'name'  => 'Daina Smith',
        'email' => 'jotform+daina-smith@bachatabakery.com',
        'phone' => '(410) 920-9600',
        'seats' => 2,
        'kits'  => 0,
        'cents' => 12000,
        'notes' => 'Payment method: Google Pay',
    ],
];

$exists = $pdo->prepare('SELECT id FROM class_bookings WHERE booking_ref = ?');
$insert = $pdo->prepare(
    "INSERT INTO class_bookings
       (booking_ref, class_id, customer_name, customer_email, customer_phone,
        seats_total, seats_json, addons_json, summary, amount_cents,
        payment_status, square_order_id, square_payment_id, special_notes, created_at)
     VALUES (?,?,?,?,?,?,?,?,?,?,'paid','jotform:252817790661061',?,?, '2026-11-06 12:00:00')"
);

$inserted = 0;
$skipped = 0;
$seatDelta = 0;

$pdo->beginTransaction();
try {
    foreach ($orders as $o) {
        $expected = $o['seats'] * 6000 + $o['kits'] * 2000;
        if ($expected !== $o['cents']) {
            throw new RuntimeException("Amount mismatch for {$o['name']}: expected {$expected}, got {$o['cents']}");
        }

        $exists->execute([$o['ref']]);
        if ($exists->fetch()) {
            echo "skip {$o['ref']} ({$o['name']})\n";
            $skipped++;
            continue;
        }

        $seatsJson = [[
            'code'       => 'adult',
            'label'      => 'Adult (21+)',
            'qty'        => $o['seats'],
            'unit_cents' => 6000,
            'line_cents' => $o['seats'] * 6000,
        ]];
        $addonsJson = [];
        if ($o['kits'] > 0) {
            $addonsJson[] = [
                'code'       => 'diy-kit',
                'label'      => 'DIY cookie kit',
                'qty'        => $o['kits'],
                'unit_cents' => 2000,
                'line_cents' => $o['kits'] * 2000,
            ];
        }

        $summaryParts = ["{$o['seats']}× Adult (21+)"];
        if ($o['kits'] > 0) {
            $summaryParts[] = "{$o['kits']}× DIY cookie kit";
        }
        $summary = implode(', ', $summaryParts);

        $insert->execute([
            $o['ref'],
            $classId,
            $o['name'],
            $o['email'],
            $o['phone'],
            $o['seats'],
            json_encode($seatsJson, JSON_UNESCAPED_UNICODE),
            json_encode($addonsJson, JSON_UNESCAPED_UNICODE),
            $summary,
            $o['cents'],
            'jotform-import',
            $o['notes'],
        ]);
        echo "insert {$o['ref']} {$o['name']} seats={$o['seats']} \${$o['cents']}\n";
        $inserted++;
        $seatDelta += $o['seats'];
    }

    // Recalculate seats_sold from paid bookings so re-runs stay correct.
    $sumStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(seats_total),0) AS s FROM class_bookings
          WHERE class_id = ? AND payment_status = 'paid'"
    );
    $sumStmt->execute([$classId]);
    $sold = (int) $sumStmt->fetchColumn();

    $cap = (int) $row['capacity'];
    // Nov 6 class already ran — mark closed (or sold_out if at capacity).
    $status = $sold >= $cap ? 'sold_out' : 'closed';

    $pdo->prepare('UPDATE classes SET seats_sold = ?, status = ? WHERE id = ?')
        ->execute([$sold, $status, $classId]);

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Import failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$check = $pdo->prepare(
    "SELECT COUNT(*) AS rows_n,
            COALESCE(SUM(seats_total),0) AS seats_n,
            COALESCE(SUM(amount_cents),0) AS cents_n
       FROM class_bookings
      WHERE class_id = ? AND booking_ref LIKE 'BBC-JF-20261106-%'"
);
$check->execute([$classId]);
$c = $check->fetch();

$kitCheck = $pdo->prepare(
    "SELECT addons_json FROM class_bookings
      WHERE class_id = ? AND booking_ref LIKE 'BBC-JF-20261106-%'"
);
$kitCheck->execute([$classId]);
$kits = 0;
while ($aj = $kitCheck->fetchColumn()) {
    $decoded = json_decode((string) $aj, true) ?: [];
    foreach ($decoded as $line) {
        if (($line['code'] ?? '') === 'diy-kit') {
            $kits += (int) ($line['qty'] ?? 0);
        }
    }
}

echo "---\n";
echo "inserted={$inserted} skipped={$skipped} seat_delta={$seatDelta}\n";
echo "checks: rows={$c['rows_n']} seats={$c['seats_n']} kits={$kits} cents={$c['cents_n']}\n";
echo "class seats_sold={$sold} status={$status}\n";

$ok = (int) $c['rows_n'] === 5
    && (int) $c['seats_n'] === 9
    && $kits === 1
    && (int) $c['cents_n'] === 56000;
if (!$ok) {
    fwrite(STDERR, "CHECK FAILED\n");
    exit(1);
}
echo "CHECK OK\n";
