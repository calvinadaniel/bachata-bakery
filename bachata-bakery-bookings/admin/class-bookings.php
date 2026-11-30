<?php
/**
 * admin/class-bookings.php — paid (and pending) bookings for one class.
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__) . '/api/helpers/db.php';
require_once dirname(__DIR__) . '/api/helpers/class_catalog.php';
require_once __DIR__ . '/chrome.php';

$pdo = db();
$id = isset($_GET['id']) && ctype_digit((string) $_GET['id']) ? (int) $_GET['id'] : 0;
$row = $id > 0 ? getClassRow($pdo, $id) : null;
if ($row === null) {
    header('Location: ' . adminUrl('classes.php'));
    exit;
}

$stmt = $pdo->prepare(
    "SELECT booking_ref, customer_name, customer_email, customer_phone, seats_total,
            summary, amount_cents, payment_status, square_payment_id, created_at
       FROM class_bookings WHERE class_id = ? ORDER BY created_at DESC"
);
$stmt->execute([$id]);
$bookings = $stmt->fetchAll();

function money(int $cents): string
{
    return '$' . number_format($cents / 100, 2);
}

adminHead('Bookings');
?>
<body>
<?php adminTopbar('classes'); ?>

  <div class="main">
    <p class="page-eyebrow">
      <a href="<?= esc(adminUrl('classes.php')) ?>">← Classes</a>
      ·
      <a href="<?= esc(adminUrl('class-edit.php?id=' . $id)) ?>">Edit class</a>
    </p>
    <h1 class="page-title"><?= esc($row['title']) ?></h1>
    <p class="page-lede">
      <?= (int) $row['seats_sold'] ?> / <?= (int) $row['capacity'] ?> seats reserved
      · <?= adminStatusBadge($row['status']) ?>
    </p>

    <?php if ($bookings === []): ?>
      <p class="empty-state">No bookings yet.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Ref</th>
              <th>Customer</th>
              <th>Tickets</th>
              <th>Total</th>
              <th>Status</th>
              <th>When</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($bookings as $b): ?>
              <tr>
                <td><?= esc($b['booking_ref']) ?></td>
                <td>
                  <?= esc($b['customer_name']) ?><br>
                  <span class="muted"><?= esc($b['customer_email']) ?></span>
                  <?php if ($b['customer_phone']): ?><br><span class="muted"><?= esc($b['customer_phone']) ?></span><?php endif; ?>
                </td>
                <td><?= esc($b['summary']) ?> (<?= (int) $b['seats_total'] ?>)</td>
                <td><?= money((int) $b['amount_cents']) ?></td>
                <td><?= adminStatusBadge($b['payment_status']) ?></td>
                <td class="muted"><?= esc($b['created_at']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</body>
</html>
