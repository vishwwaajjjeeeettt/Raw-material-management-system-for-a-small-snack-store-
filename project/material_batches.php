<?php
// ==========================================================
// material_batches.php?id=5
// Shows the batches of one material: when each came in, its price,
// its expiry date, and how much is left. The top row is used first.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo = db();
$id  = (int) ($_GET['id'] ?? 0);

$stmt = $pdo->prepare('SELECT * FROM materials WHERE id = ?');
$stmt->execute([$id]);
$material = $stmt->fetch();
if (!$material) {
    flash_set('danger', 'That material was not found.');
    redirect('inventory.php');
}

$showAll = isset($_GET['all']);

$sql = 'SELECT b.*, pi.purchase_id
        FROM stock_batches b
        LEFT JOIN purchase_items pi ON pi.id = b.purchase_item_id
        WHERE b.material_id = ?';
if (!$showAll) {
    $sql .= ' AND b.qty_remaining > 0';
}
$sql .= ' ORDER BY b.received_date ASC, b.id ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute([$id]);
$batches = $stmt->fetchAll();

$today     = date('Y-m-d');
$warnUntil = date('Y-m-d', strtotime('+' . expiry_warn_days() . ' days'));

$pageTitle  = $material['name'] . ': batches';
$activePage = 'inventory';
require __DIR__ . '/includes/header.php';
?>

<div class="mb-3">
  <a href="<?= e(url('inventory.php')) ?>" class="btn btn-outline-secondary btn-sm">
    <i class="bi bi-arrow-left"></i> Back to inventory
  </a>
</div>

<div class="alert alert-info">
  Stock is used from the <strong>oldest batch first</strong>. In stock now:
  <strong><?= e(fmt_qty($material['current_stock'])) ?> <?= e($material['unit']) ?></strong>.
</div>

<div class="card shadow-sm">
  <div class="card-body">
    <div class="form-check mb-3">
      <a class="small" href="<?= e(url('material_batches.php?id=' . $id . ($showAll ? '' : '&all=1'))) ?>">
        <?= $showAll ? 'Hide used-up batches' : 'Show used-up batches too' ?>
      </a>
    </div>

    <?php if (!$batches): ?>
      <p class="text-muted mb-0">No batches in stock for this material.</p>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table align-middle mb-0">
          <thead>
            <tr>
              <th>#</th>
              <th>Came in</th>
              <th>Source</th>
              <th>Expiry</th>
              <th class="text-end">Bought</th>
              <th class="text-end">Left</th>
              <th class="text-end">Price / <?= e($material['unit']) ?></th>
              <th class="text-end">Value left</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
          <?php $first = true; foreach ($batches as $b):
              $left     = (float) $b['qty_remaining'];
              $usedUp   = $left <= 0;
              $expired  = $b['expiry_date'] !== null && $b['expiry_date'] < $today;
              $soon     = $b['expiry_date'] !== null && !$expired && $b['expiry_date'] <= $warnUntil;
              $rowClass = $usedUp ? 'table-secondary text-muted' : ($expired ? 'table-danger' : ($soon ? 'table-warning' : ''));
          ?>
            <tr class="<?= $rowClass ?>">
              <td><?= (int) $b['id'] ?></td>
              <td><?= e(date('d M Y', strtotime($b['received_date']))) ?></td>
              <td>
                <?php if ($b['purchase_id']): ?>
                  Purchase #<?= (int) $b['purchase_id'] ?>
                <?php else: ?>
                  Opening / count
                <?php endif; ?>
              </td>
              <td><?= $b['expiry_date'] ? e(date('d M Y', strtotime($b['expiry_date']))) : '-' ?></td>
              <td class="text-end"><?= e(fmt_qty($b['qty_received'])) ?></td>
              <td class="text-end fw-semibold"><?= e(fmt_qty($b['qty_remaining'])) ?></td>
              <td class="text-end"><?= $b['unit_cost'] !== null ? fmt_money($b['unit_cost']) : '-' ?></td>
              <td class="text-end"><?= fmt_money($left * (float) $b['unit_cost']) ?></td>
              <td>
                <?php if ($usedUp): ?>
                  <span class="badge text-bg-secondary">Used up</span>
                <?php elseif ($expired): ?>
                  <span class="badge text-bg-danger">Expired</span>
                <?php elseif ($soon): ?>
                  <span class="badge text-bg-warning">Expires soon</span>
                <?php endif; ?>
                <?php if (!$usedUp && $first): $first = false; ?>
                  <span class="badge text-bg-primary">Use first</span>
                <?php endif; ?>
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
