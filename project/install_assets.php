<?php
// ==========================================================
// install_assets.php
// One-time helper (POST only, from Settings): downloads Bootstrap and the icon font
// into assets/vendor/ so the system works without internet afterwards.
// Needs internet only while this runs.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('settings.php');
}
csrf_check();

/** Download one file. Returns the contents, or null on any failure. */
function fetch_file(string $url): ?string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 40,
        ]);
        $data = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($data !== false && $code === 200) {
            return $data;
        }
    }
    $ctx  = stream_context_create(['http' => ['timeout' => 40]]);
    $data = @file_get_contents($url, false, $ctx);
    return $data === false ? null : $data;
}

$failed = [];
foreach (VENDOR_FILES as $rel => $cdn) {
    $data = fetch_file($cdn);
    if ($data === null || strlen($data) < 1000) {
        $failed[] = basename($rel);
        continue;
    }
    $full = __DIR__ . '/' . $rel;
    if (!is_dir(dirname($full)) && !mkdir(dirname($full), 0775, true)) {
        $failed[] = basename($rel);
        continue;
    }
    if (file_put_contents($full, $data) === false) {
        $failed[] = basename($rel);
    }
}

if (!$failed && vendor_ready()) {
    audit('assets_installed', 'Bootstrap files saved for offline use');
    flash_set('success', 'Done. The system now works without internet.');
} else {
    flash_set('danger', 'Could not download: ' . implode(', ', $failed ?: ['some files'])
        . '. Check the internet connection and try again, or use the manual way shown below.');
}
redirect('settings.php');
