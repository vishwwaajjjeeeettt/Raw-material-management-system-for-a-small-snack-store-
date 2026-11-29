<?php
// ==========================================================
// settings.php
// Shop name, expiry warning days, change password, and download a backup.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/stock.php';
require_login();

$pdo = db();

$shopErrors = [];
$pwErrors   = [];

$shop = [
    'shop_name'        => shop_name(),
    'expiry_warn_days' => (string) expiry_warn_days(),
    'text_size'        => setting('text_size', 'normal'),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $section = $_POST['section'] ?? '';

    // ---------------- Shop settings ----------------
    if ($section === 'shop') {
        $shop['shop_name']        = trim($_POST['shop_name'] ?? '');
        $shop['expiry_warn_days'] = trim($_POST['expiry_warn_days'] ?? '');
        $shop['text_size']        = ($_POST['text_size'] ?? '') === 'large' ? 'large' : 'normal';

        if ($shop['shop_name'] === '' || mb_strlen($shop['shop_name']) > 60) {
            $shopErrors[] = 'Shop name is required (up to 60 characters).';
        }
        if (!preg_match('/^\d{1,2}$/', $shop['expiry_warn_days']) || (int) $shop['expiry_warn_days'] > 14) {
            $shopErrors[] = 'Expiry warning days must be a whole number from 0 to 14.';
        }
        if (!$shopErrors) {
            set_setting('shop_name', $shop['shop_name']);
            set_setting('expiry_warn_days', (string) (int) $shop['expiry_warn_days']);
            set_setting('text_size', $shop['text_size']);
            audit('settings_shop', 'Shop name: ' . $shop['shop_name'] . ', expiry warning: ' . (int) $shop['expiry_warn_days'] . ' days');
            flash_set('success', 'Settings saved.');
            redirect('settings.php');
        }
    }

    // ---------------- Change password ----------------
    if ($section === 'password') {
        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$_SESSION['user_id']]);
        $hash = $stmt->fetchColumn();

        if (!$hash || !password_verify($current, $hash)) {
            $pwErrors[] = 'Your current password is not correct.';
        }
        if (strlen($new) < 8) {
            $pwErrors[] = 'The new password must be at least 8 characters.';
        }
        if ($new !== $confirm) {
            $pwErrors[] = 'The two new passwords do not match.';
        }
        if ($new !== '' && $new === $current) {
            $pwErrors[] = 'The new password must be different from the current one.';
        }
        if (!$pwErrors) {
            $stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $stmt->execute([password_hash($new, PASSWORD_DEFAULT), $_SESSION['user_id']]);
            session_regenerate_id(true);
            audit('password_change', 'Password changed');
            flash_set('success', 'Password changed.');
            redirect('settings.php');
        }
    }
}

$offlineReady = vendor_ready();

// ---- Last backup ----
$last     = $pdo->query("SELECT MAX(created_at) FROM audit_log WHERE action = 'backup'")->fetchColumn();
$lastText = 'No backup has been downloaded yet.';
if ($last) {
    $days = (int) floor((strtotime('today') - strtotime(date('Y-m-d', strtotime($last)))) / 86400);
    $lastText = 'Last backup: ' . ($days === 0 ? 'today' : ($days === 1 ? 'yesterday' : $days . ' days ago'))
              . ' at ' . date('h:i A', strtotime($last)) . '.';
}

$pageTitle  = 'Settings';
$activePage = 'settings';
require __DIR__ . '/includes/header.php';
?>

