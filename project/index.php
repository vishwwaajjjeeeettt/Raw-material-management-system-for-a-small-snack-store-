<?php
// ==========================================================
// index.php  - Dashboard
// A quick look at the shop: low stock, expiry, this month's buying and wastage.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo        = db();
$monthStart = date('Y-m-01');

// ---- Summary numbers ----
$totalMaterials = (int) $pdo->query('SELECT COUNT(*) FROM materials WHERE is_active = 1')->fetchColumn();

$stockValue = $pdo->query(
    'SELECT COALESCE(SUM(b.qty_remaining * COALESCE(b.unit_cost, 0)), 0)
     FROM stock_batches b JOIN materials m ON m.id = b.material_id
     WHERE m.is_active = 1'
)->fetchColumn();

$stmt = $pdo->prepare('SELECT COALESCE(SUM(total_cost), 0) FROM purchases WHERE purchase_date >= ?');
$stmt->execute([$monthStart]);
$boughtThisMonth = $stmt->fetchColumn();

$stmt = $pdo->prepare(
    "SELECT COALESCE(SUM(ABS(quantity_change) * COALESCE(unit_cost, 0)), 0)
     FROM stock_movements WHERE movement_type = 'wastage' AND movement_date >= ?"
);
$stmt->execute([$monthStart]);
$wastedThisMonth = $stmt->fetchColumn();

// ---- Low stock (worst first) ----
$lowItems = $pdo->query(
    'SELECT name, unit, current_stock, min_stock FROM materials
     WHERE is_active = 1 AND min_stock > 0 AND current_stock < min_stock
     ORDER BY (current_stock / min_stock) ASC, name ASC'
)->fetchAll();

// ---- Expiry (kept small: only what is expired or expiring in the next few days) ----
$expiring = $pdo->query(
    'SELECT b.expiry_date, b.qty_remaining, m.name, m.unit
     FROM stock_batches b JOIN materials m ON m.id = b.material_id
     WHERE m.is_active = 1 AND b.qty_remaining > 0 AND b.expiry_date IS NOT NULL
       AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ' . expiry_warn_days() . ' DAY)
     ORDER BY b.expiry_date'
)->fetchAll();

// ---- Recent purchases ----
$recent = $pdo->query(
    'SELECT p.id, p.purchase_date, p.total_cost, s.name AS supplier,
            (SELECT COUNT(*) FROM purchase_items pi WHERE pi.purchase_id = p.id) AS items
     FROM purchases p LEFT JOIN suppliers s ON s.id = p.supplier_id
     ORDER BY p.purchase_date DESC, p.id DESC LIMIT 5'
)->fetchAll();

// ---- When was stock last counted? ----
$last = $pdo->query("SELECT MAX(created_at) FROM audit_log WHERE action = 'stock_count'")->fetchColumn();
$countedToday = $last && date('Y-m-d', strtotime($last)) === date('Y-m-d');

$pageTitle  = 'Dashboard';
$activePage = 'dashboard';
require __DIR__ . '/includes/header.php';
?>

<?php
  $hour     = (int) date('G');
  $greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
  $first    = trim(explode(' ', (string) ($_SESSION['user_name'] ?? ''))[0]);
?>
<p class="greeting"><?= e($greeting . ($first !== '' ? ', ' . $first : '')) ?> <span>Here is how the shop looks today.</span></p>

<?php if ($totalMaterials > 0 && !$countedToday): ?>
  <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center py-2">
    <span><i class="bi bi-pencil-square"></i>
      <?= $last ? 'Stock has not been updated today.' : 'Stock has not been counted yet.' ?></span>
    <a class="btn btn-sm btn-warning" href="<?= e(url('stock_update.php')) ?>">Update today's stock</a>
  </div>
<?php endif; ?>

<!-- Quick actions -->
<div class="row g-3 mb-4">
  <?php
    $tiles = [
        ['stock_update.php',  'bi-pencil-square',      'Update stock',     'Count what is left',       'warning'],
        ['purchase_form.php', 'bi-cart-plus',          'Record purchase',  'Add a bill',               'success'],
        ['consumption.php',   'bi-trash',              'Wastage or usage', 'With a reason',            'danger'],
        ['production.php',    'bi-fire',               'Make a batch',     'Uses the recipe',          'primary'],
    ];
    foreach ($tiles as $n => [$file, $icon, $label, $hint, $color]):
  ?>
    <div class="col-6 col-lg-3">
      <a class="quick-tile" href="<?= e(url($file)) ?>" data-shortcut="<?= $n + 1 ?>" title="Shortcut: Alt + <?= $n + 1 ?>">
        <span class="qt-icon bg-<?= e($color) ?>-subtle text-<?= e($color) ?>-emphasis"><i class="bi <?= e($icon) ?>"></i></span>
        <span><?= e($label) ?><small><?= e($hint) ?></small></span>
      </a>
    </div>
  <?php endforeach; ?>
