<?php
// ==========================================================
// product_form.php
// Add a product with its recipe, or edit one (product_form.php?id=2).
// The recipe is "what goes into ONE batch" and how many pieces that batch makes.
// Quantities are in each material's own unit.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo     = db();
$id      = (int) ($_GET['id'] ?? 0);
$editing = $id > 0;

$product = null;
$recipe  = null;
$lines   = [];

if ($editing) {
    $stmt = $pdo->prepare('SELECT * FROM products WHERE id = ?');
    $stmt->execute([$id]);
    $product = $stmt->fetch();
    if (!$product) {
        flash_set('danger', 'That product was not found.');
        redirect('products.php');
    }
    $stmt = $pdo->prepare('SELECT * FROM recipes WHERE product_id = ?');
    $stmt->execute([$id]);
    $recipe = $stmt->fetch();
    if ($recipe) {
        $stmt = $pdo->prepare('SELECT material_id, quantity FROM recipe_items WHERE recipe_id = ? ORDER BY id');
        $stmt->execute([$recipe['id']]);
        foreach ($stmt->fetchAll() as $ri) {
            $lines[] = ['material_id' => (string) $ri['material_id'], 'quantity' => fmt_qty($ri['quantity'])];
        }
    }
}

// Active materials, plus any inactive ones already used in this recipe (so nothing is lost silently)
$materials = $pdo->prepare(
    'SELECT id, name, unit, latest_price FROM materials
     WHERE is_active = 1
        OR id IN (SELECT ri.material_id FROM recipe_items ri JOIN recipes r ON r.id = ri.recipe_id WHERE r.product_id = ?)
     ORDER BY name'
);
$materials->execute([$id]);
$materials = $materials->fetchAll();
$byId = [];
foreach ($materials as $m) {
    $byId[(int) $m['id']] = $m;
}

$blankLine = ['material_id' => '', 'quantity' => ''];
if (!$lines) {
    $lines = [$blankLine];
}

$form = [
    'name'  => $product['name'] ?? '',
    'yield' => $recipe ? (string) $recipe['yield_units'] : '',
    'notes' => $recipe['notes'] ?? '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $form['name']  = trim($_POST['name'] ?? '');
    $form['yield'] = trim($_POST['yield'] ?? '');
    $form['notes'] = trim($_POST['notes'] ?? '');

    $mIds = (array) ($_POST['material_id'] ?? []);
    $qtys = (array) ($_POST['quantity'] ?? []);

    if ($form['name'] === '' || mb_strlen($form['name']) > 100) {
        $errors[] = 'Product name is required (up to 100 characters).';
    }
    if (!preg_match('/^\d{1,6}$/', $form['yield']) || (int) $form['yield'] < 1) {
        $errors[] = 'Enter how many pieces one batch makes, as a whole number such as 40.';
    }
    if (mb_strlen($form['notes']) > 255) {
        $errors[] = 'Notes can be up to 255 characters.';
    }

    $lines = [];
    $clean = [];
    $seen  = [];
    foreach ($mIds as $i => $mid) {
        $line = ['material_id' => trim((string) $mid), 'quantity' => trim((string) ($qtys[$i] ?? ''))];
        if ($line['material_id'] === '' && $line['quantity'] === '') {
            continue;
        }
        $lines[] = $line;
        $n = count($lines);

        $materialId = (int) $line['material_id'];
        if (!isset($byId[$materialId])) {
            $errors[] = 'Ingredient ' . $n . ': please choose a material.';
            continue;
        }
        $name = $byId[$materialId]['name'];
        if (isset($seen[$materialId])) {
            $errors[] = $name . ' is listed twice. Add the two amounts together in one row.';
            continue;
        }
        $seen[$materialId] = true;
        if (!is_decimal($line['quantity'], 3) || (float) $line['quantity'] <= 0) {
            $errors[] = 'Ingredient ' . $n . ' (' . $name . '): quantity must be more than 0, for example 2 or 0.5.';
            continue;
        }
        $clean[] = ['material_id' => $materialId, 'quantity' => $line['quantity']];
    }
    if (!$clean && !$errors) {
        $errors[] = 'Please add at least one ingredient.';
    }
    if (!$lines) {
        $lines = [$blankLine];
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            $notes = $form['notes'] !== '' ? $form['notes'] : null;

            if ($editing) {
                $stmt = $pdo->prepare('UPDATE products SET name = ? WHERE id = ?');
                $stmt->execute([$form['name'], $id]);
                $productId = $id;
            } else {
                $stmt = $pdo->prepare('INSERT INTO products (name) VALUES (?)');
                $stmt->execute([$form['name']]);
                $productId = (int) $pdo->lastInsertId();
            }

            $stmt = $pdo->prepare('SELECT id FROM recipes WHERE product_id = ?');
            $stmt->execute([$productId]);
            $recipeId = $stmt->fetchColumn();
            if ($recipeId) {
                $stmt = $pdo->prepare('UPDATE recipes SET yield_units = ?, notes = ? WHERE id = ?');
                $stmt->execute([(int) $form['yield'], $notes, $recipeId]);
                $pdo->prepare('DELETE FROM recipe_items WHERE recipe_id = ?')->execute([$recipeId]);
            } else {
                $stmt = $pdo->prepare('INSERT INTO recipes (product_id, yield_units, notes) VALUES (?, ?, ?)');
                $stmt->execute([$productId, (int) $form['yield'], $notes]);
                $recipeId = (int) $pdo->lastInsertId();
            }

            $ins = $pdo->prepare('INSERT INTO recipe_items (recipe_id, material_id, quantity) VALUES (?, ?, ?)');
            foreach ($clean as $c) {
                $ins->execute([$recipeId, $c['material_id'], $c['quantity']]);
            }

            audit($editing ? 'product_edit' : 'product_add',
                ($editing ? 'Edited' : 'Added') . ' product #' . $productId . ': ' . $form['name']
                . ' (' . count($clean) . ' ingredients)');
            $pdo->commit();

            flash_set('success', $editing ? 'Recipe saved.' : 'Product added with its recipe.');
            redirect('products.php');

        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($ex->getCode() === '23000') {
                $errors[] = 'A product with this name already exists.';
            } else {
                error_log('product_form: ' . $ex->getMessage());
                $errors[] = 'Could not save. Please try again.';
            }
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('product_form: ' . $ex->getMessage());
            $errors[] = 'Could not save. Please try again.';
        }
    }
}

