<?php
/**
 * CLI: import JotForm cinnamon-roll presale orders into `orders`.
 *
 * Usage: php setup/import-jotform-presale.php <env-path> [db-host-override]
 *
 * Source: docs/jotform-cinnamon-roll-presale-2026-11-07.md
 * Idempotent on order_ref.
 */

declare(strict_types=1);

$envPath = $argv[1] ?? '';
$hostOverride = $argv[2] ?? null;
if ($envPath === '' || !is_file($envPath)) {
    fwrite(STDERR, "Usage: php setup/import-jotform-presale.php <env-path> [db-host]\n");
    exit(1);
}

foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v] = explode('=', $line, 2);
    $_ENV[trim($k)] = trim($v, " \t\"'");
}
if ($hostOverride) {
    $_ENV['DB_HOST'] = $hostOverride;
}

$pdo = new PDO(
    sprintf(
        'mysql:host=%s;port=3306;dbname=%s;charset=utf8mb4',
        $_ENV['DB_HOST'] ?? 'localhost',
        $_ENV['DB_NAME'] ?? ''
    ),
    $_ENV['DB_USER'] ?? '',
    $_ENV['DB_PASS'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

/** Wednesday that closes the order week containing $when (America/New_York). */
function windowIdFor(string $when): string
{
    $now = new DateTimeImmutable($when, new DateTimeZone('America/New_York'));
    $dow = (int) $now->format('N');
    $days = match (true) {
        $dow === 7 => 3,
        $dow <= 3  => 3 - $dow,
        default    => 10 - $dow,
    };
    return $now->setTime(0, 0)->modify("+{$days} days")->format('Y-m-d');
}

$idMap = [
    'Sugar Cookie'     => 'cookie-preset',
    'El Clásico'       => 'roll-clasico',
    'La Dominicana'    => 'roll-dominicana',
    'Café con Leche'   => 'roll-cafe',
    'Choco Banana'     => 'roll-choco-banana',
    'Classic'          => 'tl-classic',
    'Coffee'           => 'tl-coffee',
];

$orders = [
    [
        'ref'        => 'BB-JF-20261014-01',
        'submission' => '6678427560615397416',
        'at'         => '2026-10-14 23:07:25',
        'name'       => 'Ashanti D',
        'email'      => 'adillard01@comcast.net',
        'phone'      => '(856) 287-3618',
        'cents'      => 5500,
        'method'     => 'cash_app_pay',
        'items'      => [
            ['Sugar Cookie', 1, 700],
            ['El Clásico', 2, 800],
            ['Café con Leche', 1, 800],
            ['Choco Banana', 1, 800],
            ['Classic', 1, 800],
            ['Coffee', 1, 800],
        ],
        'notes'      => 'JotForm payment_method: cash_app_pay',
    ],
    [
        'ref'        => 'BB-JF-20260411-02',
        'submission' => '6517689863319617335',
        'at'         => '2026-04-11 22:09:49',
        'name'       => 'Tresa Mckinley',
        'email'      => 'Tresagayle@hotmail.com',
        'phone'      => '(732) 865-5355',
        'cents'      => 1600,
        'method'     => 'card',
        'items'      => [
            ['La Dominicana', 2, 800],
        ],
        'notes'      => 'JotForm payment_method: card',
    ],
    [
        'ref'        => 'BB-JF-20260411-01',
        'submission' => '6517304725221613730',
        'at'         => '2026-04-11 11:27:55',
        'name'       => 'Indi Pritt',
        'email'      => 'indivh3@gmail.com',
        'phone'      => '(302) 287-8810',
        'cents'      => 3100,
        'method'     => 'card',
        'items'      => [
            ['El Clásico', 1, 700], // historical $7 price
            ['La Dominicana', 2, 800],
            ['Café con Leche', 1, 800],
        ],
        'notes'      => 'JotForm payment_method: card. El Clásico charged at $7.00 (form later $8.00).',
    ],
];

$exists = $pdo->prepare('SELECT id FROM orders WHERE order_ref = ?');
$insert = $pdo->prepare(
    "INSERT INTO orders
       (order_ref, window_id, customer_name, customer_email, customer_phone,
        quantity, product_variant, items_json, special_notes,
        payment_status, square_order_id, square_payment_id, amount_cents, created_at)
     VALUES (?,?,?,?,?,?,?,?,?,'paid',?,?,?,?)"
);
$capUpsert = $pdo->prepare(
    "INSERT INTO order_caps (window_id, rolls_sold, orders_placed, rolls_max, orders_max, force_closed)
     VALUES (?, ?, 1, 100, 50, 0)
     ON DUPLICATE KEY UPDATE
       rolls_sold = rolls_sold + VALUES(rolls_sold),
       orders_placed = orders_placed + 1"
);

$inserted = 0;
$skipped = 0;

$pdo->beginTransaction();
try {
    foreach ($orders as $o) {
        $lines = [];
        $qty = 0;
        $lineSum = 0;
        foreach ($o['items'] as [$name, $q, $unit]) {
            if (!isset($idMap[$name])) {
                throw new RuntimeException("Unknown product: {$name}");
            }
            $line = $q * $unit;
            $lines[] = [
                'id'         => $idMap[$name],
                'name'       => $name,
                'qty'        => $q,
                'unit_cents' => $unit,
                'line_cents' => $line,
                'category'   => match (true) {
                    str_starts_with($idMap[$name], 'roll-') => 'cinnamon_roll',
                    str_starts_with($idMap[$name], 'tl-') => 'tres_leches',
                    default => 'sugar_cookie',
                },
            ];
            $qty += $q;
            $lineSum += $line;
        }
        if ($lineSum !== $o['cents']) {
            throw new RuntimeException("Line sum {$lineSum} != total {$o['cents']} for {$o['name']}");
        }

        $exists->execute([$o['ref']]);
        if ($exists->fetch()) {
            echo "skip {$o['ref']} ({$o['name']})\n";
            $skipped++;
            continue;
        }

        $summary = implode(', ', array_map(static fn($l) => "{$l['qty']}× {$l['name']}", $lines));
        $window = windowIdFor($o['at']);

        $insert->execute([
            $o['ref'],
            $window,
            $o['name'],
            $o['email'],
            $o['phone'],
            $qty,
            mb_substr($summary, 0, 255),
            json_encode($lines, JSON_UNESCAPED_UNICODE),
            $o['notes'],
            'jotform:253028973146057',
            'jotform:' . $o['submission'],
            $o['cents'],
            $o['at'],
        ]);
        $capUpsert->execute([$window, $qty]);
        echo "insert {$o['ref']} {$o['name']} window={$window} qty={$qty} \${$o['cents']}\n";
        $inserted++;
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Import failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$check = $pdo->query(
    "SELECT COUNT(*) AS n, COALESCE(SUM(amount_cents),0) AS cents, COALESCE(SUM(quantity),0) AS qty
       FROM orders WHERE order_ref LIKE 'BB-JF-%'"
)->fetch();

echo "---\n";
echo "inserted={$inserted} skipped={$skipped}\n";
echo "checks: rows={$check['n']} qty={$check['qty']} cents={$check['cents']}\n";

$ok = (int) $check['n'] === 3
    && (int) $check['cents'] === 10200
    && (int) $check['qty'] === 13;
if (!$ok) {
    fwrite(STDERR, "CHECK FAILED\n");
    exit(1);
}
echo "CHECK OK\n";
