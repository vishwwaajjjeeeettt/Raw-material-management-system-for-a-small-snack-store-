<?php
// ==========================================================
// stock_update.php
// The quickest way to keep stock correct:
// the owner counts what is LEFT and types it in.
// The system works out the difference and saves it as a stock movement:
//   - less than the system expected  -> 'consumption' (it was used)
//   - more than the system expected  -> 'addition'    (count was higher)
// Leave a row empty to skip that material.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo = db();

$materials = $pdo->query(
    'SELECT id, name, category, unit, current_stock
     FROM materials WHERE is_active = 1 ORDER BY category, name'
)->fetchAll();

$byId = [];
foreach ($materials as $m) {
    $byId[(int) $m['id']] = $m;
}

$errors = [];
$posted = [];   // what was typed, so it is not lost if there is an error
$note   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $counts = $_POST['count'] ?? [];
    $note   = trim($_POST['note'] ?? '');
    if (!is_array($counts)) {
        $counts = [];
    }
    if (mb_strlen($note) > 120) {
        $errors[] = 'The note can be up to 120 characters.';
    }

    $entries = [];
    foreach ($counts as $mid => $val) {
        $mid = (int) $mid;
        $val = trim((string) $val);
        if ($val === '' || !isset($byId[$mid])) {
            continue;
        }
        $posted[$mid] = $val;
        if (!is_decimal($val, 3)) {
            $errors[] = 'Count for ' . $byId[$mid]['name'] . ' must be a number, for example 4 or 2.5.';
            continue;
        }
        $entries[$mid] = $val;
    }

    if (!$entries && !$errors) {
        $errors[] = 'Please type at least one counted amount.';
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();
            $used  = 0;
            $extra = 0;

            foreach ($entries as $mid => $val) {
                // Difference between the count and what the system has RIGHT NOW (row is locked)
                $stmt = $pdo->prepare(
                    'SELECT (CAST(? AS DECIMAL(12,3)) - current_stock) FROM materials
                     WHERE id = ? AND is_active = 1 FOR UPDATE'
                );
                $stmt->execute([$val, $mid]);
                $diff = $stmt->fetchColumn();

                if ($diff === false || (float) $diff == 0.0) {
                    continue; // no change
                }

                if ((float) $diff < 0) {
                    $reason = 'Daily stock count' . ($note !== '' ? ': ' . $note : '');
                    record_movement($pdo, $mid, 'consumption', (string) $diff, null, $reason, 'stock_count');
                    $used++;
                } else {
                    $reason = 'Count was higher than expected' . ($note !== '' ? ': ' . $note : '');
                    record_movement($pdo, $mid, 'addition', (string) $diff, null, $reason, 'stock_count');
                    $extra++;
                }
            }

            audit('stock_count', 'Stock update saved: ' . $used . ' used, ' . $extra . ' increased');
            $pdo->commit();

            flash_set('success', 'Stock updated. ' . $used . ' item(s) used, ' . $extra . ' item(s) higher than expected. Everything else is unchanged.');
            redirect('inventory.php');

        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('stock_update: ' . $ex->getMessage());
            $errors[] = 'Could not save the update. Nothing was changed. Please try again.';
        }
    }
}

// ---- When was stock last updated? ----
$last     = $pdo->query("SELECT MAX(created_at) FROM audit_log WHERE action = 'stock_count'")->fetchColumn();
$lastText = 'No stock update has been saved yet.';
if ($last) {
    $days = (int) floor((strtotime('today') - strtotime(date('Y-m-d', strtotime($last)))) / 86400);
    $when = $days === 0 ? 'today' : ($days === 1 ? 'yesterday' : $days . ' days ago');
    $lastText = 'Last stock update: ' . $when . ' at ' . date('h:i A', strtotime($last)) . '.';
}

$pageTitle  = 'Update today\'s stock';
$activePage = 'stockupdate';
require __DIR__ . '/includes/header.php';
?>

<div class="alert alert-info">
  <strong>How it works:</strong> count what is <em>left</em> and type it in.
  The system works out how much was used. Leave a row empty if you did not count it.
  <div class="small mt-1"><?= e($lastText) ?></div>
</div>

<?php if ($errors): ?>
  <div class="alert alert-danger">
    <ul class="mb-0 ps-3">
      <?php foreach ($errors as $err): ?>
        <li><?= e($err) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<?php if (!$materials): ?>
  <div class="card shadow-sm"><div class="card-body">
    No materials yet. <a href="<?= e(url('material_form.php')) ?>">Add your first material</a> to begin.
  </div></div>
