<?php
// ==========================================================
// login.php
// Owner login. Uses password_verify() against the stored hash.
// After 5 failed attempts from the same computer, login is blocked for 15 minutes.
// ==========================================================
require __DIR__ . '/includes/auth.php';

if (!users_exist()) {
    redirect('setup.php');
}
if (is_logged_in()) {
    redirect('index.php');
}

$error    = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    // How many failed logins from this computer in the last 15 minutes?
    $stmt = db()->prepare(
        "SELECT COUNT(*) FROM audit_log
         WHERE action = 'login_failed' AND ip_address = ?
           AND created_at > (NOW() - INTERVAL 15 MINUTE)"
    );
    $stmt->execute([client_ip()]);
    $failures = (int) $stmt->fetchColumn();

    if ($failures >= MAX_LOGIN_FAILURES) {
        $error = 'Too many failed attempts. Please wait 15 minutes and try again.';
    } else {
        $stmt = db()->prepare(
            'SELECT id, password_hash, full_name, is_active FROM users WHERE username = ? LIMIT 1'
        );
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if ($user && $user['is_active'] && password_verify($password, $user['password_hash'])) {
            // Success: new session id stops "session fixation" attacks
            session_regenerate_id(true);
            $_SESSION['user_id']       = (int) $user['id'];
            $_SESSION['user_name']     = $user['full_name'];
            $_SESSION['last_activity'] = time();

            audit('login_success');
            redirect('index.php');
        }

        audit('login_failed', 'Username tried: ' . mb_substr($username, 0, 60));
        $error = 'Wrong username or password.';
    }
}

$flash = flash_get();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Login - <?= e(shop_name()) ?></title>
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
      <p class="text-muted text-center">Please log in to continue.</p>

      <?php if ($flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['msg']) ?></div>
      <?php endif; ?>

      <?php if ($error): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
      <?php endif; ?>

      <form method="post" autocomplete="off">
        <?= csrf_field() ?>

        <div class="mb-3">
          <label for="username" class="form-label">Username</label>
          <input type="text" class="form-control" id="username" name="username"
                 value="<?= e($username) ?>" maxlength="50" required autofocus>
        </div>

        <div class="mb-3">
          <label for="password" class="form-label">Password</label>
          <input type="password" class="form-control" id="password" name="password" required>
        </div>

        <button type="submit" class="btn btn-warning btn-lg w-100">Log in</button>
      </form>
    </div>
  </div>
</div>
</body>
</html>