/** HTML for one ingredient row (also used as the template for "Add ingredient"). */
function ingredient_html(array $materials, array $line): string
{
    ob_start(); ?>
    <tr class="line-row">
      <td style="min-width: 220px;">
        <select name="material_id[]" class="form-select line-material">
          <option value="">Choose material</option>
          <?php foreach ($materials as $m): ?>
            <option value="<?= (int) $m['id'] ?>"
                    data-unit="<?= e($m['unit']) ?>"
                    data-price="<?= e($m['latest_price'] ?? '') ?>"
                    <?= (string) $line['material_id'] === (string) $m['id'] ? 'selected' : '' ?>>
              <?= e($m['name']) ?> (<?= e($m['unit']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </td>
      <td style="min-width: 170px;">
        <div class="input-group">
          <input type="number" name="quantity[]" class="form-control line-qty" min="0" step="0.001"
                 inputmode="decimal" value="<?= e($line['quantity']) ?>">
          <span class="input-group-text line-unit">unit</span>
        </div>
      </td>
      <td class="text-end text-muted small line-cost" style="min-width: 90px;">-</td>
      <td>
        <button type="button" class="btn btn-sm btn-outline-danger remove-line" title="Remove">&times;</button>
      </td>
    </tr>
    <?php
    return ob_get_clean();
}

$pageTitle  = $editing ? 'Edit product and recipe' : 'Add product';
$activePage = 'products';
require __DIR__ . '/includes/header.php';
?>

<?php if (!$materials): ?>
  <div class="alert alert-warning">
    There are no active materials yet. <a href="<?= e(url('material_form.php')) ?>">Add materials first</a>,
    then come back to build the recipe.
  </div>
<?php else: ?>

<?php if ($errors): ?>
  <div class="alert alert-danger">
    <ul class="mb-0 ps-3">
      <?php foreach ($errors as $err): ?>
        <li><?= e($err) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<form method="post" autocomplete="off">
  <?= csrf_field() ?>

  <div class="card shadow-sm mb-3">
    <div class="card-body">
      <div class="row g-3">
        <div class="col-md-5">
          <label class="form-label" for="name">Product name</label>
          <input type="text" class="form-control" id="name" name="name" maxlength="100"
                 value="<?= e($form['name']) ?>" placeholder="For example: Vada" required autofocus>
        </div>
        <div class="col-md-3">
          <label class="form-label" for="yield">One batch makes (pieces)</label>
          <input type="number" class="form-control" id="yield" name="yield" min="1" step="1"
                 value="<?= e($form['yield']) ?>" required>
        </div>
        <div class="col-md-4">
          <label class="form-label" for="notes">Notes (optional)</label>
          <input type="text" class="form-control" id="notes" name="notes" maxlength="255"
                 value="<?= e($form['notes']) ?>">
        </div>
      </div>
    </div>
  </div>

  <div class="card shadow-sm">
    <div class="card-body">
      <h2 class="h6">What goes into one batch?</h2>
      <p class="text-muted small">
        List the raw materials and how much one batch uses. These amounts are taken from stock when you press
        <strong>Make a batch</strong>.
      </p>
      <div class="table-responsive">
        <table class="table align-middle">
          <thead>
            <tr><th>Material</th><th>Quantity</th><th class="text-end">Cost</th><th></th></tr>
          </thead>
          <tbody id="lines">
            <?php foreach ($lines as $line): ?>
              <?= ingredient_html($materials, $line) ?>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr>
              <td class="text-end fw-semibold">Cost of one batch</td>
              <td class="fw-semibold" id="batch-cost">&#8377;0.00</td>
              <td colspan="2"></td>
            </tr>
            <tr>
              <td class="text-end fw-semibold">Cost per piece</td>
              <td class="fw-semibold" id="piece-cost">-</td>
              <td colspan="2"></td>
            </tr>
          </tfoot>
        </table>
      </div>
      <div class="small text-muted mb-3">Costs use each material's latest price. They are only an estimate.</div>

      <button type="button" class="btn btn-outline-primary" id="add-line">
        <i class="bi bi-plus-lg"></i> Add ingredient
      </button>
    </div>
  </div>

  <div class="sticky-bottom bg-white border-top py-3 mt-3 px-3 shadow-sm">
    <button type="submit" class="btn btn-warning btn-lg"><i class="bi bi-check-lg"></i> Save</button>
    <a class="btn btn-outline-secondary btn-lg" href="<?= e(url('products.php')) ?>">Cancel</a>
  </div>
</form>

<template id="line-template"><?= ingredient_html($materials, $blankLine) ?></template>

<script>
(function () {
  var body = document.getElementById('lines');

  function rupees(n) {
    return '₹' + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }

  function showUnit(row) {
    var opt = row.querySelector('.line-material').selectedOptions[0];
    row.querySelector('.line-unit').textContent = (opt && opt.dataset.unit) ? opt.dataset.unit : 'unit';
  }

  function recalc() {
    var total = 0;
    body.querySelectorAll('.line-row').forEach(function (row) {
      var opt   = row.querySelector('.line-material').selectedOptions[0];
      var qty   = parseFloat(row.querySelector('.line-qty').value);
      var price = opt ? parseFloat(opt.dataset.price) : NaN;
      var cell  = row.querySelector('.line-cost');
      if (!isNaN(qty) && !isNaN(price)) {
        var c = qty * price;
        total += c;
        cell.textContent = rupees(c);
      } else {
        cell.textContent = (opt && opt.value && isNaN(price)) ? 'no price' : '-';
      }
    });
    document.getElementById('batch-cost').textContent = rupees(total);
    var y = parseInt(document.getElementById('yield').value, 10);
    document.getElementById('piece-cost').textContent = (y > 0) ? rupees(total / y) : '-';
  }

  body.addEventListener('input', recalc);
  document.getElementById('yield').addEventListener('input', recalc);

  body.addEventListener('change', function (ev) {
    if (!ev.target.classList.contains('line-material')) { return; }
    showUnit(ev.target.closest('.line-row'));
    recalc();
  });

  body.addEventListener('click', function (ev) {
    var btn = ev.target.closest('.remove-line');
    if (!btn) { return; }
    var row = btn.closest('.line-row');
    if (body.querySelectorAll('.line-row').length > 1) {
      row.remove();
    } else {
      row.querySelectorAll('input').forEach(function (i) { i.value = ''; });
      row.querySelector('select').value = '';
      showUnit(row);
    }
    recalc();
  });

  document.getElementById('add-line').addEventListener('click', function () {
    body.appendChild(document.getElementById('line-template').content.cloneNode(true));
    var rows = body.querySelectorAll('.line-row');
    rows[rows.length - 1].querySelector('.line-material').focus();
  });

  body.querySelectorAll('.line-row').forEach(showUnit);
  recalc();
})();
</script>

<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
