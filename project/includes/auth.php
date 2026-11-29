<?php
// ==========================================================
// includes/auth.php
// Include this at the top of EVERY page.
// It loads the config, starts a safe session and provides helper functions.
// ==========================================================
require_once __DIR__ . '/../config/config.php';

// ---- Base URL: works whatever the project folder is called ----
// (all pages live in the project's main folder)
$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
define('BASE_URL', $scriptDir === '/' ? '' : rtrim($scriptDir, '/'));

// ---- Basic security headers ----
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');

// ---- Session ----
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    session_name('vada_session');
    session_set_cookie_params([
        'lifetime' => 0,                       // ends when the browser closes
        'path'     => BASE_URL === '' ? '/' : BASE_URL,
        'httponly' => true,                    // JavaScript cannot read the cookie
        'samesite' => 'Lax',
    ]);
    session_start();
}

const SESSION_TIMEOUT = 8 * 60 * 60;           // log out after 8 hours of no activity
const MAX_LOGIN_FAILURES = 5;                  // per IP, per 15 minutes

// ---------- Small helpers ----------

/** Escape text before printing it in HTML (prevents XSS). */
function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Build a link inside the project, e.g. url('login.php'). */
function url(string $path = ''): string
{
    return BASE_URL . '/' . ltrim($path, '/');
}

function redirect(string $path): void
{
    header('Location: ' . url($path));
    exit;
}

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

// ---------- Settings (stored in the settings table) ----------

/** Read one setting. Never fails: returns $default if the table or key is missing. */
function setting(string $key, ?string $default = null): ?string
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach (db()->query('SELECT setting_key, setting_value FROM settings') as $row) {
                $cache[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Throwable $ex) {
            // settings table missing: fall back to defaults
        }
    }
    return array_key_exists($key, $cache) && $cache[$key] !== null ? $cache[$key] : $default;
}

function set_setting(string $key, string $value): void
{
    $stmt = db()->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $stmt->execute([$key, $value]);
}

/** The shop name shown in the sidebar and on the login page. */
function shop_name(): string
{
    return setting('shop_name', APP_NAME);
}

// ---------- Offline assets (Bootstrap + icons) ----------
// Files saved in assets/vendor/ are used when they are all present.
// Otherwise the pages fall back to the internet (CDN) so nothing breaks.
// Settings > "Work without internet" downloads them once.

const VENDOR_FILES = [
    'assets/vendor/bootstrap/bootstrap.min.css'
        => 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css',
    'assets/vendor/bootstrap/bootstrap.bundle.min.js'
        => 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js',
    'assets/vendor/bootstrap-icons/bootstrap-icons.min.css'
        => 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css',
    'assets/vendor/bootstrap-icons/fonts/bootstrap-icons.woff2'
        => 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/fonts/bootstrap-icons.woff2',
    'assets/vendor/bootstrap-icons/fonts/bootstrap-icons.woff'
        => 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/fonts/bootstrap-icons.woff',
];

/** True when every Bootstrap file is saved inside the project. */
function vendor_ready(): bool
{
    foreach (array_keys(VENDOR_FILES) as $rel) {
        $full = __DIR__ . '/../' . $rel;
        if (!is_file($full) || filesize($full) < 1000) {
            return false;
        }
    }
    return true;
}

/** <link> tags for Bootstrap, the icons and the app's own style.css. */
function asset_head(): string
{
    $v = '?v=' . (is_file(__DIR__ . '/../assets/css/style.css') ? filemtime(__DIR__ . '/../assets/css/style.css') : 1);
    if (vendor_ready()) {
        $html = '<link href="' . e(url('assets/vendor/bootstrap/bootstrap.min.css')) . '" rel="stylesheet">' . "\n"
              . '  <link href="' . e(url('assets/vendor/bootstrap-icons/bootstrap-icons.min.css')) . '" rel="stylesheet">';
    } else {
        $html = '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">' . "\n"
              . '  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">';
    }
    // Apply the saved light/dark choice before the page paints (no white flash)
    $theme = "\n" . '  <script>try{var t=localStorage.getItem("vada_theme");'
           . 'if(t==="dark"||t==="light"){document.documentElement.setAttribute("data-bs-theme",t);}}catch(e){}</script>';
    return $html . "\n" . '  <link href="' . e(url('assets/css/style.css')) . $v . '" rel="stylesheet">' . $theme;
}

/** <script> tag for Bootstrap's JavaScript. */
function asset_script(): string
{
    $src = vendor_ready()
        ? url('assets/vendor/bootstrap/bootstrap.bundle.min.js')
        : 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js';
    return '<script src="' . e($src) . '"></script>';
}

// ---------- Flash messages (one-time messages shown after a redirect) ----------

function flash_set(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $message];
}

function flash_get(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}

// ---------- CSRF protection (stops forged form submissions) ----------

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['csrf_token'] ?? '';
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $sent)) {
        http_response_code(400);
        exit('Invalid request. Please go back, refresh the page and try again.');
    }
}

// ---------- Audit log ----------

function audit(string $action, ?string $details = null): void
{
    $stmt = db()->prepare(
        'INSERT INTO audit_log (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([
        $_SESSION['user_id'] ?? null,
        $action,
        $details !== null ? mb_substr($details, 0, 500) : null,
        client_ip(),
    ]);
}

// ---------- Login state ----------

function users_exist(): bool
{
    return (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
}

function is_logged_in(): bool
{
    return isset($_SESSION['user_id']);
}

/** Put this at the top of every page that needs a logged-in owner. */
function require_login(): void
{
    if (!users_exist()) {
        redirect('setup.php');
    }
    if (!is_logged_in()) {
        redirect('login.php');
    }

    $last = $_SESSION['last_activity'] ?? time();
    if (time() - $last > SESSION_TIMEOUT) {
        unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['last_activity']);
        session_regenerate_id(true);
        flash_set('warning', 'You were logged out because of inactivity. Please log in again.');
        redirect('login.php');
    }
    $_SESSION['last_activity'] = time();
}
