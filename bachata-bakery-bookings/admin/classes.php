<?php
/**
 * admin/classes.php — list cookie classes + seats sold.
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__) . '/api/helpers/db.php';
require_once dirname(__DIR__) . '/api/helpers/time_gate.php';
require_once __DIR__ . '/chrome.php';

$pdo = db();
$flashMap = [
    'saved'  => ['Class saved.', 'success'],
    'seeded' => ['November classes seeded (or already present).', 'success'],
    'seeded-candyland' => ['Candyland Dec 17 seeded (or already present).', 'success'],
    'seeded-snuggles' => ['Snuggles & Snowflakes Jan 29 seeded (or already present).', 'success'],
    'seeded-hockessin' => ['Hockessin Cookie Decorating Class, Jan 11, seeded (or already present).', 'success'],
    'error'  => ['Could not save class. Check the form and try again.', 'error'],
];
$flash = $flashMap[$_GET['msg'] ?? ''] ?? null;

$rows = $pdo->query(
    "SELECT c.id, c.slug, c.title, c.starts_at, c.ends_at, c.capacity, c.seats_sold, c.status, c.venue,
            (SELECT COUNT(*) FROM class_bookings b WHERE b.class_id = c.id AND b.payment_status = 'paid') AS paid_bookings
       FROM classes c
      ORDER BY c.starts_at DESC"
)->fetchAll();

adminHead('Classes');
?>
<body>
<?php adminTopbar('classes'); ?>

  <div class="main">
    <p class="page-eyebrow">Cookie classes</p>
    <h1 class="page-title">Class desk</h1>
    <p class="page-lede">Create offerings, set capacity and prices, then open seats for booking.</p>

    <?php if ($flash): ?>
      <p class="flash flash-<?= esc($flash[1]) ?>"><?= esc($flash[0]) ?></p>
    <?php endif; ?>

    <div class="toolbar">
      <a class="btn btn-primary" href="<?= esc(adminUrl('class-edit.php')) ?>">+ New class</a>
      <form method="post" action="<?= esc(adminUrl('actions/class-migrate.php')) ?>" style="display:inline">
        <input type="hidden" name="csrf_token" value="<?= esc(CSRF_TOKEN) ?>">
        <button class="btn btn-secondary btn-line" type="submit">Install class tables</button>
      </form>
      <form method="post" action="<?= esc(adminUrl('actions/class-seed-nov.php')) ?>" style="display:inline">
        <input type="hidden" name="csrf_token" value="<?= esc(CSRF_TOKEN) ?>">
        <button class="btn btn-secondary btn-line" type="submit">Seed Nov 2026 classes</button>
      </form>
      <form method="post" action="<?= esc(adminUrl('actions/class-seed-candyland.php')) ?>" style="display:inline">
        <input type="hidden" name="csrf_token" value="<?= esc(CSRF_TOKEN) ?>">
        <button class="btn btn-secondary btn-line" type="submit">Seed Candyland Dec 17</button>
      </form>
      <form method="post" action="<?= esc(adminUrl('actions/class-seed-snuggles.php')) ?>" style="display:inline">
        <input type="hidden" name="csrf_token" value="<?= esc(CSRF_TOKEN) ?>">
        <button class="btn btn-secondary btn-line" type="submit">Seed Snuggles &amp; Snowflakes Jan 29</button>
      </form>
      <form method="post" action="<?= esc(adminUrl('actions/class-seed-hockessin.php')) ?>" style="display:inline">
        <input type="hidden" name="csrf_token" value="<?= esc(CSRF_TOKEN) ?>">
        <button class="btn btn-secondary btn-line" type="submit">Seed Hockessin Jan 11</button>
      </form>
    </div>

    <?php if ($rows === []): ?>
      <p class="empty-state">No classes yet. Seed November or create one.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Class</th>
              <th>When</th>
              <th>Seats</th>
              <th>Status</th>
              <th>Bookings</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $r):
              $starts = new DateTimeImmutable($r['starts_at'], _bakeryTz());
            ?>
              <tr>
                <td>
                  <strong><?= esc($r['title']) ?></strong><br>
                  <span class="muted"><?= esc($r['venue']) ?></span>
                </td>
                <td><?= esc($starts->format('D M j, Y · g:i A')) ?></td>
                <td><?= (int) $r['seats_sold'] ?> / <?= (int) $r['capacity'] ?></td>
                <td><?= adminStatusBadge($r['status']) ?></td>
                <td><?= (int) $r['paid_bookings'] ?> paid</td>
                <td style="white-space:nowrap">
                  <a class="btn btn-ghost" href="<?= esc(adminUrl('class-edit.php?id=' . $r['id'])) ?>">Edit</a>
                  <a class="btn btn-ghost" href="<?= esc(adminUrl('class-bookings.php?id=' . $r['id'])) ?>">Bookings</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</body>
</html>
