<?php
// ==========================================================
// production.php
// "Make a batch": choose a product and how many batches were cooked.
// The ingredients of the recipe are taken from stock (oldest batch first)
// and saved as 'production' stock movements.
//
// The daily "Update today's stock" count still works on top of this:
// it compares the real count with what the system expects and records only the difference.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo = db();

// Active products that have a recipe, with their ingredients
$products = $pdo->query(
    'SELECT p.id, p.name, r.id AS recipe_id, r.yield_units
     FROM products p JOIN recipes r ON r.product_id = p.id
     WHERE p.is_active = 1 ORDER BY p.name'
)->fetchAll();

$items = [];   // recipe_id => list of ingredients
if ($products) {
    $rows = $pdo->query(
        'SELECT ri.recipe_id, ri.material_id, ri.quantity, m.name, m.unit, m.current_stock, m.is_active
         FROM recipe_items ri JOIN materials m ON m.id = ri.material_id
         ORDER BY m.name'
    )->fetchAll();
    foreach ($rows as $r) {
        $items[(int) $r['recipe_id']][] = $r;
    }
}
$byProduct = [];
foreach ($products as $p) {
    $byProduct[(int) $p['id']] = $p;
}

$form = [
    'product_id' => (string) ((int) ($_GET['product_id'] ?? 0) ?: ''),
    'batches'    => '1',
    'produced'   => '',
    'notes'      => '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $form['product_id'] = trim($_POST['product_id'] ?? '');
    $form['batches']    = trim($_POST['batches'] ?? '');
    $form['produced']   = trim($_POST['produced'] ?? '');
    $form['notes']      = trim($_POST['notes'] ?? '');

    $pid = (int) $form['product_id'];
    if (!isset($byProduct[$pid])) {
        $errors[] = 'Please choose a product.';
    }
    if (!is_decimal($form['batches'], 2, 4) || (float) $form['batches'] <= 0) {
        $errors[] = 'Number of batches must be more than 0, for example 1 or 0.5.';
    }
    if ($form['produced'] !== '' && (!preg_match('/^\d{1,7}$/', $form['produced']))) {
        $errors[] = 'Pieces made must be a whole number, or leave it empty.';
    }
    if (mb_strlen($form['notes']) > 255) {
        $errors[] = 'Notes can be up to 255 characters.';
    }

    if (!$errors) {
        $p        = $byProduct[$pid];
        $recipe   = $items[(int) $p['recipe_id']] ?? [];
        $hundreds = (int) round((float) $form['batches'] * 100);   // batches in hundredths, exact whole number

        try {
            $pdo->beginTransaction();

            // Work out and check everything BEFORE changing anything
            $needs = [];
            $short = [];
            foreach ($recipe as $ri) {
                $needMilli = intdiv(to_milli($ri['quantity']) * $hundreds + 50, 100);
                if ($needMilli <= 0) {
                    continue;
                }
                $stmt = $pdo->prepare('SELECT current_stock FROM materials WHERE id = ? FOR UPDATE');
                $stmt->execute([$ri['material_id']]);
                $have = to_milli((string) $stmt->fetchColumn());
                if ($have < $needMilli) {
                    $short[] = $ri['name'] . ' (need ' . fmt_qty($needMilli / 1000) . ' ' . $ri['unit']
                             . ', have ' . fmt_qty($have / 1000) . ')';
                    continue;
                }
                $needs[] = ['id' => (int) $ri['material_id'], 'milli' => $needMilli];
            }
            if (!$recipe) {
                throw new RuntimeException('This recipe has no ingredients.');
            }
            if ($short) {
                throw new RuntimeException('Not enough stock for: ' . implode('; ', $short)
                    . '. Record the purchase first, or make fewer batches.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO production_batches (product_id, batch_date, recipe_batches, units_produced, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $pid, date('Y-m-d H:i:s'), $form['batches'],
                $form['produced'] !== '' ? (int) $form['produced'] : null,
                $form['notes'] !== '' ? $form['notes'] : null,
                $_SESSION['user_id'],
            ]);
            $batchId = (int) $pdo->lastInsertId();

            $reason = 'Made ' . fmt_qty($form['batches']) . ' batch(es) of ' . $p['name'];
            foreach ($needs as $n) {
                record_movement($pdo, $n['id'], 'production', '-' . from_milli($n['milli']), null,
                                $reason, 'production_batch', $batchId);
            }

            audit('production', $reason . ' (batch #' . $batchId . ')');
            $pdo->commit();

            $pieces = (int) $p['yield_units'] * (float) $form['batches'];
            flash_set('success', 'Saved: ' . $reason . ', about ' . fmt_qty($pieces) . ' pieces. Ingredients were taken from stock.');
            redirect('production.php');

        } catch (RuntimeException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = $ex->getMessage();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('production: ' . $ex->getMessage());
            $errors[] = 'Could not save. Nothing was changed. Please try again.';
        }
    }
}

