<?php
// ==========================================================
// reports.php
// Simple reports for a chosen date range (default: this month):
// spending, wastage, usage, price changes and batches made.
// These are purchase and stock figures only. They are not profit or loss.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo = db();

// ---- Date range ----
$from = trim($_GET['from'] ?? date('Y-m-01'));
$to   = trim($_GET['to'] ?? date('Y-m-d'));
if (!valid_date($from)) { $from = date('Y-m-01'); }
if (!valid_date($to))   { $to   = date('Y-m-d'); }
if ($from > $to) { [$from, $to] = [$to, $from]; }

$range = [
    'This month'  => [date('Y-m-01'), date('Y-m-d')],
    'Last month'  => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))],
    'Last 7 days' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
    'Last 30 days' => [date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
];

/** Run a query with the date range as its two parameters. */
function rows(PDO $pdo, string $sql, string $from, string $to): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$from, $to]);
    return $stmt->fetchAll();
}

/** A thin bar showing this value as a share of the biggest value. */
function bar(float $value, float $max, string $color = 'warning'): string
{
    $pct = $max > 0 ? max(2, (int) round($value / $max * 100)) : 0;
    return '<div class="progress" style="height: 6px;"><div class="progress-bar bg-' . $color . '" style="width: '
         . $pct . '%"></div></div>';
}

