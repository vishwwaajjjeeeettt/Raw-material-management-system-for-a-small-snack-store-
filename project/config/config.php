<?php
// ==========================================================
// config/config.php
// Settings and the database connection used by every page.
// ==========================================================

// ---- Database settings (XAMPP defaults) ----
define('DB_HOST', 'localhost');
define('DB_NAME', 'vada_inventory');
define('DB_USER', 'root');
define('DB_PASS', '');          // XAMPP's default root password is empty.
                                // Change this if you set a MySQL password.

// ---- App settings ----
define('APP_NAME', 'Halwai Vade');
define('APP_TIMEZONE', 'Asia/Kolkata');

date_default_timezone_set(APP_TIMEZONE);

/**
 * Returns one shared PDO connection.
 * Usage in any page:  $pdo = db();
 */
function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // show errors as exceptions
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // rows as arrays
            PDO::ATTR_EMULATE_PREPARES   => false,                  // real prepared statements
        ];

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            // Keep MySQL's clock in the same timezone as PHP (India = +05:30)
            $pdo->exec("SET time_zone = '+05:30'");
        } catch (PDOException $e) {
            // Never show raw database errors to the shop owner.
            error_log('DB connection failed: ' . $e->getMessage());
            http_response_code(500);
            exit('The system could not connect to the database. Please make sure XAMPP MySQL is running.');
        }
    }

    return $pdo;
}