// ---- Recent batches ----
$recent = $pdo->query(
    'SELECT pb.id, pb.batch_date, pb.recipe_batches, pb.units_produced, pb.notes, p.name, r.yield_units
     FROM production_batches pb
     JOIN products p ON p.id = pb.product_id
     LEFT JOIN recipes r ON r.product_id = p.id
     ORDER BY pb.batch_date DESC, pb.id DESC LIMIT 20'
)->fetchAll();

// Data for the live preview in the browser
$preview = [];
foreach ($products as $p) {
    $list = [];
    foreach ($items[(int) $p['recipe_id']] ?? [] as $ri) {
        $list[] = [
            'name'  => $ri['name'],
            'unit'  => $ri['unit'],
            'qty'   => (float) $ri['quantity'],
            'stock' => (float) $ri['current_stock'],
        ];
    }
    $preview[(int) $p['id']] = ['yield' => (int) $p['yield_units'], 'items' => $list];
}

$pageTitle  = 'Make a batch';
$activePage = 'production';
require __DIR__ . '/includes/header.php';
?>

<?php if ($errors): ?>
  <div class="alert alert-danger">
    <ul class="mb-0 ps-3">
      <?php foreach ($errors as $err): ?>
        <li><?= e($err) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<?php if (!$products): ?>
  <div class="alert alert-warning">
    No product with a recipe yet. <a href="<?= e(url('product_form.php')) ?>">Add a product and its recipe</a> first.
  </div>
<?php else: ?>

