<?php
// ==========================================================
// material_form.php
// Add a new raw material, or edit one (material_form.php?id=5).
// - Opening stock is recorded ONCE, when the material is added,
//   and saved as an 'opening' stock movement.
// - Stock on an existing material cannot be typed over here.
//   (Stock adjustments with a reason come in the next stage.)
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo     = db();
$id      = (int) ($_GET['id'] ?? 0);
$editing = $id > 0;

$material = null;
if ($editing) {
    $stmt = $pdo->prepare('SELECT * FROM materials WHERE id = ?');
    $stmt->execute([$id]);
    $material = $stmt->fetch();
    if (!$material) {
        flash_set('danger', 'That material was not found.');
        redirect('inventory.php');
    }
}

// Values shown in the form (filled from the database, or from what was just typed)
$form = [
    'name'          => $material['name']          ?? '',
    'category'      => $material['category']      ?? '',
    'unit'          => $material['unit']          ?? 'kg',
    'min_stock'     => $material ? fmt_qty($material['min_stock']) : '',
    'latest_price'  => $material['latest_price']  ?? '',
    'shelf_life'    => isset($material['shelf_life_days']) ? (string) $material['shelf_life_days'] : '',
    'opening_stock' => '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $form['name']          = trim($_POST['name'] ?? '');
    $form['category']      = trim($_POST['category'] ?? '');
    $form['min_stock']     = trim($_POST['min_stock'] ?? '');
    $form['latest_price']  = trim($_POST['latest_price'] ?? '');
    $form['shelf_life']    = trim($_POST['shelf_life'] ?? '');
    if (!$editing) {
        $form['unit']          = $_POST['unit'] ?? '';
        $form['opening_stock'] = trim($_POST['opening_stock'] ?? '');
    }

    // ---- Validation (checked again here on the server) ----
    if ($form['name'] === '' || mb_strlen($form['name']) > 100) {
        $errors[] = 'Material name is required (up to 100 characters).';
    }
    if (mb_strlen($form['category']) > 60) {
        $errors[] = 'Category can be up to 60 characters.';
    }
    if ($form['category'] === '') {
        $form['category'] = 'General';
    }
    if (!$editing && !in_array($form['unit'], UNITS, true)) {
        $errors[] = 'Please choose a unit.';
    }
    if ($form['min_stock'] !== '' && !is_decimal($form['min_stock'], 3)) {
        $errors[] = 'Minimum stock must be a number (up to 3 decimals), for example 5 or 2.5.';
    }
    if ($form['latest_price'] !== '' && !is_decimal((string) $form['latest_price'], 2)) {
        $errors[] = 'Price must be a number (up to 2 decimals), for example 45 or 120.50.';
    }
    if ($form['shelf_life'] !== '' && (!preg_match('/^\d{1,4}$/', $form['shelf_life']) || (int) $form['shelf_life'] < 1)) {
        $errors[] = 'Shelf life must be a whole number of days, for example 2 or 30.';
    }
    if (!$editing && $form['opening_stock'] !== '' && !is_decimal($form['opening_stock'], 3)) {
        $errors[] = 'Opening stock must be a number (up to 3 decimals), for example 10 or 7.5.';
    }

    if (!$errors) {
        $minStock = $form['min_stock'] === '' ? '0' : $form['min_stock'];
        $price    = $form['latest_price'] === '' ? null : (string) $form['latest_price'];
        $opening  = $form['opening_stock'] === '' ? '0' : $form['opening_stock'];
        // Typed shelf life wins. When ADDING with it left blank, known items (pav, bread...) get a
        // sensible default. When EDITING, blank means "no expiry date", so it can always be switched off.
        $shelf    = $form['shelf_life'] !== ''
            ? (int) $form['shelf_life']
            : ($editing ? null : guess_shelf_life($form['name']));
        // Opening stock of a perishable item gets an estimated expiry, counted from today.
        $openingExpiry = $shelf !== null ? date('Y-m-d', strtotime('+' . $shelf . ' days')) : null;

        try {
            $pdo->beginTransaction();

            if ($editing) {
                $stmt = $pdo->prepare(
                    'UPDATE materials SET name = ?, category = ?, min_stock = ?, latest_price = ?, shelf_life_days = ? WHERE id = ?'
                );
                $stmt->execute([$form['name'], $form['category'], $minStock, $price, $shelf, $id]);
                audit('material_edit', 'Edited material #' . $id . ': ' . $form['name']);
                $message = 'Material updated.';
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO materials (name, category, unit, min_stock, latest_price, shelf_life_days)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$form['name'], $form['category'], $form['unit'], $minStock, $price, $shelf]);
                $newId = (int) $pdo->lastInsertId();

                if ((float) $opening > 0) {
                    record_movement($pdo, $newId, 'opening', $opening, $price, 'Opening stock', null, null, null, $openingExpiry);
                }
                audit('material_add', 'Added material #' . $newId . ': ' . $form['name']);
                $message = 'Material added.';
            }

            $pdo->commit();
            flash_set('success', $message);
            redirect('inventory.php');

        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($ex->getCode() === '23000') {
                $errors[] = 'A material with this name already exists.';
            } else {
                error_log('material_form: ' . $ex->getMessage());
                $errors[] = 'Could not save. Please try again.';
            }
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('material_form: ' . $ex->getMessage());
            $errors[] = 'Could not save. Please try again.';
        }
    }
}

