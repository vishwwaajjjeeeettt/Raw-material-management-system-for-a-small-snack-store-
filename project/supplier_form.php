<?php
// ==========================================================
// supplier_form.php
// Add a new supplier, or edit one (supplier_form.php?id=3).
// Also choose which materials this supplier provides.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo     = db();
$id      = (int) ($_GET['id'] ?? 0);
$editing = $id > 0;

$supplier = null;
if ($editing) {
    $stmt = $pdo->prepare('SELECT * FROM suppliers WHERE id = ?');
    $stmt->execute([$id]);
    $supplier = $stmt->fetch();
    if (!$supplier) {
        flash_set('danger', 'That supplier was not found.');
        redirect('suppliers.php');
    }
}

$materials = $pdo->query(
    'SELECT id, name, category, unit FROM materials WHERE is_active = 1 ORDER BY category, name'
)->fetchAll();
$validMaterialIds = array_map(static fn($m) => (int) $m['id'], $materials);

// Materials this supplier already provides
$selected = [];
if ($editing) {
    $stmt = $pdo->prepare('SELECT material_id FROM supplier_materials WHERE supplier_id = ?');
    $stmt->execute([$id]);
    $selected = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

$form = [
    'name'    => $supplier['name']    ?? '',
    'phone'   => $supplier['phone']   ?? '',
    'address' => $supplier['address'] ?? '',
    'notes'   => $supplier['notes']   ?? '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $form['name']    = trim($_POST['name'] ?? '');
    $form['phone']   = trim($_POST['phone'] ?? '');
    $form['address'] = trim($_POST['address'] ?? '');
    $form['notes']   = trim($_POST['notes'] ?? '');

    $picked   = array_map('intval', (array) ($_POST['materials'] ?? []));
    $selected = array_values(array_unique(array_intersect($picked, $validMaterialIds)));

    // ---- Validation (checked again here on the server) ----
    if ($form['name'] === '' || mb_strlen($form['name']) > 120) {
        $errors[] = 'Supplier name is required (up to 120 characters).';
    }
    if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $form['phone'])) {
        $errors[] = 'Please enter a phone number (7 to 20 characters: digits, spaces, + or -).';
    }
    if (mb_strlen($form['address']) > 255) {
        $errors[] = 'Address can be up to 255 characters.';
    }
    if (mb_strlen($form['notes']) > 1000) {
        $errors[] = 'Notes can be up to 1000 characters.';
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            $address = $form['address'] !== '' ? $form['address'] : null;
            $notes   = $form['notes'] !== '' ? $form['notes'] : null;

            if ($editing) {
                $stmt = $pdo->prepare(
                    'UPDATE suppliers SET name = ?, phone = ?, address = ?, notes = ? WHERE id = ?'
                );
                $stmt->execute([$form['name'], $form['phone'], $address, $notes, $id]);
                $supplierId = $id;
                audit('supplier_edit', 'Edited supplier #' . $id . ': ' . $form['name']);
                $message = 'Supplier updated.';
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO suppliers (name, phone, address, notes) VALUES (?, ?, ?, ?)'
                );
                $stmt->execute([$form['name'], $form['phone'], $address, $notes]);
                $supplierId = (int) $pdo->lastInsertId();
                audit('supplier_add', 'Added supplier #' . $supplierId . ': ' . $form['name']);
                $message = 'Supplier added.';
            }

            // Replace the list of materials this supplier provides.
            // (Inactive materials already linked are kept, so nothing is lost silently.)
            $keepInactive = [];
            if ($editing) {
                $stmt = $pdo->prepare(
                    'SELECT sm.material_id FROM supplier_materials sm
                     JOIN materials m ON m.id = sm.material_id
                     WHERE sm.supplier_id = ? AND m.is_active = 0'
                );
                $stmt->execute([$supplierId]);
                $keepInactive = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            }
            $pdo->prepare('DELETE FROM supplier_materials WHERE supplier_id = ?')->execute([$supplierId]);
            $link = $pdo->prepare('INSERT INTO supplier_materials (supplier_id, material_id) VALUES (?, ?)');
            foreach (array_unique(array_merge($selected, $keepInactive)) as $mid) {
                $link->execute([$supplierId, $mid]);
            }

            $pdo->commit();
            flash_set('success', $message);
            redirect('suppliers.php');

        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($ex->getCode() === '23000') {
                $errors[] = 'A supplier with this name already exists.';
            } else {
                error_log('supplier_form: ' . $ex->getMessage());
                $errors[] = 'Could not save. Please try again.';
            }
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('supplier_form: ' . $ex->getMessage());
            $errors[] = 'Could not save. Please try again.';
        }
    }
}

$pageTitle  = $editing ? 'Edit supplier' : 'Add supplier';
$activePage = 'suppliers';
require __DIR__ . '/includes/header.php';
?>

<div class="card shadow-sm" style="max-width: 760px;">
  <div class="card-body">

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

      <div class="row">
        <div class="col-md-7 mb-3">
          <label for="name" class="form-label">Supplier name</label>
          <input type="text" class="form-control" id="name" name="name"
                 value="<?= e($form['name']) ?>" maxlength="120" required autofocus>
        </div>
        <div class="col-md-5 mb-3">
          <label for="phone" class="form-label">Phone</label>
          <input type="tel" class="form-control" id="phone" name="phone"
                 value="<?= e($form['phone']) ?>" maxlength="20" required>
        </div>
      </div>

      <div class="mb-3">
        <label for="address" class="form-label">Address / shop location (optional)</label>
        <input type="text" class="form-control" id="address" name="address"
               value="<?= e($form['address']) ?>" maxlength="255">
      </div>

      <div class="mb-3">
        <label for="notes" class="form-label">Notes (optional)</label>
        <textarea class="form-control" id="notes" name="notes" rows="2" maxlength="1000"
                  placeholder="For example: delivers before 7 AM, pay weekly"><?= e($form['notes']) ?></textarea>
      </div>

      <div class="mb-3">
        <label class="form-label">What does this supplier provide? (optional)</label>
        <?php if (!$materials): ?>
          <div class="form-text">No materials yet. Add materials first, then come back and tick them here.</div>
        <?php else: ?>
          <div class="border rounded p-2" style="max-height: 260px; overflow-y: auto;">
            <?php $cat = null; foreach ($materials as $m): ?>
              <?php if ($m['category'] !== $cat): $cat = $m['category']; ?>
                <div class="small fw-semibold text-uppercase text-muted mt-2"><?= e($cat) ?></div>
              <?php endif; ?>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="materials[]"
                       id="mat<?= (int) $m['id'] ?>" value="<?= (int) $m['id'] ?>"
                       <?= in_array((int) $m['id'], $selected, true) ? 'checked' : '' ?>>
                <label class="form-check-label" for="mat<?= (int) $m['id'] ?>">
                  <?= e($m['name']) ?> <span class="text-muted small">(<?= e($m['unit']) ?>)</span>
                </label>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <div class="d-flex gap-2">
        <button type="submit" class="btn btn-warning"><?= $editing ? 'Save changes' : 'Add supplier' ?></button>
        <a class="btn btn-outline-secondary" href="<?= e(url('suppliers.php')) ?>">Cancel</a>
      </div>
    </form>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