</div>

<!-- Summary cards -->
<div class="row g-3 mb-4">
  <div class="col-6 col-lg-3">
    <div class="card shadow-sm h-100 stat-card"><div class="card-body">
      <div class="stat-icon bg-warning-subtle text-warning-emphasis"><i class="bi bi-box-seam"></i></div>
      <div class="text-muted small">Stock value now</div>
      <div class="fs-4 fw-semibold"><?= fmt_money($stockValue) ?></div>
      <div class="text-muted small"><?= $totalMaterials ?> active materials</div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card shadow-sm h-100 stat-card"><div class="card-body">
      <div class="stat-icon bg-danger-subtle text-danger-emphasis"><i class="bi bi-exclamation-triangle"></i></div>
      <div class="text-muted small">Running low</div>
      <div class="fs-4 fw-semibold <?= $lowItems ? 'text-danger' : '' ?>"><?= count($lowItems) ?></div>
      <div class="text-muted small">items below minimum</div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card shadow-sm h-100 stat-card"><div class="card-body">
      <div class="stat-icon bg-success-subtle text-success-emphasis"><i class="bi bi-cart-check"></i></div>
      <div class="text-muted small">Bought this month</div>
      <div class="fs-4 fw-semibold"><?= fmt_money($boughtThisMonth) ?></div>
      <div class="text-muted small">purchase spending only</div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card shadow-sm h-100 stat-card"><div class="card-body">
      <div class="stat-icon bg-secondary-subtle text-secondary-emphasis"><i class="bi bi-trash"></i></div>
      <div class="text-muted small">Wasted this month</div>
      <div class="fs-4 fw-semibold <?= (float) $wastedThisMonth > 0 ? 'text-danger' : '' ?>"><?= fmt_money($wastedThisMonth) ?></div>
      <div class="text-muted small">estimated cost</div>
    </div></div>
  </div>
</div>

<!-- Expiry: one small line -->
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
  <div class="alert alert-danger py-2 px-3 small mb-4">
    <i class="bi bi-calendar-x"></i> Check expiry: <?= implode(', ', $parts) ?><?= $more > 0 ? ' and ' . $more . ' more' : '' ?>.
    <a href="<?= e(url('inventory.php')) ?>" class="alert-link">Open inventory</a>
  </div>
<?php endif; ?>

<div class="row g-3">
  <!-- Low stock list -->
  <div class="col-lg-6">
    <div class="card shadow-sm h-100">
      <div class="card-body">
        <h2 class="h6 mb-3">Buy soon</h2>
        <?php if (!$lowItems): ?>
          <p class="text-muted mb-0">Nothing is running low. Set a minimum stock on a material to get alerts here.</p>
        <?php else: ?>
          <ul class="list-group list-group-flush">
            <?php foreach (array_slice($lowItems, 0, 8) as $m): ?>
              <li class="list-group-item d-flex justify-content-between px-0">
                <span class="fw-semibold"><?= e($m['name']) ?></span>
                <span>
                  <strong class="<?= (float) $m['current_stock'] <= 0 ? 'text-danger' : '' ?>">
                    <?= e(fmt_qty($m['current_stock'])) ?> <?= e($m['unit']) ?>
                  </strong>
                  <span class="text-muted small">/ min <?= e(fmt_qty($m['min_stock'])) ?></span>
                </span>
              </li>
            <?php endforeach; ?>
          </ul>
          <?php if (count($lowItems) > 8): ?>
            <div class="small text-muted mt-2">and <?= count($lowItems) - 8 ?> more in Inventory.</div>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Recent purchases -->
  <div class="col-lg-6">
    <div class="card shadow-sm h-100">
      <div class="card-body">
        <div class="d-flex justify-content-between mb-3">
          <h2 class="h6 mb-0">Recent purchases</h2>
          <a class="btn btn-sm btn-warning" href="<?= e(url('purchase_form.php')) ?>">
            <i class="bi bi-plus-lg"></i> Record purchase
          </a>
        </div>
        <?php if (!$recent): ?>
          <p class="text-muted mb-0">No purchases recorded yet.</p>
        <?php else: ?>
          <ul class="list-group list-group-flush">
            <?php foreach ($recent as $p): ?>
              <li class="list-group-item d-flex justify-content-between px-0">
                <span>
                  <?= e(date('d M', strtotime($p['purchase_date']))) ?>
                  <span class="text-muted small">
                    <?= e($p['supplier'] ?? 'No supplier') ?>, <?= (int) $p['items'] ?> item(s)
                  </span>
                </span>
                <strong><?= fmt_money($p['total_cost']) ?></strong>
              </li>
            <?php endforeach; ?>
          </ul>
          <a class="small" href="<?= e(url('purchases.php')) ?>">See all purchases</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