// Category suggestions for the category box
$cats = $pdo->query('SELECT DISTINCT category FROM materials ORDER BY category')->fetchAll(PDO::FETCH_COLUMN);
$categorySuggestions = array_unique(array_merge(
    $cats,
    ['Vegetables', 'Flour and Grains', 'Oil', 'Spices', 'Bakery', 'Packaging']
));

$pageTitle  = $editing ? 'Edit material' : 'Add material';
$activePage = 'inventory';
require __DIR__ . '/includes/header.php';
?>

<div class="card shadow-sm" style="max-width: 680px;">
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

      <div class="mb-3">
        <label for="name" class="form-label">Material name</label>
        <input type="text" class="form-control" id="name" name="name"
               value="<?= e($form['name']) ?>" maxlength="100" required autofocus>
      </div>

      <div class="row">
        <div class="col-md-6 mb-3">
          <label for="category" class="form-label">Category</label>
          <input type="text" class="form-control" id="category" name="category"
                 value="<?= e($form['category']) ?>" maxlength="60" list="category-list">
          <datalist id="category-list">
            <?php foreach ($categorySuggestions as $c): ?>
              <option value="<?= e($c) ?>">
            <?php endforeach; ?>
          </datalist>
        </div>

        <div class="col-md-6 mb-3">
          <label for="unit" class="form-label">Unit of measurement</label>
          <?php if ($editing): ?>
            <input type="text" class="form-control" id="unit" value="<?= e($form['unit']) ?>" disabled>
            <div class="form-text">The unit cannot be changed after the material is created.</div>
          <?php else: ?>
            <select class="form-select" id="unit" name="unit" required>
              <?php foreach (UNITS as $u): ?>
                <option value="<?= e($u) ?>" <?= $form['unit'] === $u ? 'selected' : '' ?>><?= e($u) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="form-text">Choose carefully. Recipes and purchases will use this same unit.</div>
          <?php endif; ?>
        </div>
      </div>

      <div class="row">
        <div class="col-md-6 mb-3">
          <label for="min_stock" class="form-label">Minimum stock (low-stock alert level)</label>
          <input type="number" class="form-control" id="min_stock" name="min_stock"
                 value="<?= e($form['min_stock']) ?>" min="0" step="0.001" placeholder="0">
        </div>

        <div class="col-md-6 mb-3">
          <label for="latest_price" class="form-label">Price per unit (&#8377;), optional</label>
          <input type="number" class="form-control" id="latest_price" name="latest_price"
                 value="<?= e($form['latest_price']) ?>" min="0" step="0.01">
          <div class="form-text">Used for estimated stock value. Purchases will update it later.</div>
        </div>
      </div>

      <div class="mb-3" style="max-width: 320px;">
        <label for="shelf_life" class="form-label">Shelf life in days (optional)</label>
        <input type="number" class="form-control" id="shelf_life" name="shelf_life"
               value="<?= e($form['shelf_life']) ?>" min="1" step="1"
               placeholder="<?= $editing ? 'No expiry date' : 'Auto for pav, bread, milk...' ?>">
        <div class="form-text">
          Fills the expiry date when you record a purchase (you can change it there).
          Leave empty for items that do not spoil quickly.
        </div>
      </div>

      <?php if ($editing): ?>
        <div class="mb-3">
          <label class="form-label">Current stock</label>
          <input type="text" class="form-control"
                 value="<?= e(fmt_qty($material['current_stock'])) ?> <?= e($material['unit']) ?>" disabled>
          <div class="form-text">
            Stock cannot be typed over. It changes through purchases, consumption and recorded adjustments.
          </div>
        </div>
      <?php else: ?>
        <div class="mb-3">
          <label for="opening_stock" class="form-label">Opening stock (what you have right now)</label>
          <input type="number" class="form-control" id="opening_stock" name="opening_stock"
                 value="<?= e($form['opening_stock']) ?>" min="0" step="0.001" placeholder="0">
          <div class="form-text">Count it today and enter it once. It is saved as the first stock record.</div>
        </div>
      <?php endif; ?>

      <div class="d-flex gap-2">
        <button type="submit" class="btn btn-warning"><?= $editing ? 'Save changes' : 'Add material' ?></button>
        <a class="btn btn-outline-secondary" href="<?= e(url('inventory.php')) ?>">Cancel</a>
      </div>
    </form>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
