<?php
// ==========================================================
// consumption.php
// 1) Record wastage (spoiled / thrown away), usage, or a correction with a reason.
// 2) See the stock history (every movement) with filters.
//
// The daily "Update today's stock" page is still the quickest way to record
// normal usage. This page is for things that need a reason.
// Stock going out is taken from the oldest batch first (done in record_movement()).
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo = db();

// What the owner can record here: type => [label, sign, reason required?]
const ENTRY_TYPES = [
    'wastage'     => ['Wastage (spoiled, expired, thrown away)', -1, true],
    'consumption' => ['Used in the kitchen',                    -1, false],
    'reduction'   => ['Correction: reduce stock',               -1, true],
    'addition'    => ['Correction: increase stock',             +1, true],
];

const MOVEMENT_LABELS = [
    'opening'     => ['Opening stock', 'secondary'],
    'purchase'    => ['Purchase',      'success'],
    'addition'    => ['Increase',      'info'],
    'consumption' => ['Used',          'primary'],
    'wastage'     => ['Wastage',       'danger'],
    'reduction'   => ['Reduced',       'warning'],
    'production'  => ['Recipe use',    'primary'],
];

$materials = $pdo->query(
    'SELECT id, name, unit, current_stock FROM materials WHERE is_active = 1 ORDER BY name'
)->fetchAll();
$byId = [];
foreach ($materials as $m) {
    $byId[(int) $m['id']] = $m;
}

$form = ['material_id' => '', 'type' => 'wastage', 'quantity' => '', 'reason' => ''];
$errors = [];

// ---------------- Save an entry ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $form['material_id'] = trim($_POST['material_id'] ?? '');
    $form['type']        = $_POST['type'] ?? '';
    $form['quantity']    = trim($_POST['quantity'] ?? '');
    $form['reason']      = trim($_POST['reason'] ?? '');

    $mid = (int) $form['material_id'];

    if (!isset($byId[$mid])) {
        $errors[] = 'Please choose a material.';
    }
    if (!isset(ENTRY_TYPES[$form['type']])) {
        $errors[] = 'Please choose what happened.';
    }
    if (!is_decimal($form['quantity'], 3) || (float) $form['quantity'] <= 0) {
        $errors[] = 'Quantity must be more than 0, for example 2 or 1.5.';
    }
    if (mb_strlen($form['reason']) > 200) {
        $errors[] = 'The reason can be up to 200 characters.';
    }
    if (isset(ENTRY_TYPES[$form['type']]) && ENTRY_TYPES[$form['type']][2] && $form['reason'] === '') {
        $errors[] = 'Please write a short reason, for example "expired" or "counting mistake".';
    }

    if (!$errors) {
        [$label, $sign] = ENTRY_TYPES[$form['type']];
        $qtyChange = ($sign < 0 ? '-' : '') . $form['quantity'];
        $name = $byId[$mid]['name'];
        $unit = $byId[$mid]['unit'];

        try {
            $pdo->beginTransaction();
            record_movement(
                $pdo, $mid, $form['type'], $qtyChange, null,
                $form['reason'] !== '' ? $form['reason'] : null,
                'manual_entry'
            );
            audit('stock_' . $form['type'], $name . ': ' . $qtyChange . ' ' . $unit
                . ($form['reason'] !== '' ? ' (' . $form['reason'] . ')' : ''));
            $pdo->commit();

            flash_set('success', 'Saved: ' . $name . ', ' . fmt_qty($form['quantity']) . ' ' . $unit . ' ('
                . strtolower(MOVEMENT_LABELS[$form['type']][0]) . ').');
            redirect('consumption.php');

        } catch (RuntimeException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // These messages are written for the owner (for example "Not enough stock")
            $errors[] = $ex->getMessage();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('consumption: ' . $ex->getMessage());
            $errors[] = 'Could not save. Nothing was changed. Please try again.';
        }
    }
}

// ---------------- History filters (default: last 30 days) ----------------
$from = trim($_GET['from'] ?? date('Y-m-d', strtotime('-30 days')));
$to   = trim($_GET['to'] ?? date('Y-m-d'));
$fMat = (int) ($_GET['material_id'] ?? 0);
$fTyp = $_GET['type'] ?? '';

if (!valid_date($from)) { $from = date('Y-m-d', strtotime('-30 days')); }
if (!valid_date($to))   { $to   = date('Y-m-d'); }

$sql = 'SELECT sm.id, sm.movement_date, sm.movement_type, sm.quantity_change, sm.unit_cost, sm.reason,
               m.name, m.unit
        FROM stock_movements sm JOIN materials m ON m.id = sm.material_id
        WHERE DATE(sm.movement_date) BETWEEN ? AND ?';
$params = [$from, $to];

