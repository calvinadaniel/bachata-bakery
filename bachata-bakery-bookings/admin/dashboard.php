<?php
/**
 * admin/dashboard.php
 *
 * Owner dashboard: window selector, stats, pause switch, sell-out limits,
 * force-close toggle, order table.
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/window.php';
require_once __DIR__ . '/chrome.php';
require_once dirname(__DIR__) . '/api/helpers/db.php';
require_once dirname(__DIR__) . '/api/helpers/time_gate.php';
require_once dirname(__DIR__) . '/api/helpers/cap.php';
require_once dirname(__DIR__) . '/api/helpers/store.php';

$pdo = db();
$now = new DateTimeImmutable('now', _bakeryTz());

// ---------------------------------------------------------------
// Window being viewed (?window=YYYY-MM-DD, default: pickups now / orders now)
// ---------------------------------------------------------------
$windowId      = requestedWindowId($_GET['window'] ?? null);
$windowOptions = adminWindowOptions($pdo, $now);
if (!in_array($windowId, $windowOptions, true)) {
    $windowOptions[] = $windowId;
    rsort($windowOptions);
}
$store       = storeStatus($pdo, $now);
$pausedUntil = getSetting($pdo, 'paused_until');
$pauseMsg    = getSetting($pdo, 'pause_message');
$isPaused    = $store['closed_reason'] === 'vacation';

// ---------------------------------------------------------------
// Stats
// ---------------------------------------------------------------
$cap = getCapRow($pdo, $windowId);

$revStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(amount_cents),0) FROM orders WHERE window_id=? AND payment_status='paid'"
);
$revStmt->execute([$windowId]);
$revenueCents = (int) $revStmt->fetchColumn();

// ---------------------------------------------------------------
// Order list — with optional search
// ---------------------------------------------------------------
$search = trim($_GET['q'] ?? '');
$like   = '%' . $search . '%';

$orderStmt = $pdo->prepare(
    "SELECT order_ref, customer_name, customer_email, customer_phone,
            product_variant, quantity, amount_cents, pickup_date, pickup_location, pickup_time,
            payment_status, created_at
       FROM orders
      WHERE window_id = :win
        AND (:bare OR customer_name LIKE :q_name OR customer_email LIKE :q_email)
      ORDER BY created_at DESC"
);
$orderStmt->execute([':win' => $windowId, ':bare' => (int) ($search === ''), ':q_name' => $like, ':q_email' => $like]);
$orders = $orderStmt->fetchAll();

// ---------------------------------------------------------------
// Flash messages
// ---------------------------------------------------------------
$flashMap = [
    'force_close_updated' => ['Form status updated.', 'success'],
    'caps_updated'        => ['Sell-out limits updated.', 'success'],
    'paused'              => ['Orders paused. The order page now shows your message.', 'success'],
    'resumed'             => ['Pause cleared — the weekly schedule is back on.', 'success'],
    'pause_invalid'       => ['Pick a reopen date after today (within a year).', 'error'],
];
$flash    = $flashMap[$_GET['msg'] ?? ''] ?? null;

// ---------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------
function pct(int $used, int $max): int
{
    return $max > 0 ? min(100, (int) round($used / $max * 100)) : 0;
}
function money(int $cents): string
{
    return '$' . number_format($cents / 100, 2);
}
/** "Orders Oct 11–14 · pickup Oct 17–18" for a window id (its closing Wednesday). */
function windowLabel(string $windowId): string
{
    $wed = new DateTimeImmutable($windowId);
    return 'Orders ' . $wed->modify('-3 days')->format('M j') . '–' . $wed->format('j')
         . ' · pickup ' . $wed->modify('+3 days')->format('M j') . '–' . $wed->modify('+4 days')->format('j');
}
function pickupLabel(array $o): string
{
    $parts = array_filter([
        $o['pickup_date'] ? (new DateTimeImmutable($o['pickup_date']))->format('D M j') : null,
        $o['pickup_time'] ? date('g:i A', strtotime($o['pickup_time'])) : null,
    ]);
    return implode(' ', $parts) ?: '—';
}
adminHead('Preorders');
?>
<body>
<?php adminTopbar('preorders', ['export_window' => $windowId]); ?>

  <div class="main">
    <p class="page-eyebrow">Weekly preorders</p>
    <h1 class="page-title">Order desk</h1>
    <p class="page-lede">Caps, pause, and paid orders for each Sun–Wed window.</p>

    <?php if ($flash): ?>
      <p class="flash flash-<?= esc($flash[1]) ?>">
        <?= esc($flash[0]) ?>
      </p>
    <?php endif; ?>

    <div class="window-bar">
      <form method="GET" action="">
        <label for="window-select" class="card-title" style="margin:0 8px 0 0;display:inline">Week</label>
        <select id="window-select" class="window-select" name="window" onchange="this.form.submit()">
          <?php foreach ($windowOptions as $opt): ?>
            <option value="<?= esc($opt) ?>" <?= $opt === $windowId ? 'selected' : '' ?>><?= esc(windowLabel($opt)) ?></option>
          <?php endforeach; ?>
        </select>
        <noscript><button class="btn-search" type="submit">Show</button></noscript>
      </form>
      <p class="window-badge">
        Order page right now:
        <?php if ($store['open']): ?>
          <strong class="is-open">Open</strong> · <?= (int) $store['items_remaining'] ?> items left
        <?php else: ?>
          <strong class="is-closed">Closed</strong>
          (<?= esc(['vacation' => 'paused', 'time_gate' => 'outside Sun–Wed', 'force_closed' => 'force closed', 'sold_out' => 'sold out'][$store['closed_reason']] ?? $store['closed_reason']) ?>)
        <?php endif; ?>
      </p>
    </div>

    <!-- ── Stats ── -->
    <section class="section">
      <h2 class="section-title"><?= esc(windowLabel($windowId)) ?></h2>
      <div class="stats-grid">

        <?php
        $rollsPct  = pct((int)$cap['rolls_sold'],    (int)$cap['rolls_max']);
        $ordersPct = pct((int)$cap['orders_placed'], (int)$cap['orders_max']);
        $barRollsClass  = $rollsPct  >= 100 ? 'bar-fill--full' : ($rollsPct  >= 75 ? 'bar-fill--warn' : '');
        $barOrdersClass = $ordersPct >= 100 ? 'bar-fill--full' : ($ordersPct >= 75 ? 'bar-fill--warn' : '');
        ?>

        <div class="stat-card">
          <p class="stat-label">Items sold</p>
          <p class="stat-value">
            <?= (int)$cap['rolls_sold'] ?>
            <small>/ <?= (int)$cap['rolls_max'] ?></small>
          </p>
          <div class="bar-track">
            <div class="bar-fill <?= $barRollsClass ?>"
                 style="width:<?= $rollsPct ?>%"></div>
          </div>
        </div>

        <div class="stat-card">
          <p class="stat-label">Orders placed</p>
          <p class="stat-value">
            <?= (int)$cap['orders_placed'] ?>
            <small>/ <?= (int)$cap['orders_max'] ?></small>
          </p>
          <div class="bar-track">
            <div class="bar-fill <?= $barOrdersClass ?>"
                 style="width:<?= $ordersPct ?>%"></div>
          </div>
        </div>

        <div class="stat-card">
          <p class="stat-label">Revenue (paid)</p>
          <p class="stat-value"><?= money($revenueCents) ?></p>
          <div class="bar-track">
            <div class="bar-fill bar-fill--gold" style="width:100%"></div>
          </div>
        </div>

      </div>
    </section>

    <!-- ── Controls ── -->
    <section class="section">
      <h2 class="section-title">Controls</h2>
      <div class="controls-row">

        <!-- Vacation / pause (all weeks) -->
        <div class="card pause-card">
          <p class="card-title">Pause orders (vacation)</p>
          <?php if ($isPaused): ?>
            <p class="pause-active">
              <strong class="is-closed">Paused</strong> until
              <?= esc((new DateTimeImmutable($pausedUntil))->format('l, M j')) ?>.
              <?= $pauseMsg ? '<br>Message: “' . esc($pauseMsg) . '”' : '' ?>
            </p>
            <form method="POST" action="<?= esc(adminUrl('actions/pause.php')) ?>">
              <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">
              <input type="hidden" name="window_id" value="<?= esc($windowId) ?>">
              <input type="hidden" name="action" value="resume">
              <button type="submit" class="btn-force btn-force--closed">&#9654; Resume now</button>
            </form>
          <?php else: ?>
            <form method="POST" action="<?= esc(adminUrl('actions/pause.php')) ?>">
              <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">
              <input type="hidden" name="window_id" value="<?= esc($windowId) ?>">
              <input type="hidden" name="action" value="pause">
              <div class="cap-fields">
                <div class="field-group">
                  <label for="paused-until">Closed until</label>
                  <input class="num-input" type="date" id="paused-until" name="paused_until" required
                         min="<?= esc($now->modify('+1 day')->format('Y-m-d')) ?>"
                         max="<?= esc($now->modify('+1 year')->format('Y-m-d')) ?>">
                </div>
              </div>
              <div class="field-group" style="margin-top:12px;">
                <label for="pause-message">Message for customers (optional)</label>
                <textarea class="num-input" id="pause-message" name="pause_message" maxlength="280"
                          placeholder="We’re on vacation! Orders reopen Sunday, Nov 1."></textarea>
              </div>
              <button type="submit" class="btn-save" style="margin-top:12px;">Pause orders</button>
            </form>
          <?php endif; ?>
        </div>

        <!-- Force-close toggle -->
        <div class="card force-close-card">
          <p class="card-title">This week’s form</p>
          <form method="POST" action="<?= esc(adminUrl('actions/force-close.php')) ?>">
            <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">
            <input type="hidden" name="window_id" value="<?= esc($windowId) ?>">
            <?php if ((int)$cap['force_closed'] === 1): ?>
              <button type="submit" class="btn-force btn-force--closed">
                &#9654; Re-open form
              </button>
              <p class="force-status">Status: <strong class="is-closed">Force closed</strong></p>
            <?php else: ?>
              <button type="submit" class="btn-force btn-force--open">
                &#9632; Force close form
              </button>
              <p class="force-status">Status: <strong class="is-open">Open / auto</strong></p>
            <?php endif; ?>
          </form>
        </div>

        <!-- Cap override -->
        <div class="card cap-override-card">
          <p class="card-title">Weekly sell-out limits</p>
          <form method="POST" action="<?= esc(adminUrl('actions/cap-override.php')) ?>">
            <input type="hidden" name="csrf_token" value="<?= CSRF_TOKEN ?>">
            <input type="hidden" name="window_id" value="<?= esc($windowId) ?>">
            <div class="cap-fields">
              <div class="field-group">
                <label for="rolls-max">Max items</label>
                <input class="num-input" type="number" id="rolls-max" name="rolls_max"
                       min="1" max="500"
                       value="<?= (int)$cap['rolls_max'] ?>">
              </div>
              <div class="field-group">
                <label for="orders-max">Max orders</label>
                <input class="num-input" type="number" id="orders-max" name="orders_max"
                       min="1" max="200"
                       value="<?= (int)$cap['orders_max'] ?>">
              </div>
              <button type="submit" class="btn-save">Save limits</button>
            </div>
          </form>
        </div>

      </div>
    </section>

    <!-- ── Orders table ── -->
    <section class="section">
      <div class="orders-header">
        <h2 class="section-title" style="margin:0;">
          Orders
          <small class="muted">
            (<?= count($orders) ?> <?= $search !== '' ? 'results' : 'total' ?>)
          </small>
        </h2>
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
          <form class="search-form" method="GET" action="">
            <input type="hidden" name="window" value="<?= esc($windowId) ?>">
            <input class="search-input" type="search" name="q"
                   placeholder="Search name or email&hellip;"
                   value="<?= esc($search) ?>">
            <button class="btn-search" type="submit">Search</button>
            <?php if ($search !== ''): ?>
              <a class="btn btn-ghost" href="<?= esc(adminUrl('dashboard.php') . '?window=' . $windowId) ?>">
                Clear
              </a>
            <?php endif; ?>
          </form>
          <a class="btn btn-secondary btn-export" href="<?= esc(adminUrl('actions/export-csv.php') . '?window=' . $windowId) ?>">
            ↓ Export CSV
          </a>
        </div>
      </div>

      <div class="table-wrap">
        <table id="orders-table">
          <thead>
            <tr>
              <th data-col="0">Ref</th>
              <th data-col="1">Name</th>
              <th data-col="2">Email</th>
              <th data-col="3">Phone</th>
              <th data-col="4">Items</th>
              <th data-col="5">Qty</th>
              <th data-col="6">Total</th>
              <th data-col="7">Pickup</th>
              <th data-col="8">Status</th>
              <th data-col="9">Ordered at</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($orders)): ?>
              <tr>
                <td colspan="10" class="empty-state no-orders">
                  <?= $search !== '' ? 'No orders match your search.' : 'No orders for this window yet.' ?>
                </td>
              </tr>
            <?php else: ?>
              <?php foreach ($orders as $o): ?>
                <tr>
                  <td><code style="font-size:12px;"><?= esc($o['order_ref']) ?></code></td>
                  <td><?= esc($o['customer_name']) ?></td>
                  <td>
                    <a href="mailto:<?= esc($o['customer_email']) ?>">
                      <?= esc($o['customer_email']) ?>
                    </a>
                  </td>
                  <td><?= esc($o['customer_phone'] ?? '—') ?></td>
                  <td class="wrap"><?= esc($o['product_variant'] ?? '—') ?></td>
                  <td style="text-align:center;font-weight:600;"><?= (int)$o['quantity'] ?></td>
                  <td style="font-weight:600;"><?= money((int)$o['amount_cents']) ?></td>
                  <td class="wrap">
                    <?= esc(pickupLabel($o)) ?>
                    <?php if ($o['pickup_location']): ?>
                      <br><small class="muted"><?= esc($o['pickup_location']) ?></small>
                    <?php endif; ?>
                  </td>
                  <td><?= adminStatusBadge($o['payment_status']) ?></td>
                  <td class="muted"><?= esc($o['created_at']) ?></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>

  </div><!-- /main -->

  <script>
    // ── Vanilla JS client-side table sort ──
    (function () {
      'use strict';

      const table   = document.getElementById('orders-table');
      const headers = table.querySelectorAll('thead th');
      let lastCol   = -1;
      let ascending = true;

      headers.forEach(th => {
        th.addEventListener('click', () => {
          const col = parseInt(th.dataset.col, 10);
          ascending = (col === lastCol) ? !ascending : true;
          lastCol   = col;

          headers.forEach(h => h.classList.remove('sorted-asc', 'sorted-desc'));
          th.classList.add(ascending ? 'sorted-asc' : 'sorted-desc');

          const tbody = table.querySelector('tbody');
          const rows  = Array.from(tbody.querySelectorAll('tr'));

          // Skip the "no orders" row
          if (rows.length === 1 && rows[0].querySelector('td[colspan]')) return;

          rows.sort((a, b) => {
            const aText = (a.cells[col]?.textContent ?? '').trim();
            const bText = (b.cells[col]?.textContent ?? '').trim();
            const aNum  = parseFloat(aText.replace(/[^0-9.-]/g, ''));
            const bNum  = parseFloat(bText.replace(/[^0-9.-]/g, ''));
            const cmp   = !isNaN(aNum) && !isNaN(bNum)
              ? aNum - bNum
              : aText.localeCompare(bText);
            return ascending ? cmp : -cmp;
          });

          rows.forEach(r => tbody.appendChild(r));
        });
      });
    }());
  </script>

</body>
</html>
