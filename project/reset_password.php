<?php
// ==========================================================
// reset_password.php
// For the person who installed the system (NOT linked from any menu).
// Sets a new login password when the owner has forgotten theirs.
//
// Safety rules:
//  1. Works only on the shop computer itself (localhost). Other devices are refused.
//  2. Needs the MySQL password from config/config.php. If no MySQL password is set,
//     the page refuses to work (set one first, see the owner's guide).
//  3. After 5 wrong tries it locks for 15 minutes.
//  4. Everything is written to the audit log. Stock data is never touched.
// ==========================================================
require __DIR__ . '/includes/auth.php';

$ip = client_ip();
if (!in_array($ip, ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('This page only works on the shop computer itself. Open it there as http://localhost/'
        . ltrim(BASE_URL, '/') . '/reset_password.php');
}
if (!users_exist()) {
    redirect('setup.php');
}

$pdo    = db();
$users  = $pdo->query('SELECT id, username, full_name FROM users ORDER BY id')->fetchAll();
$errors = [];

$noDbPassword = (DB_PASS === '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$noDbPassword) {
    csrf_check();

    // Locked after 5 wrong MySQL passwords in 15 minutes
    $stmt = $pdo->query(
        "SELECT COUNT(*) FROM audit_log
         WHERE action = 'reset_failed' AND created_at > (NOW() - INTERVAL 15 MINUTE)"
    );
    $failures = (int) $stmt->fetchColumn();

    $dbPass  = $_POST['db_password'] ?? '';
    $userId  = (int) ($_POST['user_id'] ?? 0);
    $new     = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if ($failures >= 5) {
        $errors[] = 'Too many wrong tries. Please wait 15 minutes.';
    } elseif (!hash_equals(DB_PASS, $dbPass)) {
        audit('reset_failed', 'Wrong MySQL password on the reset page');
        $errors[] = 'The MySQL password is not correct.';
    } else {
        $stmt = $pdo->prepare('SELECT username FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $username = $stmt->fetchColumn();

        if ($username === false) {
            $errors[] = 'Please choose the account.';
        }
        if (strlen($new) < 8) {
            $errors[] = 'The new password must be at least 8 characters.';
        }
        if ($new !== $confirm) {
            $errors[] = 'The two new passwords do not match.';
        }

        if (!$errors) {
            $stmt = $pdo->prepare('UPDATE users SET password_hash = ?, is_active = 1 WHERE id = ?');
            $stmt->execute([password_hash($new, PASSWORD_DEFAULT), $userId]);

            // Lift a "too many failed logins" lock, but keep the records
            $pdo->exec(
                "UPDATE audit_log SET action = 'login_failed_cleared'
                 WHERE action = 'login_failed' AND created_at > (NOW() - INTERVAL 15 MINUTE)"
            );

            audit('password_reset', 'Password reset for ' . $username . ' from the shop computer');
            flash_set('success', 'Password changed for ' . $username . '. Please log in.');
            redirect('login.php');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Reset password - <?= e(shop_name()) ?></title>
  <?= asset_head() ?>
</head>
<body>
<div class="auth-wrap">
  <div class="card shadow-sm auth-card">
    <div class="card-body p-4">
      <div class="text-center mb-3">
        <span class="brand-mark mb-2"><i class="bi bi-key-fill"></i></span>
        <h1 class="h4 mb-1">Reset login password</h1>
        <p class="text-muted small mb-0">For the person who installed the system.</p>
      </div>

      <?php if ($noDbPassword): ?>
        <div class="alert alert-warning">
          This page is switched off because no MySQL password is set. Set one first, then put it in
          <code>config/config.php</code>. After that, this page works.
        </div>
      <?php else: ?>

        <?php if ($errors): ?>
          <div class="alert alert-danger">
            <ul class="mb-0 ps-3">
              <?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
          <?= csrf_field() ?>

          <div class="mb-3">
            <label class="form-label" for="db_password">MySQL password</label>
            <input type="password" class="form-control" id="db_password" name="db_password" required autofocus>
            <div class="form-text">The same one saved in <code>config/config.php</code>.</div>
          </div>

          <div class="mb-3">
            <label class="form-label" for="user_id">Account</label>
            <select class="form-select" id="user_id" name="user_id" required>
              <?php foreach ($users as $u): ?>
                <option value="<?= (int) $u['id'] ?>"><?= e($u['full_name']) ?> (<?= e($u['username']) ?>)</option>
              <?php endforeach; ?>
            </select>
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

          <button type="submit" class="btn btn-warning btn-lg w-100">Set new password</button>
        </form>
      <?php endif; ?>

      <div class="text-center mt-3">
        <a class="small" href="<?= e(url('login.php')) ?>">Back to login</a>
      </div>
    </div>
  </div>
</div>
</body>
</html>