if ($fMat > 0) {
    $sql .= ' AND sm.material_id = ?';
    $params[] = $fMat;
}
if ($fTyp !== '' && isset(MOVEMENT_LABELS[$fTyp])) {
    $sql .= ' AND sm.movement_type = ?';
    $params[] = $fTyp;
}
$sql .= ' ORDER BY sm.movement_date DESC, sm.id DESC LIMIT 300';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

// Estimated value of wastage in this period (quantity x average cost of the batches it was taken from)
$wasteCents = 0;
foreach ($rows as $r) {
    if ($r['movement_type'] === 'wastage') {
        $wasteCents += (int) round(abs((float) $r['quantity_change']) * to_cents($r['unit_cost']));
    }
}

$allMaterials = $pdo->query('SELECT id, name FROM materials ORDER BY name')->fetchAll();

$pageTitle  = 'Consumption and wastage';
$activePage = 'consumption';
require __DIR__ . '/includes/header.php';
?>

<div class="alert alert-info">
  For normal daily usage, the quickest way is
  <a href="<?= e(url('stock_update.php')) ?>" class="alert-link">Update today's stock</a>.
  Use this page when something was <strong>wasted</strong> or when stock needs a <strong>correction with a reason</strong>.
</div>

<?php if ($errors): ?>
  <div class="alert alert-danger">
    <ul class="mb-0 ps-3">
      <?php foreach ($errors as $err): ?>
        <li><?= e($err) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<?php if (!$materials): ?>
  <div class="card shadow-sm mb-4"><div class="card-body">
    No materials yet. <a href="<?= e(url('material_form.php')) ?>">Add a material first</a>.
  </div></div>
<?php else: ?>

