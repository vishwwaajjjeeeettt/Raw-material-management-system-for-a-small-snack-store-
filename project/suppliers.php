<?php
// ==========================================================
// suppliers.php
// List of suppliers: phone, what they supply, last purchase.
// Suppliers are never deleted (purchase history keeps pointing to them),
// they can only be deactivated.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo = db();

$search       = trim($_GET['q'] ?? '');
$showInactive = isset($_GET['inactive']);

$sql = 'SELECT s.*,
               (SELECT COUNT(*) FROM supplier_materials sm WHERE sm.supplier_id = s.id) AS material_count,
               (SELECT GROUP_CONCAT(m.name ORDER BY m.name SEPARATOR ", ")
                  FROM supplier_materials sm JOIN materials m ON m.id = sm.material_id
                 WHERE sm.supplier_id = s.id) AS material_names,
               (SELECT MAX(p.purchase_date) FROM purchases p WHERE p.supplier_id = s.id) AS last_purchase
        FROM suppliers s WHERE 1 = 1';
$params = [];

if (!$showInactive) {
    $sql .= ' AND s.is_active = 1';
}
if ($search !== '') {
    $sql .= ' AND (s.name LIKE ? OR s.phone LIKE ?)';
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
}
$sql .= ' ORDER BY s.is_active DESC, s.name ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$suppliers = $stmt->fetchAll();

$pageTitle  = 'Suppliers';
$activePage = 'suppliers';
require __DIR__ . '/includes/header.php';
?>

<div class="card shadow-sm">
  <div class="card-body">
    <div class="d-flex flex-wrap gap-2 justify-content-between mb-3">
      <form method="get" class="d-flex flex-wrap gap-2 align-items-center">
        <input type="text" name="q" value="<?= e($search) ?>" class="form-control"
               style="width: 240px" placeholder="Search name or phone">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="inactive" id="inactive"
                 <?= $showInactive ? 'checked' : '' ?>>
          <label class="form-check-label" for="inactive">Show inactive</label>
        </div>
        <button class="btn btn-outline-secondary" type="submit">Search</button>
        <?php if ($search !== '' || $showInactive): ?>
          <a class="btn btn-link" href="<?= e(url('suppliers.php')) ?>">Clear</a>
        <?php endif; ?>
      </form>
      <a class="btn btn-warning" href="<?= e(url('supplier_form.php')) ?>">
        <i class="bi bi-plus-lg"></i> Add supplier
      </a>
    </div>

    <?php if (!$suppliers): ?>
      <p class="text-muted mb-0">
        <?php if ($search !== '' || $showInactive): ?>
          No suppliers match your search.
        <?php else: ?>
          No suppliers yet. Click <strong>Add supplier</strong> to save the people you buy from.
        <?php endif; ?>
      </p>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead>
            <tr>
              <th>Supplier</th>
              <th>Phone</th>
              <th>Supplies</th>
              <th>Last purchase</th>
              <th>Status</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($suppliers as $s):
              $rowClass = $s['is_active'] ? '' : 'table-secondary text-muted';
          ?>
            <tr class="<?= $rowClass ?>">
              <td class="fw-semibold">
                <?= e($s['name']) ?>
                <?php if ($s['address']): ?>
                  <div class="small text-muted fw-normal"><?= e($s['address']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $s['phone'])) ?>" class="text-decoration-none">
                  <?= e($s['phone']) ?>
                </a>
              </td>
              <td class="small">
                <?php if ((int) $s['material_count'] === 0): ?>
                  <span class="text-muted">-</span>
                <?php else: ?>
                  <?= e($s['material_names']) ?>
                <?php endif; ?>
              </td>
              <td><?= $s['last_purchase'] ? e(date('d M Y', strtotime($s['last_purchase']))) : '-' ?></td>
              <td>
                <?php if ($s['is_active']): ?>
                  <span class="badge text-bg-success">Active</span>
                <?php else: ?>
                  <span class="badge text-bg-secondary">Inactive</span>
                <?php endif; ?>
              </td>
              <td class="text-end text-nowrap">
                <a class="btn btn-sm btn-outline-primary"
                   href="<?= e(url('supplier_form.php?id=' . (int) $s['id'])) ?>">Edit</a>
                <a class="btn btn-sm btn-outline-secondary"
                   href="<?= e(url('purchases.php?supplier_id=' . (int) $s['id'] . '&from=2000-01-01')) ?>">Purchases</a>

                <form method="post" action="<?= e(url('supplier_toggle.php')) ?>" class="d-inline"
                      onsubmit="return confirm('<?= $s['is_active']
                          ? 'Deactivate this supplier? It will be hidden from new purchases, but its history is kept.'
                          : 'Activate this supplier again?' ?>');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                  <input type="hidden" name="action" value="<?= $s['is_active'] ? 'deactivate' : 'activate' ?>">
                  <button type="submit" class="btn btn-sm <?= $s['is_active'] ? 'btn-outline-danger' : 'btn-outline-success' ?>">
                    <?= $s['is_active'] ? 'Deactivate' : 'Activate' ?>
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
