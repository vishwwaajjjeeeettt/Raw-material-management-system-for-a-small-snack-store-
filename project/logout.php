<?php
// ==========================================================
// logout.php
// Ends the session. Only accepts the POST form from the sidebar button.
// ==========================================================
require __DIR__ . '/includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('index.php');
}
csrf_check();

if (is_logged_in()) {
    audit('logout');
}

// Wipe the session data and the session cookie
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}
session_destroy();

redirect('login.php');