<div class="card shadow-sm mb-4">
  <div class="card-body">
    <h2 class="h6 mb-3">Record an entry</h2>
    <form method="post" autocomplete="off" id="entry-form">
      <?= csrf_field() ?>

      <!-- 1. Material -->
      <div class="mb-4">
        <label class="form-label fw-semibold" for="material_id">1. Which material?</label>
        <select class="form-select form-select-lg" id="material_id" name="material_id" required>
          <option value="">Choose material</option>
          <?php foreach ($materials as $m): ?>
            <option value="<?= (int) $m['id'] ?>"
                    data-unit="<?= e($m['unit']) ?>"
                    data-stock="<?= e(fmt_qty($m['current_stock'])) ?>"
                    <?= (string) $form['material_id'] === (string) $m['id'] ? 'selected' : '' ?>>
              <?= e($m['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <div class="form-text" id="stock-hint">&nbsp;</div>
      </div>

      <!-- 2. What happened: tap a button -->
      <div class="mb-4">
        <div class="form-label fw-semibold">2. What happened?</div>
        <div class="d-flex flex-wrap gap-2">
          <?php
            $typeButtons = [
                'wastage'     => ['Wasted',          'danger',  'bi-trash'],
                'consumption' => ['Used',            'primary', 'bi-arrow-down-circle'],
                'reduction'   => ['Reduce (correct)', 'warning', 'bi-dash-circle'],
                'addition'    => ['Increase (correct)', 'success', 'bi-plus-circle'],
            ];
            foreach ($typeButtons as $key => [$label, $color, $icon]):
          ?>
            <input type="radio" class="btn-check" name="type" id="type-<?= e($key) ?>" value="<?= e($key) ?>"
                   <?= $form['type'] === $key ? 'checked' : '' ?>>
            <label class="btn btn-outline-<?= e($color) ?>" for="type-<?= e($key) ?>">
              <i class="bi <?= e($icon) ?>"></i> <?= e($label) ?>
            </label>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- 3. Quantity: type it, or use - / + and quick buttons -->
      <div class="mb-4">
        <label class="form-label fw-semibold" for="quantity">3. How much?</label>
        <div class="input-group input-group-lg" style="max-width: 360px;">
          <button type="button" class="btn btn-outline-secondary" id="qty-minus" aria-label="Less">&minus;</button>
          <input type="number" class="form-control text-center" id="quantity" name="quantity"
                 min="0" step="0.001" inputmode="decimal" value="<?= e($form['quantity']) ?>" required>
          <button type="button" class="btn btn-outline-secondary" id="qty-plus" aria-label="More">+</button>
          <span class="input-group-text" id="qty-unit">unit</span>
        </div>
        <div class="d-flex flex-wrap gap-2 mt-2" id="qty-chips"></div>
      </div>

      <!-- 4. Reason: tap one, or type your own -->
      <div class="mb-3">
        <label class="form-label fw-semibold" for="reason">
          4. Why? <span class="text-muted small fw-normal" id="reason-note"></span>
        </label>
        <div class="d-flex flex-wrap gap-2 mb-2" id="reason-chips"></div>
        <input type="text" class="form-control" id="reason" name="reason" maxlength="200"
               placeholder="Or type your own reason" value="<?= e($form['reason']) ?>">
      </div>

      <button type="submit" class="btn btn-warning btn-lg"><i class="bi bi-check-lg"></i> Save entry</button>
    </form>
  </div>
</div>

<script>
(function () {
  var mat      = document.getElementById('material_id');
  var qty      = document.getElementById('quantity');
  var reason   = document.getElementById('reason');
  var note     = document.getElementById('reason-note');
  var qtyChips = document.getElementById('qty-chips');
  var rsnChips = document.getElementById('reason-chips');

  var needReason = { wastage: true, consumption: false, reduction: true, addition: true };
  var reasons = {
    wastage:     ['Expired', 'Spoiled', 'Dropped or spilled', 'Burnt while cooking', 'Customer returned'],
    consumption: ['Staff meal', 'Sample or tasting'],
    reduction:   ['Counting mistake', 'Lost or missing', 'Given away'],
    addition:    ['Counting mistake', 'Found extra stock']
  };
  // Quick amounts depend on the unit of the chosen material
  var quick = {
    kg:     [0.25, 0.5, 1, 2, 5],
    litre:  [0.25, 0.5, 1, 2, 5],
    gram:   [50, 100, 250, 500, 1000],
    ml:     [50, 100, 250, 500, 1000],
    packet: [1, 2, 5, 10],
    piece:  [1, 5, 10, 25, 50]
  };
  var stepFor = { kg: 0.25, litre: 0.25, gram: 50, ml: 50, packet: 1, piece: 1 };

  function currentType() {
    var r = document.querySelector('input[name="type"]:checked');
    return r ? r.value : 'wastage';
  }
  function currentUnit() {
    var opt = mat.selectedOptions[0];
    return opt && opt.dataset.unit ? opt.dataset.unit : '';
  }
  function clean(n) { return String(parseFloat(n.toFixed(3))); }
  function getQty() { var v = parseFloat(qty.value); return isNaN(v) ? 0 : v; }

  function drawQtyChips() {
    var unit = currentUnit();
    qtyChips.innerHTML = '';
    if (!unit) { return; }
    quick[unit].forEach(function (n) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn btn-sm btn-outline-secondary';
      b.textContent = '+' + clean(n);
      b.addEventListener('click', function () { qty.value = clean(getQty() + n); });
      qtyChips.appendChild(b);
    });
    var c = document.createElement('button');
    c.type = 'button';
    c.className = 'btn btn-sm btn-link text-decoration-none';
    c.textContent = 'Clear';
    c.addEventListener('click', function () { qty.value = ''; qty.focus(); });
    qtyChips.appendChild(c);
  }

  function drawReasonChips() {
    var type = currentType();
    rsnChips.innerHTML = '';
    reasons[type].forEach(function (text) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn btn-sm ' + (reason.value === text ? 'btn-dark' : 'btn-outline-dark');
      b.textContent = text;
      b.addEventListener('click', function () { reason.value = text; drawReasonChips(); });
      rsnChips.appendChild(b);
    });
    note.textContent = needReason[type] ? '(required)' : '(optional)';
    reason.required = !!needReason[type];
  }

  function refreshMaterial() {
    var opt = mat.selectedOptions[0];
    var unit = currentUnit();
    document.getElementById('qty-unit').textContent = unit || 'unit';
    document.getElementById('stock-hint').textContent =
      unit ? 'In stock now: ' + opt.dataset.stock + ' ' + unit : ' ';
    drawQtyChips();
  }

  document.getElementById('qty-plus').addEventListener('click', function () {
    qty.value = clean(getQty() + (stepFor[currentUnit()] || 1));
  });
  document.getElementById('qty-minus').addEventListener('click', function () {
    var v = getQty() - (stepFor[currentUnit()] || 1);
    qty.value = v > 0 ? clean(v) : '';
  });

  mat.addEventListener('change', refreshMaterial);
  document.querySelectorAll('input[name="type"]').forEach(function (r) {
    r.addEventListener('change', drawReasonChips);
  });
  reason.addEventListener('input', drawReasonChips);

  // Warn before saving more than what is in stock (the server also checks this)
  document.getElementById('entry-form').addEventListener('submit', function (ev) {
    var opt = mat.selectedOptions[0];
    var t = currentType();
    if (opt && opt.dataset.stock && (t !== 'addition') && getQty() > parseFloat(opt.dataset.stock)) {
      alert('You only have ' + opt.dataset.stock + ' ' + opt.dataset.unit + ' of ' +
            opt.textContent.trim() + ' in stock. Please lower the quantity.');
      ev.preventDefault();
    }
  });

  refreshMaterial();
  drawReasonChips();
})();
</script>