// ---- Spending by material ----
$byMaterial = rows($pdo,
    'SELECT m.name, m.unit, SUM(pi.quantity) AS qty, SUM(pi.line_total) AS total, COUNT(*) AS buys
     FROM purchase_items pi
     JOIN purchases p ON p.id = pi.purchase_id
     JOIN materials m ON m.id = pi.material_id
     WHERE p.purchase_date BETWEEN ? AND ?
     GROUP BY m.id, m.name, m.unit ORDER BY total DESC', $from, $to);

// ---- Spending by supplier ----
$bySupplier = rows($pdo,
    'SELECT COALESCE(s.name, \'No supplier\') AS name, SUM(p.total_cost) AS total, COUNT(*) AS bills
     FROM purchases p LEFT JOIN suppliers s ON s.id = p.supplier_id
     WHERE p.purchase_date BETWEEN ? AND ?
     GROUP BY s.id, s.name ORDER BY total DESC', $from, $to);

$billCount = (int) array_sum(array_column($bySupplier, 'bills'));
$spent     = array_sum(array_map('floatval', array_column($bySupplier, 'total')));

// ---- Wastage by material ----
$waste = rows($pdo,
    "SELECT m.name, m.unit, SUM(ABS(sm.quantity_change)) AS qty,
            SUM(ABS(sm.quantity_change) * COALESCE(sm.unit_cost, 0)) AS value
     FROM stock_movements sm JOIN materials m ON m.id = sm.material_id
     WHERE sm.movement_type = 'wastage' AND DATE(sm.movement_date) BETWEEN ? AND ?
     GROUP BY m.id, m.name, m.unit ORDER BY value DESC", $from, $to);
$wasteValue = array_sum(array_map('floatval', array_column($waste, 'value')));

// ---- Usage (used in the kitchen + recipe batches) ----
$usage = rows($pdo,
    "SELECT m.name, m.unit, SUM(ABS(sm.quantity_change)) AS qty,
            SUM(ABS(sm.quantity_change) * COALESCE(sm.unit_cost, 0)) AS value
     FROM stock_movements sm JOIN materials m ON m.id = sm.material_id
     WHERE sm.movement_type IN ('consumption', 'production') AND DATE(sm.movement_date) BETWEEN ? AND ?
     GROUP BY m.id, m.name, m.unit ORDER BY value DESC", $from, $to);

// ---- Price changes: first, last, lowest and highest price paid in this range ----
$priceRows = rows($pdo,
    'SELECT m.name, m.unit, pi.unit_price, p.purchase_date
     FROM purchase_items pi
     JOIN purchases p ON p.id = pi.purchase_id
     JOIN materials m ON m.id = pi.material_id
     WHERE p.purchase_date BETWEEN ? AND ?
     ORDER BY m.name, p.purchase_date ASC, pi.id ASC', $from, $to);
$prices = [];
foreach ($priceRows as $r) {
    $n = $r['name'];
    $v = (float) $r['unit_price'];
    if (!isset($prices[$n])) {
        $prices[$n] = ['unit' => $r['unit'], 'first' => $v, 'last' => $v, 'min' => $v, 'max' => $v, 'buys' => 0];
    }
    $prices[$n]['last'] = $v;
    $prices[$n]['min']  = min($prices[$n]['min'], $v);
    $prices[$n]['max']  = max($prices[$n]['max'], $v);
    $prices[$n]['buys']++;
}
// Only materials that were bought more than once can show a change
$changed = array_filter($prices, static fn($p) => $p['buys'] > 1 && $p['max'] != $p['min']);
uasort($changed, static function ($a, $b) {
    $pa = $a['first'] > 0 ? abs($a['last'] - $a['first']) / $a['first'] : 0;
    $pb = $b['first'] > 0 ? abs($b['last'] - $b['first']) / $b['first'] : 0;
    return $pb <=> $pa;
});

// ---- Batches made ----
$made = rows($pdo,
    'SELECT p.name, COUNT(*) AS runs, SUM(pb.recipe_batches) AS batches,
            SUM(pb.recipe_batches * COALESCE(r.yield_units, 0)) AS expected,
            SUM(pb.units_produced) AS counted
     FROM production_batches pb
     JOIN products p ON p.id = pb.product_id
     LEFT JOIN recipes r ON r.product_id = p.id
     WHERE DATE(pb.batch_date) BETWEEN ? AND ?
     GROUP BY p.id, p.name ORDER BY batches DESC', $from, $to);

$maxMat   = $byMaterial ? (float) $byMaterial[0]['total'] : 0;
$maxSup   = $bySupplier ? (float) $bySupplier[0]['total'] : 0;
$maxWaste = $waste ? (float) $waste[0]['value'] : 0;

$pageTitle  = 'Reports';
$activePage = 'reports';
require __DIR__ . '/includes/header.php';
?>

<div class="card shadow-sm mb-4">
  <div class="card-body">
    <form method="get" class="d-flex flex-wrap gap-2 align-items-end">
      <div>
        <label class="form-label small mb-0" for="from">From</label>
        <input type="date" id="from" name="from" class="form-control" value="<?= e($from) ?>">
      </div>
      <div>
        <label class="form-label small mb-0" for="to">To</label>
        <input type="date" id="to" name="to" class="form-control" value="<?= e($to) ?>">
      </div>
      <button class="btn btn-warning" type="submit">Show</button>
      <div class="ms-md-3 d-flex flex-wrap gap-1">
        <?php foreach ($range as $label => [$f, $t]): ?>
          <a class="btn btn-sm <?= ($from === $f && $to === $t) ? 'btn-dark' : 'btn-outline-secondary' ?>"
             href="<?= e(url('reports.php?from=' . $f . '&to=' . $t)) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
      </div>
    </form>
  </div>
</div>

<!-- Summary -->
<div class="row g-3 mb-4">
  <div class="col-6 col-lg-3"><div class="card shadow-sm h-100"><div class="card-body">
    <div class="text-muted small">Bought</div>
    <div class="fs-4 fw-semibold"><?= fmt_money($spent) ?></div>
    <div class="text-muted small"><?= $billCount ?> bill(s)</div>
  </div></div></div>
  <div class="col-6 col-lg-3"><div class="card shadow-sm h-100"><div class="card-body">
    <div class="text-muted small">Wasted</div>
    <div class="fs-4 fw-semibold <?= $wasteValue > 0 ? 'text-danger' : '' ?>"><?= fmt_money($wasteValue) ?></div>
    <div class="text-muted small">
      <?= $spent > 0 ? e(number_format($wasteValue / $spent * 100, 1)) . '% of what was bought' : 'estimated cost' ?>
    </div>
  </div></div></div>
  <div class="col-6 col-lg-3"><div class="card shadow-sm h-100"><div class="card-body">
    <div class="text-muted small">Materials bought</div>
    <div class="fs-4 fw-semibold"><?= count($byMaterial) ?></div>
    <div class="text-muted small">different items</div>
  </div></div></div>
  <div class="col-6 col-lg-3"><div class="card shadow-sm h-100"><div class="card-body">
    <div class="text-muted small">Batches made</div>
    <div class="fs-4 fw-semibold"><?= e(fmt_qty(array_sum(array_map('floatval', array_column($made, 'batches'))))) ?></div>
    <div class="text-muted small">recorded on Make a batch</div>
  </div></div></div>
</div>

<div class="row g-3">

  <!-- Spending by material -->
  <div class="col-lg-6">
    <div class="card shadow-sm h-100"><div class="card-body">
      <h2 class="h6 mb-3">Where the money went (by material)</h2>
      <?php if (!$byMaterial): ?>
        <p class="text-muted mb-0">No purchases in this period.</p>
      <?php else: ?>
        <?php foreach ($byMaterial as $r):
            $avg = (float) $r['qty'] > 0 ? (float) $r['total'] / (float) $r['qty'] : 0; ?>
          <div class="mb-3">
            <div class="d-flex justify-content-between">
              <span class="fw-semibold"><?= e($r['name']) ?></span>
              <span class="fw-semibold"><?= fmt_money($r['total']) ?></span>
            </div>
            <?= bar((float) $r['total'], $maxMat) ?>
            <div class="small text-muted">
              <?= e(fmt_qty($r['qty'])) ?> <?= e($r['unit']) ?> in <?= (int) $r['buys'] ?> purchase(s),
              average <?= fmt_money($avg) ?> / <?= e($r['unit']) ?>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div></div>
  </div>

  <!-- Spending by supplier -->
  <div class="col-lg-6">
    <div class="card shadow-sm h-100"><div class="card-body">
      <h2 class="h6 mb-3">By supplier</h2>
      <?php if (!$bySupplier): ?>
        <p class="text-muted mb-0">No purchases in this period.</p>
      <?php else: ?>
        <?php foreach ($bySupplier as $r): ?>
          <div class="mb-3">
            <div class="d-flex justify-content-between">
              <span class="fw-semibold"><?= e($r['name']) ?></span>
              <span class="fw-semibold"><?= fmt_money($r['total']) ?></span>
            </div>
            <?= bar((float) $r['total'], $maxSup, 'primary') ?>
            <div class="small text-muted"><?= (int) $r['bills'] ?> bill(s)</div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div></div>
  </div>

  <!-- Wastage -->
  <div class="col-lg-6">
    <div class="card shadow-sm h-100"><div class="card-body">
      <h2 class="h6 mb-3">Wastage</h2>
      <?php if (!$waste): ?>
        <p class="text-muted mb-0">No wastage recorded in this period.</p>
      <?php else: ?>
        <?php foreach ($waste as $r): ?>
          <div class="mb-3">
            <div class="d-flex justify-content-between">
              <span class="fw-semibold"><?= e($r['name']) ?></span>
              <span class="fw-semibold text-danger"><?= fmt_money($r['value']) ?></span>
            </div>
            <?= bar((float) $r['value'], $maxWaste, 'danger') ?>
            <div class="small text-muted"><?= e(fmt_qty($r['qty'])) ?> <?= e($r['unit']) ?> thrown away</div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div></div>
  </div>

  <!-- Usage -->
  <div class="col-lg-6">
    <div class="card shadow-sm h-100"><div class="card-body">
      <h2 class="h6 mb-3">What was used</h2>
      <?php if (!$usage): ?>
        <p class="text-muted mb-0">No usage recorded in this period.</p>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-sm align-middle mb-0">
            <thead><tr><th>Material</th><th class="text-end">Used</th><th class="text-end">Est. cost</th></tr></thead>
            <tbody>
              <?php foreach ($usage as $r): ?>
                <tr>
                  <td><?= e($r['name']) ?></td>
                  <td class="text-end"><?= e(fmt_qty($r['qty'])) ?> <?= e($r['unit']) ?></td>
                  <td class="text-end"><?= fmt_money($r['value']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div></div>
  </div>

  <!-- Price changes -->
  <div class="col-lg-6">
    <div class="card shadow-sm h-100"><div class="card-body">
      <h2 class="h6 mb-3">Price changes</h2>
      <?php if (!$changed): ?>
        <p class="text-muted mb-0">No price changes. A material shows here when it was bought more than once at different prices.</p>
      <?php else: ?>
        <ul class="list-group list-group-flush">
          <?php foreach ($changed as $name => $p):
              $diff = $p['last'] - $p['first'];
              $pct  = $p['first'] > 0 ? $diff / $p['first'] * 100 : 0;
              $up   = $diff > 0;
          ?>
            <li class="list-group-item px-0 d-flex justify-content-between align-items-center">
              <div>
                <div class="fw-semibold"><?= e($name) ?></div>
                <div class="small text-muted">
                  <?= fmt_money($p['first']) ?> &rarr; <?= fmt_money($p['last']) ?> / <?= e($p['unit']) ?>
                  (low <?= fmt_money($p['min']) ?>, high <?= fmt_money($p['max']) ?>)
                </div>
              </div>
              <?php if ($diff == 0): ?>
                <span class="badge text-bg-secondary">Same</span>
              <?php else: ?>
                <span class="badge text-bg-<?= $up ? 'danger' : 'success' ?>">
                  <?= $up ? '&uarr;' : '&darr;' ?> <?= e(number_format(abs($pct), 1)) ?>%
                </span>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div></div>
  </div>

  <!-- Batches made -->
  <div class="col-lg-6">
    <div class="card shadow-sm h-100"><div class="card-body">
      <h2 class="h6 mb-3">Products made</h2>
      <?php if (!$made): ?>
        <p class="text-muted mb-0">No batches recorded in this period.</p>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-sm align-middle mb-0">
            <thead><tr><th>Product</th><th class="text-end">Batches</th><th class="text-end">Expected pieces</th><th class="text-end">Counted</th></tr></thead>
            <tbody>
              <?php foreach ($made as $r): ?>
                <tr>
                  <td><?= e($r['name']) ?></td>
                  <td class="text-end"><?= e(fmt_qty($r['batches'])) ?></td>
                  <td class="text-end"><?= e(fmt_qty($r['expected'])) ?></td>
                  <td class="text-end"><?= $r['counted'] !== null ? e(fmt_qty($r['counted'])) : '-' ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div></div>
  </div>

</div>

<p class="small text-muted mt-4">
  These reports show purchases and stock only. They do not include sales, so they are not profit or loss.
</p>

<?php require __DIR__ . '/includes/footer.php'; ?>