<div class="row g-3">
  <div class="col-lg-6">
    <div class="card shadow-sm">
      <div class="card-body">
        <form method="post" autocomplete="off" id="batch-form">
          <?= csrf_field() ?>

          <div class="mb-3">
            <label class="form-label fw-semibold" for="product_id">1. What did you make?</label>
            <select class="form-select form-select-lg" id="product_id" name="product_id" required>
              <option value="">Choose product</option>
              <?php foreach ($products as $p): ?>
                <option value="<?= (int) $p['id'] ?>" <?= $form['product_id'] === (string) $p['id'] ? 'selected' : '' ?>>
                  <?= e($p['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="mb-3">
            <label class="form-label fw-semibold" for="batches">2. How many batches?</label>
            <div class="input-group input-group-lg" style="max-width: 260px;">
              <button type="button" class="btn btn-outline-secondary" id="b-minus">&minus;</button>
              <input type="number" class="form-control text-center" id="batches" name="batches"
                     min="0.01" step="0.01" inputmode="decimal" value="<?= e($form['batches']) ?>" required>
              <button type="button" class="btn btn-outline-secondary" id="b-plus">+</button>
            </div>
            <div class="form-text" id="pieces-hint">&nbsp;</div>
          </div>

          <div class="row g-3 mb-3">
            <div class="col-sm-5">
              <label class="form-label" for="produced">Pieces actually made (optional)</label>
              <input type="number" class="form-control" id="produced" name="produced" min="0" step="1"
                     value="<?= e($form['produced']) ?>">
            </div>
            <div class="col-sm-7">
              <label class="form-label" for="notes">Notes (optional)</label>
              <input type="text" class="form-control" id="notes" name="notes" maxlength="255"
                     value="<?= e($form['notes']) ?>" placeholder="For example: morning batch">
            </div>
          </div>

          <button type="submit" class="btn btn-warning btn-lg" id="save-btn">
            <i class="bi bi-fire"></i> Save batch
          </button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="card shadow-sm h-100">
      <div class="card-body">
        <h2 class="h6">This will use</h2>
        <div id="preview" class="text-muted">Choose a product to see what will be taken from stock.</div>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var data = <?= json_encode($preview, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var prod = document.getElementById('product_id');
  var bat  = document.getElementById('batches');
  var box  = document.getElementById('preview');
  var hint = document.getElementById('pieces-hint');
  var save = document.getElementById('save-btn');

  function clean(n) { return String(parseFloat(n.toFixed(3))); }
  function esc(t) {
    var d = document.createElement('div'); d.textContent = t; return d.innerHTML;
  }

  function refresh() {
    var p = data[prod.value];
    var b = parseFloat(bat.value);
    save.disabled = false;
    if (!p) { box.className = 'text-muted'; box.textContent = 'Choose a product to see what will be taken from stock.'; hint.innerHTML = '&nbsp;'; return; }
    if (isNaN(b) || b <= 0) { box.textContent = 'Enter how many batches.'; hint.innerHTML = '&nbsp;'; return; }

    hint.textContent = 'About ' + clean(p.yield * b) + ' pieces';
    var anyShort = false;
    var html = '<ul class="list-group list-group-flush">';
    p.items.forEach(function (it) {
      var need = Math.round(it.qty * b * 1000) / 1000;
      var short = need > it.stock + 0.0000001;
      if (short) { anyShort = true; }
      html += '<li class="list-group-item px-0 d-flex justify-content-between">'
            + '<span>' + esc(it.name) + '</span>'
            + '<span class="' + (short ? 'text-danger fw-semibold' : '') + '">' + clean(need) + ' ' + esc(it.unit)
            + ' <span class="text-muted small">(have ' + clean(it.stock) + ')</span></span></li>';
    });
    html += '</ul>';
    if (anyShort) { html += '<div class="text-danger small mt-2">Not enough stock for the items in red.</div>'; }
    box.className = '';
    box.innerHTML = html;
    save.disabled = anyShort;
  }

  document.getElementById('b-plus').addEventListener('click', function () {
    bat.value = clean((parseFloat(bat.value) || 0) + 1); refresh();
  });
  document.getElementById('b-minus').addEventListener('click', function () {
    var v = (parseFloat(bat.value) || 0) - 1; bat.value = v > 0 ? clean(v) : ''; refresh();
  });
  prod.addEventListener('change', refresh);
  bat.addEventListener('input', refresh);
  refresh();
})();
</script>

<?php endif; ?>

<!-- Recent batches -->
<div class="card shadow-sm mt-4">
  <div class="card-body">
    <h2 class="h6 mb-3">Recent batches</h2>
    <?php if (!$recent): ?>
      <p class="text-muted mb-0">Nothing made yet.</p>
    <?php else: ?>
      <ul class="list-group list-group-flush">
        <?php foreach ($recent as $b):
            $expected = $b['yield_units'] !== null ? (float) $b['yield_units'] * (float) $b['recipe_batches'] : null;
        ?>
          <li class="list-group-item px-0 d-flex align-items-center gap-3">
            <span class="rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0 bg-warning-subtle text-warning-emphasis"
                  style="width: 42px; height: 42px;"><i class="bi bi-fire fs-5"></i></span>
            <div class="flex-grow-1">
              <div class="fw-semibold"><?= e($b['name']) ?> &times; <?= e(fmt_qty($b['recipe_batches'])) ?> batch(es)</div>
              <div class="small text-muted">
                <?= $b['units_produced'] !== null
                    ? (int) $b['units_produced'] . ' pieces made'
                    : ($expected !== null ? 'about ' . e(fmt_qty($expected)) . ' pieces' : '') ?>
                <?= $b['notes'] ? ' &middot; ' . e($b['notes']) : '' ?>
              </div>
            </div>
            <div class="small text-muted text-end">
              <?= e(date('d M Y', strtotime($b['batch_date']))) ?><br><?= e(date('h:i A', strtotime($b['batch_date']))) ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
