<?php
/**
 * CLI: php setup/apply-class-schema.php <env-path> [db-host-override]
 */

declare(strict_types=1);

$envPath = $argv[1] ?? '';
$hostOverride = $argv[2] ?? null;
if ($envPath === '' || !is_file($envPath)) {
    fwrite(STDERR, "Usage: php setup/apply-class-schema.php <env-path> [db-host]\n");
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
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

if ($pdo->query("SHOW TABLES LIKE 'classes'")->fetch()) {
    echo "classes table already exists\n";
} else {
    $sql = file_get_contents(dirname(__DIR__) . '/schema-classes.sql');
    foreach (preg_split('/;\s*\n/', $sql) ?: [] as $stmt) {
        $stmt = trim($stmt);
        if ($stmt === '' || str_starts_with($stmt, '--') || preg_match('/^SET\s+/i', $stmt)) {
            continue;
        }
        $pdo->exec($stmt);
    }
    echo "schema applied\n";
}

$count = (int) $pdo->query('SELECT COUNT(*) FROM classes')->fetchColumn();
if ($count > 0) {
    echo "classes already seeded ({$count})\n";
    exit(0);
}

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
        'description' => 'Beginner-friendly cookie decorating class.',
        'tiers' => [['adult', 'Adult (21+)', 6000]],
        'addons' => [['diy-kit', 'DIY cookie kit', 2000, 5], ['cutters', 'Cookie cutters', 500, 10]],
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
        'description' => 'Family-friendly cookie decorating.',
        'tiers' => [['adult', 'Adult', 6000], ['under-12', 'Under 12', 4000]],
        'addons' => [['diy-kit', 'DIY cookie kit', 2000, 5], ['cutters', 'Cookie cutters', 500, 10]],
    ],
    [
        'slug' => 'candyland-2026-12-17',
        'title' => 'Candyland Cookie Party',
        'subtitle' => 'All ages · Decorate & sip',
        'venue' => 'Social at Main, Smyrna, DE',
        'starts_at' => '2026-12-17 18:30:00',
        'ends_at' => '2026-12-17 20:30:00',
        'age_policy' => 'All ages',
        'capacity' => 16,
        'status' => 'open',
        'description' => 'The Gingerbread Man is throwing a party, and everyone in Candyland is invited! Decorate six sugar cookies. Complimentary adult and non-alcoholic drinks. Family friendly, all ages.',
        'tiers' => [['adult', 'Adult', 6000], ['under-12', 'Under 12', 4000]],
        'addons' => [['diy-kit', 'DIY cookie kit', 2000, 5], ['cutters', 'Cookie cutters', 500, 10]],
    ],
    [
        'slug' => 'snuggles-snowflakes-2027-01-29',
        'title' => 'Snuggles & Snowflakes Cookie Party',
        'subtitle' => 'All ages · Decorate & sip',
        'venue' => 'Social at Main, Smyrna, DE',
        'starts_at' => '2027-01-29 19:00:00',
        'ends_at' => '2027-01-29 21:00:00',
        'age_policy' => 'All ages',
        'capacity' => 16,
        'status' => 'open',
        'description' => 'Brrr! The little bear is bundling up for the first snowfall. Help him get cozy by decorating his boots, mittens, and a few snowflakes to keep him warm. Six cookies, complimentary adult and non-alcoholic drinks, all ages welcome.',
        'tiers' => [['adult', 'Adult', 6000], ['under-12', 'Under 12', 4000]],
        'addons' => [['diy-kit', 'DIY cookie kit', 2000, 5], ['cutters', 'Cookie cutters', 500, 10]],
    ],
];

$ins = $pdo->prepare(
    'INSERT INTO classes (slug,title,subtitle,venue,starts_at,ends_at,age_policy,capacity,seats_sold,status,description)
     VALUES (?,?,?,?,?,?,?,?,0,?,?)'
);
$tier = $pdo->prepare('INSERT INTO class_price_tiers (class_id,code,label,price_cents,sort_order) VALUES (?,?,?,?,?)');
$addon = $pdo->prepare('INSERT INTO class_addons (class_id,code,label,price_cents,max_qty,sort_order) VALUES (?,?,?,?,?,?)');

foreach ($seeds as $s) {
    $ins->execute([
        $s['slug'], $s['title'], $s['subtitle'], $s['venue'], $s['starts_at'], $s['ends_at'],
        $s['age_policy'], $s['capacity'], $s['status'], $s['description'],
    ]);
    $id = (int) $pdo->lastInsertId();
    foreach ($s['tiers'] as $i => $t) {
        $tier->execute([$id, $t[0], $t[1], $t[2], $i]);
    }
    foreach ($s['addons'] as $i => $a) {
        $addon->execute([$id, $a[0], $a[1], $a[2], $a[3], $i]);
    }
}

echo 'seeded ' . count($seeds) . " classes\n";
