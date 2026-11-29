<?php
// ==========================================================
// inventory.php
// List of raw materials with current stock and low-stock highlighting.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pageTitle  = 'Inventory';
$activePage = 'inventory';

$search       = trim($_GET['q'] ?? '');
$showInactive = isset($_GET['inactive']);

$pdo = db();

// ---- Summary numbers (active materials only) ----
$summary = $pdo->query(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(min_stock > 0 AND current_stock < min_stock), 0) AS low,
            COALESCE(SUM(current_stock * COALESCE(latest_price, 0)), 0) AS stock_value
     FROM materials
     WHERE is_active = 1"
)->fetch();

// ---- Value of stock still on the shelf, from batches (each batch has its own price) ----
$summary['stock_value'] = $pdo->query(
    'SELECT COALESCE(SUM(b.qty_remaining * COALESCE(b.unit_cost, 0)), 0)
     FROM stock_batches b JOIN materials m ON m.id = b.material_id
     WHERE m.is_active = 1'
)->fetchColumn();

// ---- Batches that are expired or expiring soon ----
$expiring = $pdo->query(
    'SELECT b.expiry_date, b.qty_remaining, m.name, m.unit
     FROM stock_batches b JOIN materials m ON m.id = b.material_id
     WHERE m.is_active = 1 AND b.qty_remaining > 0 AND b.expiry_date IS NOT NULL
       AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ' . expiry_warn_days() . ' DAY)
     ORDER BY b.expiry_date'
)->fetchAll();

// ---- The list ----
$sql    = 'SELECT materials.*,
                  (SELECT COALESCE(SUM(b.qty_remaining * COALESCE(b.unit_cost, 0)), 0)
                   FROM stock_batches b WHERE b.material_id = materials.id) AS batch_value
           FROM materials WHERE 1 = 1';
$params = [];

if (!$showInactive) {
    $sql .= ' AND is_active = 1';
}
if ($search !== '') {
    $sql .= ' AND (name LIKE ? OR category LIKE ?)';
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
}
$sql .= ' ORDER BY is_active DESC, name ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$materials = $stmt->fetchAll();

// ---- Which active materials are low? ----
$lowItems = [];
foreach ($materials as $m) {
    if ($m['is_active'] && (float) $m['min_stock'] > 0
        && (float) $m['current_stock'] < (float) $m['min_stock']) {
        $lowItems[] = $m;
    }
}

require __DIR__ . '/includes/header.php';
?>

<!-- Summary cards -->
<div class="row g-3 mb-4">
  <div class="col-md-4">
    <div class="card shadow-sm h-100"><div class="card-body">
      <div class="text-muted small">Active raw materials</div>
      <div class="fs-3 fw-semibold"><?= (int) $summary['total'] ?></div>
    </div></div>
  </div>
  <div class="col-md-4">
    <div class="card shadow-sm h-100"><div class="card-body">
      <div class="text-muted small">Running low</div>
      <div class="fs-3 fw-semibold <?= $summary['low'] > 0 ? 'text-danger' : '' ?>"><?= (int) $summary['low'] ?></div>
    </div></div>
  </div>
  <div class="col-md-4">
    <div class="card shadow-sm h-100"><div class="card-body">
      <div class="text-muted small">Estimated stock value</div>
      <div class="fs-3 fw-semibold"><?= fmt_money($summary['stock_value']) ?></div>
      <div class="text-muted small">Each batch at the price it was bought for</div>
    </div></div>
  </div>
</div>

<!-- Low-stock alert -->
<?php if ($lowItems): ?>
  <div class="alert alert-warning">
    <strong><i class="bi bi-exclamation-triangle"></i> Running low. Consider buying more:</strong>
    <ul class="mb-1 mt-2">
      <?php foreach ($lowItems as $m): ?>
        <li>
          <?= e($m['name']) ?>:
          <strong><?= e(fmt_qty($m['current_stock'])) ?> <?= e($m['unit']) ?></strong> left
          (minimum <?= e(fmt_qty($m['min_stock'])) ?>)
        </li>
      <?php endforeach; ?>
    </ul>
    <div class="small text-muted">No purchase is created automatically.</div>
  </div>
<?php endif; ?>

