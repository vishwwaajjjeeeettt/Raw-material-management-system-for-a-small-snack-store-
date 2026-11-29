<?php
// ==========================================================
// purchase_form.php
// Record a purchase (one bill, one or more items).
// Each item becomes its own BATCH with its own price and optional expiry date.
// Saving does, in one transaction:
//   purchases + purchase_items + stock movement + new batch + latest price.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo = db();

$materials = $pdo->query(
    'SELECT m.id, m.name, m.unit, m.latest_price, m.shelf_life_days,
            (SELECT pi.quantity FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id
              WHERE pi.material_id = m.id ORDER BY p.purchase_date DESC, pi.id DESC LIMIT 1) AS last_qty
     FROM materials m WHERE m.is_active = 1 ORDER BY m.name'
)->fetchAll();
$byId = [];
foreach ($materials as $m) {
    $byId[(int) $m['id']] = $m;
}

$suppliers = $pdo->query('SELECT id, name FROM suppliers WHERE is_active = 1 ORDER BY name')->fetchAll();

$blankLine = ['material_id' => '', 'quantity' => '', 'unit_price' => '', 'expiry_date' => ''];

$date       = date('Y-m-d');
$supplierId = 0;
$notes      = '';
$lines      = [$blankLine];
$errors     = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $date       = trim($_POST['purchase_date'] ?? '');
    $supplierId = (int) ($_POST['supplier_id'] ?? 0);
    $notes      = trim($_POST['notes'] ?? '');

    $mIds    = (array) ($_POST['material_id'] ?? []);
    $qtys    = (array) ($_POST['quantity'] ?? []);
    $prices  = (array) ($_POST['unit_price'] ?? []);
    $expires = (array) ($_POST['expiry_date'] ?? []);

    // ---- Validate the bill ----
    if (!valid_date($date)) {
        $errors[] = 'Please choose a valid purchase date.';
    } elseif ($date > date('Y-m-d')) {
        $errors[] = 'The purchase date cannot be in the future.';
    }
    if ($supplierId > 0) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM suppliers WHERE id = ? AND is_active = 1');
        $stmt->execute([$supplierId]);
        if (!$stmt->fetchColumn()) {
            $errors[] = 'The chosen supplier was not found.';
        }
    }
    if (mb_strlen($notes) > 255) {
        $errors[] = 'Notes can be up to 255 characters.';
    }

    // ---- Validate each item (completely empty lines are ignored) ----
    $lines = [];
    $clean = [];
    foreach ($mIds as $i => $mid) {
        $line = [
            'material_id' => trim((string) $mid),
            'quantity'    => trim((string) ($qtys[$i] ?? '')),
            'unit_price'  => trim((string) ($prices[$i] ?? '')),
            'expiry_date' => trim((string) ($expires[$i] ?? '')),
        ];
        if ($line['material_id'] === '' && $line['quantity'] === '' && $line['unit_price'] === '') {
            continue;
        }
        $lines[] = $line;
        $n = count($lines);

        $materialId = (int) $line['material_id'];
        if (!isset($byId[$materialId])) {
            $errors[] = 'Item ' . $n . ': please choose a material.';
            continue;
        }
        $name = $byId[$materialId]['name'];

        if (!is_decimal($line['quantity'], 3, 6) || (float) $line['quantity'] <= 0) {
            $errors[] = 'Item ' . $n . ' (' . $name . '): quantity must be more than 0, for example 5 or 2.5.';
            continue;
        }
        if (!is_decimal($line['unit_price'], 2, 7)) {
            $errors[] = 'Item ' . $n . ' (' . $name . '): price per unit must be a number, for example 45 or 120.50.';
            continue;
        }
        $expiry = null;
        if ($line['expiry_date'] !== '') {
            if (!valid_date($line['expiry_date'])) {
                $errors[] = 'Item ' . $n . ' (' . $name . '): the expiry date is not valid.';
                continue;
            }
            if (valid_date($date) && $line['expiry_date'] < $date) {
                $errors[] = 'Item ' . $n . ' (' . $name . '): the expiry date is before the purchase date.';
                continue;
            }
            $expiry = $line['expiry_date'];
        }
        $clean[] = [
            'material_id' => $materialId,
            'quantity'    => $line['quantity'],
            'unit_price'  => $line['unit_price'],
            'expiry'      => $expiry,
        ];
    }

    if (!$clean && !$errors) {
        $errors[] = 'Please add at least one item.';
    }
    if (!$lines) {
        $lines = [$blankLine];
    }

    // ---- Save everything together ----
    if (!$errors) {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'INSERT INTO purchases (supplier_id, purchase_date, total_cost, notes, created_by)
                 VALUES (?, ?, 0, ?, ?)'
            );
            $stmt->execute([
                $supplierId > 0 ? $supplierId : null,
                $date,
                $notes !== '' ? $notes : null,
                $_SESSION['user_id'],
            ]);
            $purchaseId = (int) $pdo->lastInsertId();

            $insItem = $pdo->prepare(
                'INSERT INTO purchase_items (purchase_id, material_id, quantity, unit_price, line_total)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $latest = $pdo->prepare(
                'SELECT pi.unit_price FROM purchase_items pi
                 JOIN purchases p ON p.id = pi.purchase_id
                 WHERE pi.material_id = ?
                 ORDER BY p.purchase_date DESC, pi.id DESC LIMIT 1'
            );
            $setLatest = $pdo->prepare('UPDATE materials SET latest_price = ? WHERE id = ?');

            $totalCents = 0;
            foreach ($clean as $c) {
                $lineCents = line_total_cents($c['quantity'], $c['unit_price']);
                $totalCents += $lineCents;

                $insItem->execute([
                    $purchaseId, $c['material_id'], $c['quantity'], $c['unit_price'], from_cents($lineCents),
                ]);
                $itemId = (int) $pdo->lastInsertId();

                // Stock goes up and a new batch is created (own price, own expiry)
                record_movement(
                    $pdo, $c['material_id'], 'purchase', $c['quantity'], $c['unit_price'],
                    'Purchase #' . $purchaseId, 'purchase', $purchaseId,
                    $date . ' ' . date('H:i:s'), $c['expiry'], $itemId
                );

                // Latest price = price of the most recent purchase of this material
                $latest->execute([$c['material_id']]);
                $setLatest->execute([$latest->fetchColumn(), $c['material_id']]);
            }

            $stmt = $pdo->prepare('UPDATE purchases SET total_cost = ? WHERE id = ?');
            $stmt->execute([from_cents($totalCents), $purchaseId]);

            audit('purchase_add', 'Purchase #' . $purchaseId . ': ' . count($clean) . ' item(s), total ' . from_cents($totalCents));
            $pdo->commit();

            flash_set('success', 'Purchase saved. Stock was increased. Total: Rs. ' . number_format($totalCents / 100, 2));
            redirect('purchases.php');

        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('purchase_form: ' . $ex->getMessage());
            $errors[] = 'Could not save the purchase. Nothing was changed. Please try again.';
        }
    }
}

