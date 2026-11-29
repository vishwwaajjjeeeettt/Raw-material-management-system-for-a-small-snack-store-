<?php
// ==========================================================
// backup.php
// Sends a full copy of the database as an .sql file (POST only, from Settings).
// Restore it with phpMyAdmin > Import.
// ==========================================================
require __DIR__ . '/includes/auth.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('settings.php');
}
csrf_check();

$pdo    = db();
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

audit('backup', 'Backup downloaded (' . count($tables) . ' tables)');

$filename = 'vada_backup_' . date('Y-m-d_Hi') . '.sql';
header('Content-Type: application/sql; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');

echo "-- " . shop_name() . " backup, " . date('Y-m-d H:i:s') . "\n";
echo "-- Restore: phpMyAdmin > select the database > Import\n\n";
echo "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n";

foreach ($tables as $table) {
    $create = $pdo->query('SHOW CREATE TABLE `' . str_replace('`', '``', $table) . '`')->fetch(PDO::FETCH_NUM);
    echo 'DROP TABLE IF EXISTS `' . $table . "`;\n";
    echo $create[1] . ";\n\n";

    $rows = $pdo->query('SELECT * FROM `' . str_replace('`', '``', $table) . '`');
    $cols = null;
    $batch = [];
    foreach ($rows as $row) {
        if ($cols === null) {
            $cols = '`' . implode('`, `', array_keys($row)) . '`';
        }
        $vals = [];
        foreach ($row as $v) {
            $vals[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
        }
        $batch[] = '(' . implode(', ', $vals) . ')';
        if (count($batch) >= 100) {
            echo 'INSERT INTO `' . $table . '` (' . $cols . ") VALUES\n" . implode(",\n", $batch) . ";\n";
            $batch = [];
        }
    }
    if ($batch) {
        echo 'INSERT INTO `' . $table . '` (' . $cols . ") VALUES\n" . implode(",\n", $batch) . ";\n";
    }
    echo "\n";
}

echo "SET FOREIGN_KEY_CHECKS = 1;\n";