<!-- Expiry alert (kept to one small line on purpose; details are on each Batches page) -->
<?php if ($expiring): ?>
  <?php
    $shown = array_slice($expiring, 0, 3);
    $parts = [];
    foreach ($shown as $x) {
        $isExpired = $x['expiry_date'] < date('Y-m-d');
        $parts[] = e($x['name']) . ($isExpired ? ' (expired)' : ' (' . e(date('d M', strtotime($x['expiry_date']))) . ')');
    }
    $more = count($expiring) - count($shown);
  ?>
  <div class="alert alert-danger py-2 px-3 small mb-3">
    <i class="bi bi-calendar-x"></i> Check expiry: <?= implode(', ', $parts) ?><?= $more > 0 ? ' and ' . $more . ' more' : '' ?>.
  </div>
<?php endif; ?>

<!-- Search and actions -->
<div class="card shadow-sm">
  <div class="card-body">
    <div class="d-flex flex-wrap gap-2 justify-content-between mb-3">
      <form method="get" class="d-flex flex-wrap gap-2 align-items-center">
        <input type="text" name="q" value="<?= e($search) ?>" class="form-control"
               style="width: 240px" placeholder="Search name or category">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="inactive" id="inactive"
                 <?= $showInactive ? 'checked' : '' ?>>
          <label class="form-check-label" for="inactive">Show inactive</label>
        </div>
        <button class="btn btn-outline-secondary" type="submit">Search</button>
        <?php if ($search !== '' || $showInactive): ?>
          <a class="btn btn-link" href="<?= e(url('inventory.php')) ?>">Clear</a>
        <?php endif; ?>
      </form>
      <a class="btn btn-warning" href="<?= e(url('material_form.php')) ?>">
        <i class="bi bi-plus-lg"></i> Add material
      </a>
    </div>

    <?php if (!$materials): ?>
      <p class="text-muted mb-0">
        <?php if ($search !== '' || $showInactive): ?>
          No materials match your search.
        <?php else: ?>
          No materials yet. Click <strong>Add material</strong> and enter today's counted stock to begin.
        <?php endif; ?>
      </p>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead>
            <tr>
              <th>Material</th>
              <th>Category</th>
              <th class="text-end">In stock</th>
              <th class="text-end">Minimum</th>
              <th class="text-end">Latest price</th>
              <th class="text-end">Est. value</th>
              <th>Status</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($materials as $m):
              $stock = (float) $m['current_stock'];
              $min   = (float) $m['min_stock'];
              $isLow = $m['is_active'] && $min > 0 && $stock < $min;
              $rowClass = !$m['is_active'] ? 'table-secondary text-muted' : ($isLow ? 'table-warning' : '');
              $price = $m['latest_price'];
          ?>
            <tr class="<?= $rowClass ?>">
              <td class="fw-semibold"><?= e($m['name']) ?></td>
              <td><?= e($m['category']) ?></td>
              <td class="text-end"><?= e(fmt_qty($m['current_stock'])) ?> <?= e($m['unit']) ?></td>
              <td class="text-end"><?= e(fmt_qty($m['min_stock'])) ?> <?= e($m['unit']) ?></td>
              <td class="text-end">
                <?= $price !== null ? fmt_money($price) . ' / ' . e($m['unit']) : '-' ?>
              </td>
              <td class="text-end">
                <?= fmt_money($m['batch_value']) ?>
              </td>
              <td>
                <?php if (!$m['is_active']): ?>
                  <span class="badge text-bg-secondary">Inactive</span>
                <?php elseif ($isLow && $stock <= 0): ?>
                  <span class="badge text-bg-danger">Out of stock</span>
                <?php elseif ($isLow): ?>
                  <span class="badge text-bg-warning">Low: buy more</span>
                <?php else: ?>
                  <span class="badge text-bg-success">OK</span>
                <?php endif; ?>
              </td>
              <td class="text-end text-nowrap">
                <a class="btn btn-sm btn-outline-primary"
                   href="<?= e(url('material_form.php?id=' . (int) $m['id'])) ?>">Edit</a>
                <a class="btn btn-sm btn-outline-secondary"
                   href="<?= e(url('material_batches.php?id=' . (int) $m['id'])) ?>">Batches</a>

                <form method="post" action="<?= e(url('material_toggle.php')) ?>" class="d-inline"
                      onsubmit="return confirm('<?= $m['is_active']
                          ? 'Deactivate this material? It will be hidden from new entries, but its history is kept.'
                          : 'Activate this material again?' ?>');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="id" value="<?= (int) $m['id'] ?>">
                  <input type="hidden" name="action" value="<?= $m['is_active'] ? 'deactivate' : 'activate' ?>">
                  <button type="submit" class="btn btn-sm <?= $m['is_active'] ? 'btn-outline-danger' : 'btn-outline-success' ?>">
                    <?= $m['is_active'] ? 'Deactivate' : 'Activate' ?>
                  </button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