/** HTML for one item row (also used as the template for "Add item"). */
function line_html(array $materials, array $line): string
{
    ob_start(); ?>
    <tr class="line-row">
      <td style="min-width: 200px;">
        <select name="material_id[]" class="form-select line-material">
          <option value="">Choose material</option>
          <?php foreach ($materials as $m): ?>
            <option value="<?= (int) $m['id'] ?>"
                    data-unit="<?= e($m['unit']) ?>"
                    data-price="<?= e($m['latest_price'] ?? '') ?>"
                    data-qty="<?= e($m['last_qty'] !== null ? fmt_qty($m['last_qty']) : '') ?>"
                    data-shelf="<?= e($m['shelf_life_days'] ?? '') ?>"
                    <?= (string) $line['material_id'] === (string) $m['id'] ? 'selected' : '' ?>>
              <?= e($m['name']) ?> (<?= e($m['unit']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </td>
      <td style="min-width: 150px;">
        <div class="input-group">
          <input type="number" name="quantity[]" class="form-control line-qty" min="0" step="0.001"
                 inputmode="decimal" value="<?= e($line['quantity']) ?>">
          <span class="input-group-text line-unit">unit</span>
        </div>
      </td>
      <td style="min-width: 130px;">
        <input type="number" name="unit_price[]" class="form-control line-price" min="0" step="0.01"
               inputmode="decimal" value="<?= e($line['unit_price']) ?>">
      </td>
      <td style="min-width: 160px;">
        <input type="date" name="expiry_date[]" class="form-control line-expiry"
               value="<?= e($line['expiry_date']) ?>">
      </td>
      <td class="text-end fw-semibold line-total" style="min-width: 100px;">-</td>
      <td>
        <button type="button" class="btn btn-sm btn-outline-danger remove-line" title="Remove this item">&times;</button>
      </td>
    </tr>
    <?php
    return ob_get_clean();
}

$pageTitle  = 'Record purchase';
$activePage = 'purchases';
require __DIR__ . '/includes/header.php';
?>

<?php if (!$materials): ?>
  <div class="alert alert-warning">
    There are no active materials yet.
    <a href="<?= e(url('material_form.php')) ?>">Add a material first</a>.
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

<form method="post" autocomplete="off" id="purchase-form">
  <?= csrf_field() ?>

  <div class="card shadow-sm mb-3">
    <div class="card-body">
      <div class="row g-3">
        <div class="col-md-3">
          <label class="form-label" for="purchase_date">Purchase date</label>
          <input type="date" class="form-control" id="purchase_date" name="purchase_date"
                 value="<?= e($date) ?>" max="<?= e(date('Y-m-d')) ?>" required>
        </div>
        <div class="col-md-4">
          <label class="form-label" for="supplier_id">Supplier (optional)</label>
          <select class="form-select" id="supplier_id" name="supplier_id">
            <option value="0">- none -</option>
            <?php foreach ($suppliers as $s): ?>
              <option value="<?= (int) $s['id'] ?>" <?= $supplierId === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-5">
          <label class="form-label" for="notes">Notes (optional)</label>
          <input type="text" class="form-control" id="notes" name="notes" maxlength="255" value="<?= e($notes) ?>">
        </div>
      </div>
    </div>
  </div>

  <div class="card shadow-sm">
    <div class="card-body">
      <p class="text-muted small">
        Pick a material and the last price, last quantity and expiry date fill in. Change anything that is different today. Each item becomes its own batch.
        Old batches are used first.
      </p>
      <div class="table-responsive">
        <table class="table align-middle">
          <thead>
            <tr>
              <th>Material</th>
              <th>Quantity</th>
              <th>Price per unit (&#8377;)</th>
              <th>Expiry date</th>
              <th class="text-end">Item total</th>
              <th></th>
            </tr>
          </thead>
          <tbody id="lines">
            <?php foreach ($lines as $line): ?>
              <?= line_html($materials, $line) ?>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr>
              <td colspan="4" class="text-end fw-semibold">Bill total</td>
              <td class="text-end fs-5 fw-semibold" id="grand-total">&#8377;0.00</td>
              <td></td>
            </tr>
          </tfoot>
        </table>
      </div>

      <button type="button" class="btn btn-outline-primary" id="add-line">
        <i class="bi bi-plus-lg"></i> Add another item
      </button>
    </div>
  </div>

  <div class="sticky-bottom bg-white border-top py-3 mt-3 px-3 shadow-sm">
    <button type="submit" class="btn btn-warning btn-lg"><i class="bi bi-check-lg"></i> Save purchase</button>
    <a class="btn btn-outline-secondary btn-lg" href="<?= e(url('purchases.php')) ?>">Cancel</a>
  </div>
</form>

<template id="line-template"><?= line_html($materials, $blankLine) ?></template>

<script>
(function () {
  var body = document.getElementById('lines');

  function rupees(n) {
    return '\u20B9' + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }

  function recalc() {
    var grand = 0;
    body.querySelectorAll('.line-row').forEach(function (row) {
      var qty   = parseFloat(row.querySelector('.line-qty').value);
      var price = parseFloat(row.querySelector('.line-price').value);
      var cell  = row.querySelector('.line-total');
      if (!isNaN(qty) && !isNaN(price)) {
        var t = Math.round(qty * price * 100) / 100;
        grand += t;
        cell.textContent = rupees(t);
      } else {
        cell.textContent = '-';
      }
    });
    document.getElementById('grand-total').textContent = rupees(grand);
  }

  function showUnit(row) {
    var opt = row.querySelector('.line-material').selectedOptions[0];
    row.querySelector('.line-unit').textContent = (opt && opt.dataset.unit) ? opt.dataset.unit : 'unit';
  }

  function addDays(dateStr, days) {
    var d = new Date(dateStr + 'T00:00:00');
    d.setDate(d.getDate() + days);
    var m = String(d.getMonth() + 1).padStart(2, '0');
    var day = String(d.getDate()).padStart(2, '0');
    return d.getFullYear() + '-' + m + '-' + day;
  }

  // Fill the expiry date from the material's shelf life.
  // A date the owner typed by hand is never overwritten.
  function suggestExpiry(row) {
    var opt  = row.querySelector('.line-material').selectedOptions[0];
    var exp  = row.querySelector('.line-expiry');
    var date = document.getElementById('purchase_date').value;
    if (!opt) { return; }
    if (!opt.dataset.shelf || !date) {
      // Switched to a material with no shelf life: remove a date we filled in ourselves
      if (exp.dataset.auto === '1') { exp.value = ''; exp.dataset.auto = '0'; }
      return;
    }
    if (exp.value === '' || exp.dataset.auto === '1') {
      exp.value = addDays(date, parseInt(opt.dataset.shelf, 10));
      exp.dataset.auto = '1';
    }
  }

  body.addEventListener('input', function (ev) {
    if (ev.target.classList.contains('line-expiry')) { ev.target.dataset.auto = '0'; }
    recalc();
  });

  document.getElementById('purchase_date').addEventListener('change', function () {
    body.querySelectorAll('.line-row').forEach(suggestExpiry);
  });

  body.addEventListener('change', function (ev) {
    if (!ev.target.classList.contains('line-material')) { return; }
    var row   = ev.target.closest('.line-row');
    var opt   = ev.target.selectedOptions[0];
    var price = row.querySelector('.line-price');
    showUnit(row);
    suggestExpiry(row);
    // Suggest the last price, which can be changed
    if (price.value === '' && opt && opt.dataset.price) { price.value = opt.dataset.price; }
    // Suggest the quantity bought last time, which can be changed
    var qtyBox = row.querySelector('.line-qty');
    if (qtyBox.value === '' && opt && opt.dataset.qty) { qtyBox.value = opt.dataset.qty; }
    recalc();
  });

  body.addEventListener('click', function (ev) {
    var btn = ev.target.closest('.remove-line');
    if (!btn) { return; }
    if (body.querySelectorAll('.line-row').length > 1) {
      btn.closest('.line-row').remove();
    } else {
      btn.closest('.line-row').querySelectorAll('input').forEach(function (i) { i.value = ''; });
      btn.closest('.line-row').querySelector('select').value = '';
      showUnit(btn.closest('.line-row'));
    }
    recalc();
  });

  document.getElementById('add-line').addEventListener('click', function () {
    var tpl = document.getElementById('line-template');
    body.appendChild(tpl.content.cloneNode(true));
    var rows = body.querySelectorAll('.line-row');
    rows[rows.length - 1].querySelector('.line-material').focus();
  });

  body.querySelectorAll('.line-row').forEach(showUnit);
  recalc();
})();
</script>

<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