<?php endif; ?>

<!-- ===== Stock history ===== -->
<div class="card shadow-sm">
  <div class="card-body">
    <h2 class="h6 mb-3">Stock history</h2>

    <form method="get" class="d-flex flex-wrap gap-2 align-items-end mb-3">
      <div>
        <label class="form-label small mb-0" for="from">From</label>
        <input type="date" id="from" name="from" class="form-control" value="<?= e($from) ?>">
      </div>
      <div>
        <label class="form-label small mb-0" for="to">To</label>
        <input type="date" id="to" name="to" class="form-control" value="<?= e($to) ?>">
      </div>
      <div>
        <label class="form-label small mb-0" for="f_material">Material</label>
        <select id="f_material" name="material_id" class="form-select">
          <option value="0">All materials</option>
          <?php foreach ($allMaterials as $m): ?>
            <option value="<?= (int) $m['id'] ?>" <?= $fMat === (int) $m['id'] ? 'selected' : '' ?>><?= e($m['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="form-label small mb-0" for="f_type">Type</label>
        <select id="f_type" name="type" class="form-select">
          <option value="">All types</option>
          <?php foreach (MOVEMENT_LABELS as $key => $l): ?>
            <option value="<?= e($key) ?>" <?= $fTyp === $key ? 'selected' : '' ?>><?= e($l[0]) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <button class="btn btn-outline-secondary" type="submit">Filter</button>
    </form>

    <?php if (!$rows): ?>
      <p class="text-muted mb-0">No stock movements found for these filters.</p>
    <?php else: ?>
      <?php if ($wasteCents > 0): ?>
        <div class="mb-2 small text-muted">
          Estimated value of wastage in this list:
          <strong class="text-danger"><?= fmt_money(from_cents($wasteCents)) ?></strong>
        </div>
      <?php endif; ?>
      <?php
        $icons = [
            'opening' => 'bi-box-seam', 'purchase' => 'bi-cart-plus', 'addition' => 'bi-plus-circle',
            'consumption' => 'bi-arrow-down-circle', 'wastage' => 'bi-trash',
            'reduction' => 'bi-dash-circle', 'production' => 'bi-fire',
        ];
        // Group the rows by day (rows are already newest first)
        $days = [];
        foreach ($rows as $r) {
            $days[substr($r['movement_date'], 0, 10)][] = $r;
        }
        $todayStr     = date('Y-m-d');
        $yesterdayStr = date('Y-m-d', strtotime('-1 day'));
      ?>
      <?php foreach ($days as $day => $dayRows):
          $dayLabel = $day === $todayStr ? 'Today' : ($day === $yesterdayStr ? 'Yesterday' : date('D, d M Y', strtotime($day)));
      ?>
        <div class="d-flex justify-content-between align-items-baseline border-bottom pb-1 mt-4 mb-1">
          <h3 class="h6 mb-0"><?= e($dayLabel) ?></h3>
          <span class="small text-muted"><?= count($dayRows) ?> <?= count($dayRows) === 1 ? 'entry' : 'entries' ?></span>
        </div>
        <ul class="list-group list-group-flush">
          <?php foreach ($dayRows as $r):
              $qty = (float) $r['quantity_change'];
              [$typeLabel, $typeColor] = MOVEMENT_LABELS[$r['movement_type']] ?? [$r['movement_type'], 'secondary'];
              $icon = $icons[$r['movement_type']] ?? 'bi-circle';
          ?>
            <li class="list-group-item px-0 d-flex align-items-center gap-3">
              <span class="rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0
                           bg-<?= e($typeColor) ?>-subtle text-<?= e($typeColor) ?>-emphasis"
                    style="width: 42px; height: 42px;">
                <i class="bi <?= e($icon) ?> fs-5"></i>
              </span>
              <div class="flex-grow-1">
                <div class="fw-semibold"><?= e($r['name']) ?></div>
                <div class="small text-muted">
                  <?= e($typeLabel) ?><?= $r['reason'] ? ' &middot; ' . e($r['reason']) : '' ?>
                </div>
              </div>
              <div class="text-end">
                <div class="fw-semibold <?= $qty < 0 ? 'text-danger' : 'text-success' ?>">
                  <?= $qty > 0 ? '+' : '&minus;' ?><?= e(fmt_qty(abs($qty))) ?> <?= e($r['unit']) ?>
                </div>
                <div class="small text-muted"><?= e(date('h:i A', strtotime($r['movement_date']))) ?></div>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endforeach; ?>
      <?php if (count($rows) >= 300): ?>
        <p class="small text-muted mt-2 mb-0">Showing the latest 300 entries. Narrow the dates to see others.</p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