<?php else: ?>

<form method="post" id="count-form" autocomplete="off">
  <?= csrf_field() ?>

  <div class="card shadow-sm">
    <div class="card-body">
      <div class="table-responsive">
        <table class="table align-middle mb-0">
          <thead>
            <tr>
              <th>Material</th>
              <th class="text-end">System says</th>
              <th style="width: 190px;">Left now (counted)</th>
              <th>What will be saved</th>
            </tr>
          </thead>
          <tbody>
          <?php $currentCat = null; foreach ($materials as $m): ?>
            <?php if ($m['category'] !== $currentCat): $currentCat = $m['category']; ?>
              <tr class="table-light">
                <td colspan="4" class="small fw-semibold text-uppercase text-muted"><?= e($currentCat) ?></td>
              </tr>
            <?php endif; ?>
            <tr>
              <td class="fw-semibold"><?= e($m['name']) ?></td>
              <td class="text-end"><?= e(fmt_qty($m['current_stock'])) ?> <?= e($m['unit']) ?></td>
              <td>
                <div class="input-group">
                  <input type="number" inputmode="decimal" min="0" step="0.001"
                         class="form-control form-control-lg count-input"
                         name="count[<?= (int) $m['id'] ?>]"
                         value="<?= e($posted[(int) $m['id']] ?? '') ?>"
                         data-system="<?= e($m['current_stock']) ?>"
                         data-unit="<?= e($m['unit']) ?>">
                  <span class="input-group-text"><?= e($m['unit']) ?></span>
                </div>
              </td>
              <td class="change-text small"></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="mt-3">
        <label for="note" class="form-label">Note for today (optional)</label>
        <input type="text" class="form-control" id="note" name="note" maxlength="120"
               value="<?= e($note) ?>" placeholder="For example: Sunday rush, extra batch">
      </div>
    </div>
  </div>

  <div class="sticky-bottom bg-white border-top py-3 mt-3 px-3 shadow-sm">
    <button type="submit" class="btn btn-warning btn-lg">
      <i class="bi bi-check-lg"></i> Save stock update
    </button>
    <a class="btn btn-outline-secondary btn-lg" href="<?= e(url('inventory.php')) ?>">Cancel</a>
  </div>
</form>

<script>
// Shows what each typed number means, as you type.
(function () {
  var inputs = document.querySelectorAll('.count-input');

  function clean(n) {
    return String(parseFloat(n.toFixed(3)));
  }

  function update(input) {
    var cell = input.closest('tr').querySelector('.change-text');
    var raw = input.value.trim();
    if (raw === '') { cell.innerHTML = ''; return; }

    var counted = parseFloat(raw);
    var system  = parseFloat(input.dataset.system);
    var unit    = input.dataset.unit;
    if (isNaN(counted)) { cell.innerHTML = ''; return; }

    var diff = Math.round((counted - system) * 1000) / 1000;
    if (diff === 0) {
      cell.innerHTML = '<span class="text-muted">No change</span>';
    } else if (diff < 0) {
      cell.innerHTML = '<span class="text-primary">Used ' + clean(-diff) + ' ' + unit + '</span>';
    } else {
      cell.innerHTML = '<span class="text-warning-emphasis">Higher than expected by ' + clean(diff) + ' ' + unit + '</span>';
    }
  }

  inputs.forEach(function (input, i) {
    update(input);
    input.addEventListener('input', function () { update(input); });
    // Enter moves to the next box instead of submitting the form
    input.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') {
        ev.preventDefault();
        if (inputs[i + 1]) { inputs[i + 1].focus(); }
      }
    });
  });

  document.getElementById('count-form').addEventListener('submit', function (ev) {
    var changes = 0;
    inputs.forEach(function (input) {
      if (input.value.trim() !== '' &&
          Math.round((parseFloat(input.value) - parseFloat(input.dataset.system)) * 1000) !== 0) {
        changes++;
      }
    });
    if (changes === 0) {
      if (!confirm('Nothing has changed from what the system shows. Save anyway?')) { ev.preventDefault(); }
      return;
    }
    if (!confirm('Save ' + changes + ' change(s)? They are recorded in your stock history.')) {
      ev.preventDefault();
    }
  });
})();
</script>

<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
