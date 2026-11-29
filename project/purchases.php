<?php
// ==========================================================
// purchases.php
// Previous purchases, one row per item bought.
// Filter by material and date range.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo = db();

// ---- Filters (default: last 30 days) ----
$from = trim($_GET['from'] ?? date('Y-m-d', strtotime('-30 days')));
$to   = trim($_GET['to'] ?? date('Y-m-d'));
$mat  = (int) ($_GET['material_id'] ?? 0);
$sup  = (int) ($_GET['supplier_id'] ?? 0);

if (!valid_date($from)) { $from = date('Y-m-d', strtotime('-30 days')); }
if (!valid_date($to))   { $to   = date('Y-m-d'); }

$sql = 'SELECT p.id AS purchase_id, p.purchase_date, p.notes, p.total_cost, s.name AS supplier,
               m.name AS material, m.unit, pi.quantity, pi.unit_price, pi.line_total, b.expiry_date
        FROM purchase_items pi
        JOIN purchases p  ON p.id = pi.purchase_id
        JOIN materials m  ON m.id = pi.material_id
        LEFT JOIN suppliers s ON s.id = p.supplier_id
        LEFT JOIN stock_batches b ON b.purchase_item_id = pi.id
        WHERE p.purchase_date BETWEEN ? AND ?';
$params = [$from, $to];

if ($mat > 0) {
    $sql .= ' AND pi.material_id = ?';
    $params[] = $mat;
}
if ($sup > 0) {
    $sql .= ' AND p.supplier_id = ?';
    $params[] = $sup;
}
$sql .= ' ORDER BY p.purchase_date DESC, p.id DESC, pi.id ASC LIMIT 300';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$totalCents = 0;
foreach ($rows as $r) {
    $totalCents += to_cents($r['line_total']);
}

$materials = $pdo->query('SELECT id, name FROM materials ORDER BY name')->fetchAll();
$suppliers = $pdo->query('SELECT id, name FROM suppliers ORDER BY name')->fetchAll();

$pageTitle  = 'Purchases';
$activePage = 'purchases';
require __DIR__ . '/includes/header.php';
?>

<div class="card shadow-sm">
  <div class="card-body">
    <div class="d-flex flex-wrap gap-2 justify-content-between mb-3">
      <form method="get" class="d-flex flex-wrap gap-2 align-items-end">
        <div>
          <label class="form-label small mb-0" for="from">From</label>
          <input type="date" id="from" name="from" class="form-control" value="<?= e($from) ?>">
        </div>
        <div>
          <label class="form-label small mb-0" for="to">To</label>
          <input type="date" id="to" name="to" class="form-control" value="<?= e($to) ?>">
        </div>
        <div>
          <label class="form-label small mb-0" for="material_id">Material</label>
          <select id="material_id" name="material_id" class="form-select">
            <option value="0">All materials</option>
            <?php foreach ($materials as $m): ?>
              <option value="<?= (int) $m['id'] ?>" <?= $mat === (int) $m['id'] ? 'selected' : '' ?>><?= e($m['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label small mb-0" for="supplier_id">Supplier</label>
          <select id="supplier_id" name="supplier_id" class="form-select">
            <option value="0">All suppliers</option>
            <?php foreach ($suppliers as $s): ?>
              <option value="<?= (int) $s['id'] ?>" <?= $sup === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <button class="btn btn-outline-secondary" type="submit">Filter</button>
      </form>

      <div class="align-self-end">
        <a class="btn btn-warning" href="<?= e(url('purchase_form.php')) ?>">
          <i class="bi bi-plus-lg"></i> Record purchase
        </a>
      </div>
    </div>

    <?php if (!$rows): ?>
      <p class="text-muted mb-0">No purchases found for these filters.</p>
    <?php else: ?>
      <div class="mb-2 text-muted small">
        Total bought in this period: <strong><?= fmt_money(from_cents($totalCents)) ?></strong>
        (purchase spending only, not profit or loss)
      </div>
      <?php
        // One card per bill, with its items inside
        $bills = [];
        foreach ($rows as $r) {
            $bills[(int) $r['purchase_id']][] = $r;
        }
        $todayStr     = date('Y-m-d');
        $yesterdayStr = date('Y-m-d', strtotime('-1 day'));
        $soonStr      = date('Y-m-d', strtotime('+' . expiry_warn_days() . ' days'));
      ?>
      <?php foreach ($bills as $billId => $items):
          $first = $items[0];
          $d = $first['purchase_date'];
          $dateLabel = $d === $todayStr ? 'Today' : ($d === $yesterdayStr ? 'Yesterday' : date('D, d M Y', strtotime($d)));
      ?>
        <div class="border rounded mb-3">
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 bg-body-tertiary px-3 py-2 rounded-top">
            <div>
              <span class="fw-semibold"><?= e($dateLabel) ?></span>
              <span class="text-muted small ms-2">Bill #<?= (int) $billId ?></span>
              <div class="small text-muted">
                <i class="bi bi-truck"></i> <?= e($first['supplier'] ?? 'No supplier') ?>
                <?php if ($first['notes']): ?> &middot; <?= e($first['notes']) ?><?php endif; ?>
              </div>
            </div>
            <div class="fs-5 fw-semibold"><?= fmt_money($first['total_cost']) ?></div>
          </div>
          <ul class="list-group list-group-flush">
            <?php foreach ($items as $r):
                $expired = $r['expiry_date'] && $r['expiry_date'] < $todayStr;
                $soon    = $r['expiry_date'] && !$expired && $r['expiry_date'] <= $soonStr;
            ?>
              <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2 px-3">
                <div>
                  <div class="fw-semibold"><?= e($r['material']) ?></div>
                  <div class="small text-muted">
                    <?= e(fmt_qty($r['quantity'])) ?> <?= e($r['unit']) ?> &times; <?= fmt_money($r['unit_price']) ?>
                    <?php if ($r['expiry_date']): ?>
                      &middot;
                      <span class="<?= $expired ? 'text-danger fw-semibold' : ($soon ? 'text-warning-emphasis fw-semibold' : '') ?>">
                        <?= $expired ? 'Expired' : 'Expires' ?> <?= e(date('d M', strtotime($r['expiry_date']))) ?>
                      </span>
                    <?php endif; ?>
                  </div>
                </div>
                <div class="fw-semibold"><?= fmt_money($r['line_total']) ?></div>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endforeach; ?>
      <?php if (count($rows) >= 300): ?>
        <p class="small text-muted mt-2 mb-0">Showing the latest 300 items. Narrow the dates to see others.</p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