<div class="row g-3">

  <!-- Shop -->
  <div class="col-lg-6">
    <div class="card shadow-sm h-100"><div class="card-body">
      <h2 class="h6 mb-3">Shop</h2>

      <?php if ($shopErrors): ?>
        <div class="alert alert-danger"><ul class="mb-0 ps-3">
          <?php foreach ($shopErrors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
        </ul></div>
      <?php endif; ?>

      <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="shop">

        <div class="mb-3">
          <label class="form-label" for="shop_name">Shop name</label>
          <input type="text" class="form-control" id="shop_name" name="shop_name" maxlength="60"
                 value="<?= e($shop['shop_name']) ?>" required>
          <div class="form-text">Shown in the sidebar and on the login page.</div>
        </div>

        <div class="mb-3" style="max-width: 240px;">
          <label class="form-label" for="expiry_warn_days">Warn before expiry (days)</label>
          <input type="number" class="form-control" id="expiry_warn_days" name="expiry_warn_days"
                 min="0" max="14" step="1" value="<?= e($shop['expiry_warn_days']) ?>" required>
          <div class="form-text">A batch is flagged this many days before it expires. 0 = only when expired.</div>
        </div>

        <div class="mb-3" style="max-width: 240px;">
          <label class="form-label" for="text_size">Text size</label>
          <select class="form-select" id="text_size" name="text_size">
            <option value="normal" <?= $shop['text_size'] !== 'large' ? 'selected' : '' ?>>Normal</option>
            <option value="large"  <?= $shop['text_size'] === 'large' ? 'selected' : '' ?>>Large (easier to read)</option>
          </select>
        </div>

        <button type="submit" class="btn btn-warning">Save settings</button>
      </form>
    </div></div>
  </div>

  <!-- Password -->
  <div class="col-lg-6">
    <div class="card shadow-sm h-100"><div class="card-body">
      <h2 class="h6 mb-3">Change password</h2>

      <?php if ($pwErrors): ?>
        <div class="alert alert-danger"><ul class="mb-0 ps-3">
          <?php foreach ($pwErrors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
        </ul></div>
      <?php endif; ?>

      <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="password">

        <div class="mb-3">
          <label class="form-label" for="current_password">Current password</label>
          <input type="password" class="form-control" id="current_password" name="current_password" required>
        </div>
        <div class="mb-3">
          <label class="form-label" for="new_password">New password</label>
          <input type="password" class="form-control" id="new_password" name="new_password" minlength="8" required>
          <div class="form-text">At least 8 characters.</div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="confirm_password">Confirm new password</label>
          <input type="password" class="form-control" id="confirm_password" name="confirm_password" minlength="8" required>
        </div>

        <button type="submit" class="btn btn-warning">Change password</button>
      </form>
    </div></div>
  </div>

  <!-- Offline mode -->
  <div class="col-12">
    <div class="card shadow-sm"><div class="card-body">
      <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
        <h2 class="h6 mb-0">Work without internet</h2>
        <?php if ($offlineReady): ?>
          <span class="badge text-bg-success"><i class="bi bi-check-circle"></i> Ready: works offline</span>
        <?php else: ?>
          <span class="badge text-bg-warning"><i class="bi bi-wifi"></i> Needs internet for styles</span>
        <?php endif; ?>
      </div>
      <p class="text-muted small mb-3">
        The look of the pages (Bootstrap and icons) can be saved inside the project once.
        After that the shop does not need internet to use the system.
      </p>
      <?php if (!$offlineReady): ?>
        <form method="post" action="<?= e(url('install_assets.php')) ?>">
          <?= csrf_field() ?>
          <button type="submit" class="btn btn-dark"><i class="bi bi-cloud-download"></i> Download files now</button>
          <span class="small text-muted ms-2">Needs internet only for this step (about 2 MB).</span>
        </form>
        <details class="mt-3 small text-muted">
          <summary>If the button does not work: do it by hand</summary>
          <p class="mt-2 mb-1">Open each link in a browser, save the file, and put it in the folder shown inside your project:</p>
          <ul class="mb-0">
            <?php foreach (VENDOR_FILES as $rel => $cdn): ?>
              <li><a href="<?= e($cdn) ?>" target="_blank" rel="noopener"><?= e(basename($rel)) ?></a>
                  &rarr; <code><?= e(dirname($rel)) ?>/</code></li>
            <?php endforeach; ?>
          </ul>
        </details>
      <?php endif; ?>
    </div></div>
  </div>

  <!-- Backup -->
  <div class="col-12">
    <div class="card shadow-sm"><div class="card-body">
      <h2 class="h6 mb-2">Backup</h2>
      <p class="text-muted small mb-2">
        Downloads a copy of all your data as one file. Keep it somewhere safe, such as a pen drive or your email.
        Download one regularly, for example every Sunday.
      </p>
      <p class="small mb-3"><?= e($lastText) ?></p>
      <form method="post" action="<?= e(url('backup.php')) ?>" data-no-lock>
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-outline-dark"><i class="bi bi-download"></i> Download backup</button>
      </form>
      <details class="mt-3 small text-muted">
        <summary>How to restore a backup</summary>
        <ol class="mt-2 mb-0">
          <li>Open phpMyAdmin and click <strong>vada_inventory</strong> on the left.</li>
          <li>Open the <strong>Import</strong> tab, choose the backup file, and click <strong>Import</strong>.</li>
        </ol>
      </details>
    </div></div>
  </div>

  <!-- Reset all data -->
  <div class="col-12" id="reset">
    <div class="card shadow-sm border-danger"><div class="card-body">
      <h2 class="h6 mb-2 text-danger"><i class="bi bi-exclamation-triangle"></i> Reset all data</h2>
      <p class="text-muted small mb-2">
        Deletes <strong>everything you entered</strong>: suppliers, materials, purchases, stock, products, recipes,
        production records and the activity history. Your login and shop settings are kept.
        Use this to start fresh, for example before showing the system to someone.
        <strong>This cannot be undone.</strong> Download a backup first if you may need the data again.
      </p>
      <form method="post" action="<?= e(url('reset_data.php')) ?>" autocomplete="off"
            onsubmit="return confirm('This will permanently delete ALL data. Continue?');">
        <?= csrf_field() ?>
        <input type="hidden" name="mode" value="data">
        <div class="row g-2 align-items-end">
          <div class="col-md-4">
            <label class="form-label" for="reset_password">Your password</label>
            <input type="password" class="form-control" id="reset_password" name="reset_password" required>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="confirm_text">Type <code>RESET</code> to confirm</label>
            <input type="text" class="form-control" id="confirm_text" name="confirm_text" required>
          </div>
          <div class="col-md-4">
            <button type="submit" class="btn btn-danger"><i class="bi bi-trash"></i> Reset all data</button>
          </div>
        </div>
      </form>
      <hr class="my-4">

      <h2 class="h6 mb-2 text-danger"><i class="bi bi-radioactive"></i> Factory reset (like a new install)</h2>
      <p class="text-muted small mb-2">
        Deletes <strong>everything</strong>, including your login, your password and the shop settings.
        The system goes back to the first-run page where a new owner account is created, exactly like a fresh install.
        <strong>This cannot be undone.</strong> Download a backup first if you may need anything again.
      </p>
      <form method="post" action="<?= e(url('reset_data.php')) ?>" autocomplete="off"
            onsubmit="return confirm('FACTORY RESET: everything, including your login, will be permanently deleted. Continue?');">
        <?= csrf_field() ?>
        <input type="hidden" name="mode" value="factory">
        <div class="row g-2 align-items-end">
          <div class="col-md-4">
            <label class="form-label" for="factory_password">Your password</label>
            <input type="password" class="form-control" id="factory_password" name="reset_password" required>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="factory_text">Type <code>FACTORY RESET</code> to confirm</label>
            <input type="text" class="form-control" id="factory_text" name="confirm_text" required>
          </div>
          <div class="col-md-4">
            <button type="submit" class="btn btn-danger"><i class="bi bi-arrow-counterclockwise"></i> Factory reset</button>
          </div>
        </div>
      </form>
    </div></div>
  </div>

</div>

<?php require __DIR__ . '/includes/footer.php'; ?>