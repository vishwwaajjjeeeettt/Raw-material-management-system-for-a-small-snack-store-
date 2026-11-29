<?php
// ==========================================================
// setup.php
// First-run page: the owner creates their own login.
// Once an account exists this page redirects to the login page.
// ==========================================================
require __DIR__ . '/includes/auth.php';

if (users_exist()) {
    redirect('login.php');
}

$errors   = [];
$fullName = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $fullName = trim($_POST['full_name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['confirm_password'] ?? '';

    // ---- Validation (done again on the server even if the browser checked) ----
    if ($fullName === '' || mb_strlen($fullName) > 100) {
        $errors[] = 'Please enter your name (up to 100 characters).';
    }
    if (!preg_match('/^[A-Za-z0-9_.]{3,50}$/', $username)) {
        $errors[] = 'Username must be 3 to 50 characters: letters, numbers, dot or underscore only.';
    }
    if (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters.';
    }
    if ($password !== $confirm) {
        $errors[] = 'The two passwords do not match.';
    }

    if (!$errors) {
        $stmt = db()->prepare(
            'INSERT INTO users (username, password_hash, full_name) VALUES (?, ?, ?)'
        );
        $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $fullName]);

        audit('setup_admin', 'Admin account created: ' . $username);
        flash_set('success', 'Account created. Please log in.');
        redirect('login.php');
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>First-time Setup - <?= e(shop_name()) ?></title>
  <?= asset_head() ?>
</head>
<body>
<div class="auth-wrap">
  <div class="card shadow-sm auth-card">
    <div class="card-body p-4">
      <div class="text-center mb-3">
        <span class="brand-mark mb-2"><i class="bi bi-basket2-fill"></i></span>
        <h1 class="h4 mb-1"><?= e(shop_name()) ?></h1>
      </div>
      <p class="text-muted text-center">First-time setup: create the owner account.</p>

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
          <label for="full_name" class="form-label">Your name</label>
          <input type="text" class="form-control" id="full_name" name="full_name"
                 value="<?= e($fullName) ?>" maxlength="100" required>
        </div>

        <div class="mb-3">
          <label for="username" class="form-label">Username</label>
          <input type="text" class="form-control" id="username" name="username"
                 value="<?= e($username) ?>" pattern="[A-Za-z0-9_.]{3,50}" maxlength="50" required>
          <div class="form-text">Letters, numbers, dot or underscore.</div>
        </div>

        <div class="mb-3">
          <label for="password" class="form-label">Password</label>
          <input type="password" class="form-control" id="password" name="password"
                 minlength="8" required>
          <div class="form-text">At least 8 characters. Write it down somewhere safe.</div>
        </div>

        <div class="mb-3">
          <label for="confirm_password" class="form-label">Confirm password</label>
          <input type="password" class="form-control" id="confirm_password" name="confirm_password"
                 minlength="8" required>
        </div>

        <button type="submit" class="btn btn-warning btn-lg w-100">Create account</button>
      </form>
    </div>
  </div>
</div>
</body>
</html>
