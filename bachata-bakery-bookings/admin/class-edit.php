<?php
/**
 * admin/class-edit.php — create / edit a cookie class, tiers, and add-ons.
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__) . '/api/helpers/db.php';
require_once dirname(__DIR__) . '/api/helpers/time_gate.php';
require_once dirname(__DIR__) . '/api/helpers/class_catalog.php';
require_once __DIR__ . '/chrome.php';

$pdo = db();
$id = isset($_GET['id']) && ctype_digit((string) $_GET['id']) ? (int) $_GET['id'] : 0;

$class = [
    'slug' => '', 'title' => '', 'subtitle' => '', 'venue' => 'Social at Main, Smyrna, DE',
    'starts_at' => '', 'ends_at' => '', 'age_policy' => '', 'capacity' => 12,
    'status' => 'draft', 'description' => '',
];
$tiers = [['code' => 'adult', 'label' => 'Adult', 'price_cents' => 6000]];
$addons = [
    ['code' => 'diy-kit', 'label' => 'DIY cookie kit', 'price_cents' => 2000, 'max_qty' => 5],
    ['code' => 'cutters', 'label' => 'Cookie cutters', 'price_cents' => 500, 'max_qty' => 10],
];

if ($id > 0) {
    $row = getClassRow($pdo, $id);
    if ($row === null) {
        header('Location: ' . adminUrl('classes.php?msg=error'));
        exit;
    }
    $class = $row;
    $starts = new DateTimeImmutable($row['starts_at'], _bakeryTz());
    $ends = new DateTimeImmutable($row['ends_at'], _bakeryTz());
    $class['starts_local'] = $starts->format('Y-m-d\TH:i');
    $class['ends_local'] = $ends->format('Y-m-d\TH:i');
    $tiers = fetchClassTiers($pdo, $id);
    $addons = fetchClassAddons($pdo, $id);
    if ($tiers === []) {
        $tiers = [['code' => 'adult', 'label' => 'Adult', 'price_cents' => 6000]];
    }
} else {
    $class['starts_local'] = '';
    $class['ends_local'] = '';
}

function moneyInput(int $cents): string
{
    return number_format($cents / 100, 2, '.', '');
}

adminHead($id ? 'Edit class' : 'New class');
?>
<body>
<?php adminTopbar('classes'); ?>

  <div class="main" style="max-width:720px">
    <p class="page-eyebrow"><a href="<?= esc(adminUrl('classes.php')) ?>">← Classes</a></p>
    <h1 class="page-title"><?= $id ? 'Edit class' : 'New class' ?></h1>

    <form class="form-stack" method="post" action="<?= esc(adminUrl('actions/class-save.php')) ?>">
      <input type="hidden" name="csrf_token" value="<?= esc(CSRF_TOKEN) ?>">
      <input type="hidden" name="id" value="<?= $id ?>">

      <label for="title">Title</label>
      <input id="title" name="title" required maxlength="160" value="<?= esc($class['title']) ?>">

      <label for="slug">Slug (URL key)</label>
      <input id="slug" name="slug" required maxlength="80" pattern="[a-z0-9\-]+" value="<?= esc($class['slug']) ?>" placeholder="warm-fuzzy-nov-6">

      <label for="subtitle">Subtitle</label>
      <input id="subtitle" name="subtitle" maxlength="255" value="<?= esc((string) $class['subtitle']) ?>">

      <label for="venue">Venue</label>
      <?php
        $venues = [
            'Social at Main, Smyrna, DE' => 'Social at Main, Smyrna, DE — Decorate & Sip',
            'Hockessin Recreation Center, Hockessin, DE' => 'Hockessin Recreation Center — Cookie Decorating Class',
        ];
        $venueValue = (string) $class['venue'];
        if ($venueValue !== '' && !isset($venues[$venueValue])) {
            $venues = [$venueValue => $venueValue] + $venues;
        }
      ?>
      <select id="venue" name="venue" required>
        <?php foreach ($venues as $value => $label): ?>
          <option value="<?= esc($value) ?>" <?= $venueValue === $value ? 'selected' : '' ?>><?= esc($label) ?></option>
        <?php endforeach; ?>
      </select>
      <p class="muted">Hockessin classes are Cookie Decorating Class. Social at Main classes are Decorate &amp; Sip.</p>

      <div class="form-row">
        <div>
          <label for="starts_at">Starts</label>
          <input id="starts_at" type="datetime-local" name="starts_at" required value="<?= esc($class['starts_local']) ?>">
        </div>
        <div>
          <label for="ends_at">Ends</label>
          <input id="ends_at" type="datetime-local" name="ends_at" required value="<?= esc($class['ends_local']) ?>">
        </div>
      </div>

      <div class="form-row">
        <div>
          <label for="capacity">Capacity (seats)</label>
          <input id="capacity" type="number" name="capacity" min="1" max="200" required value="<?= (int) $class['capacity'] ?>">
        </div>
        <div>
          <label for="status">Status</label>
          <select id="status" name="status">
            <?php foreach (['draft','open','closed','sold_out'] as $st): ?>
              <option value="<?= $st ?>" <?= $class['status'] === $st ? 'selected' : '' ?>><?= $st ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <label for="age_policy">Age policy</label>
      <input id="age_policy" name="age_policy" maxlength="120" value="<?= esc((string) $class['age_policy']) ?>" placeholder="21+ or All ages">

      <label for="description">Description</label>
      <textarea id="description" name="description"><?= esc((string) $class['description']) ?></textarea>

      <div class="form-card">
        <h2>Price tiers</h2>
        <p class="muted">At least one tier. Prices in dollars.</p>
        <?php for ($i = 0; $i < 3; $i++):
          $t = $tiers[$i] ?? ['code' => '', 'label' => '', 'price_cents' => 0];
        ?>
          <div class="tier-row">
            <input name="tier_code[]" placeholder="code" value="<?= esc($t['code'] ?? '') ?>">
            <input name="tier_label[]" placeholder="label" value="<?= esc($t['label'] ?? '') ?>">
            <input name="tier_price[]" type="number" step="0.01" min="0" placeholder="60.00" value="<?= ($t['price_cents'] ?? 0) > 0 ? esc(moneyInput((int) $t['price_cents'])) : '' ?>">
            <span class="muted" style="align-self:center">USD</span>
          </div>
        <?php endfor; ?>
      </div>

      <div class="form-card">
        <h2>Add-ons</h2>
        <p class="muted">Optional. Leave blank to skip a row.</p>
        <?php for ($i = 0; $i < 4; $i++):
          $a = $addons[$i] ?? ['code' => '', 'label' => '', 'price_cents' => 0, 'max_qty' => 10];
        ?>
          <div class="addon-row">
            <input name="addon_code[]" placeholder="code" value="<?= esc($a['code'] ?? '') ?>">
            <input name="addon_label[]" placeholder="label" value="<?= esc($a['label'] ?? '') ?>">
            <input name="addon_price[]" type="number" step="0.01" min="0" placeholder="20.00" value="<?= ($a['price_cents'] ?? 0) > 0 ? esc(moneyInput((int) $a['price_cents'])) : '' ?>">
            <input name="addon_max[]" type="number" min="1" max="50" placeholder="max" value="<?= (int) ($a['max_qty'] ?? 10) ?>">
          </div>
        <?php endfor; ?>
      </div>

      <button class="btn btn-primary" type="submit" style="margin-top:20px">Save class</button>
    </form>
  </div>
</body>
</html>
