<?php
// ==========================================================
// reset_data.php
// POST only, from Settings, after the owner's password is confirmed.
//  mode = data    : wipes all shop data. Keeps the login account and shop settings.
//  mode = factory : wipes EVERYTHING, including the login and settings.
//                   The app returns to the first-run setup page, like a new install.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('settings.php');
}
csrf_check();

$pdo     = db();
$factory = ($_POST['mode'] ?? 'data') === 'factory';
$word    = $factory ? 'FACTORY RESET' : 'RESET';

// 1. Confirmation word
if (trim($_POST['confirm_text'] ?? '') !== $word) {
    flash_set('danger', 'Nothing was reset. Please type ' . $word . ' in capital letters to confirm.');
    redirect('settings.php#reset');
}

// 2. Password check
$stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
$stmt->execute([$_SESSION['user_id']]);
$hash = $stmt->fetchColumn();

if (!$hash || !password_verify($_POST['reset_password'] ?? '', $hash)) {
    audit('reset_failed', 'Wrong password entered for ' . ($factory ? 'factory reset' : 'data reset'));
    flash_set('danger', 'Nothing was reset. The password is not correct.');
    redirect('settings.php#reset');
}

// 3. Empty the tables (a data reset keeps the login account and the shop settings)
$keep   = $factory ? [] : ['users', 'settings'];
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

try {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $table) {
        if (in_array($table, $keep, true)) {
            continue;
        }
        // TRUNCATE also restarts the ID numbers from 1
        $pdo->exec('TRUNCATE TABLE `' . str_replace('`', '``', $table) . '`');
    }
} catch (Throwable $ex) {
    error_log('Reset failed: ' . $ex->getMessage());
    flash_set('danger', 'Reset could not be completed. Please try again.');
    redirect('settings.php#reset');
} finally {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
}

if ($factory) {
    // Everything is gone, including the login: end the session and start the first-run setup
    $_SESSION = [];
    session_destroy();
    redirect('setup.php');
}

flash_set('success', 'All data has been cleared. The system is now clean.');
redirect('index.php');
