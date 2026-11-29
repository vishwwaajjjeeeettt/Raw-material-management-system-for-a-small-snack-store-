<?php
// ==========================================================
// products.php
// What the shop makes (vada, chutney...) and the recipe behind each one.
// Shows the estimated cost per piece, worked out from the latest material prices.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo = db();

$showInactive = isset($_GET['inactive']);

$sql = 'SELECT p.id, p.name, p.is_active, r.yield_units, r.notes,
               (SELECT COUNT(*) FROM recipe_items ri WHERE ri.recipe_id = r.id) AS ingredient_count,
               (SELECT SUM(ri.quantity * COALESCE(m.latest_price, 0))
                  FROM recipe_items ri JOIN materials m ON m.id = ri.material_id
                 WHERE ri.recipe_id = r.id) AS batch_cost,
               (SELECT COUNT(*) FROM recipe_items ri JOIN materials m ON m.id = ri.material_id
                 WHERE ri.recipe_id = r.id AND m.latest_price IS NULL) AS missing_prices,
               (SELECT MAX(pb.batch_date) FROM production_batches pb WHERE pb.product_id = p.id) AS last_made
        FROM products p LEFT JOIN recipes r ON r.product_id = p.id';
if (!$showInactive) {
    $sql .= ' WHERE p.is_active = 1';
}
$sql .= ' ORDER BY p.is_active DESC, p.name ASC';
$products = $pdo->query($sql)->fetchAll();

$pageTitle  = 'Products and Recipes';
$activePage = 'products';
require __DIR__ . '/includes/header.php';
?>

<div class="card shadow-sm">
  <div class="card-body">
    <div class="d-flex flex-wrap gap-2 justify-content-between mb-3">
      <form method="get" class="form-check">
        <input class="form-check-input" type="checkbox" name="inactive" id="inactive"
               onchange="this.form.submit()" <?= $showInactive ? 'checked' : '' ?>>
        <label class="form-check-label" for="inactive">Show inactive</label>
      </form>
      <a class="btn btn-warning" href="<?= e(url('product_form.php')) ?>">
        <i class="bi bi-plus-lg"></i> Add product
      </a>
    </div>

    <?php if (!$products): ?>
      <p class="text-muted mb-0">
        No products yet. Click <strong>Add product</strong>, for example "Vada", and list what goes into one batch.
      </p>
    <?php else: ?>
      <div class="row g-3">
        <?php foreach ($products as $p):
            $hasRecipe = $p['yield_units'] !== null;
            $perPiece  = ($hasRecipe && (int) $p['yield_units'] > 0) ? (float) $p['batch_cost'] / (int) $p['yield_units'] : null;
        ?>
          <div class="col-md-6 col-xl-4">
            <div class="card h-100 <?= $p['is_active'] ? '' : 'bg-body-secondary' ?>">
              <div class="card-body d-flex flex-column">
                <div class="d-flex justify-content-between align-items-start">
                  <h2 class="h5 mb-1"><?= e($p['name']) ?></h2>
                  <?php if (!$p['is_active']): ?><span class="badge text-bg-secondary">Inactive</span><?php endif; ?>
                </div>

                <?php if (!$hasRecipe): ?>
                  <p class="text-muted small">No recipe saved yet.</p>
                <?php else: ?>
                  <p class="text-muted small mb-2">
                    One batch makes <strong><?= (int) $p['yield_units'] ?></strong> pieces
                    from <?= (int) $p['ingredient_count'] ?> ingredient(s).
                  </p>
                  <div class="d-flex gap-4 mb-2">
                    <div>
                      <div class="small text-muted">Cost per batch</div>
                      <div class="fw-semibold"><?= fmt_money($p['batch_cost']) ?></div>
                    </div>
                    <div>
                      <div class="small text-muted">Cost per piece</div>
                      <div class="fw-semibold"><?= $perPiece !== null ? fmt_money($perPiece) : '-' ?></div>
                    </div>
                  </div>
                  <?php if ((int) $p['missing_prices'] > 0): ?>
                    <div class="small text-warning-emphasis mb-2">
                      <i class="bi bi-exclamation-triangle"></i>
                      <?= (int) $p['missing_prices'] ?> ingredient(s) have no price yet, so the cost is lower than real.
                    </div>
                  <?php endif; ?>
                <?php endif; ?>

                <div class="small text-muted mb-3">
                  <?= $p['last_made'] ? 'Last made ' . e(date('d M Y', strtotime($p['last_made']))) : 'Not made yet' ?>
                </div>

                <div class="mt-auto d-flex flex-wrap gap-2">
                  <?php if ($p['is_active'] && $hasRecipe): ?>
                    <a class="btn btn-sm btn-warning" href="<?= e(url('production.php?product_id=' . (int) $p['id'])) ?>">
                      <i class="bi bi-fire"></i> Make a batch
                    </a>
                  <?php endif; ?>
                  <a class="btn btn-sm btn-outline-primary" href="<?= e(url('product_form.php?id=' . (int) $p['id'])) ?>">
                    <?= $hasRecipe ? 'Edit recipe' : 'Add recipe' ?>
                  </a>
                  <form method="post" action="<?= e(url('product_toggle.php')) ?>" class="d-inline"
                        onsubmit="return confirm('<?= $p['is_active']
                            ? 'Deactivate this product? Its history is kept.'
                            : 'Activate this product again?' ?>');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                    <input type="hidden" name="action" value="<?= $p['is_active'] ? 'deactivate' : 'activate' ?>">
                    <button type="submit" class="btn btn-sm <?= $p['is_active'] ? 'btn-outline-danger' : 'btn-outline-success' ?>">
                      <?= $p['is_active'] ? 'Deactivate' : 'Activate' ?>
                    </button>
                  </form>
                </div>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
