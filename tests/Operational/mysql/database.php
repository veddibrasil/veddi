<?php

$app = require __DIR__.'/../../Support/isolated-console.php';
$config = config('database.connections.mysql');
$name = $argv[2] ?? $config['database'];
if (! preg_match('/^veddi_test_[a-f0-9]+(?:_restore)?$/D', $name)) {
    throw new RuntimeException('Only generated disposable databases are allowed.');
}
$pdo = new PDO("mysql:host={$config['host']};port={$config['port']};charset=utf8mb4", $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
switch ($argv[1]) {
    case 'create':
        $pdo->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        break;
    case 'drop':
        $pdo->exec("DROP DATABASE `$name`");
        break;
    case 'digest':
        $pdo->exec("USE `$name`");
        $result = [];
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $rows = $pdo->query('SELECT * FROM `'.str_replace('`', '``', $table).'`')->fetchAll(PDO::FETCH_ASSOC);
            $encoded = array_map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR), $rows);
            sort($encoded);
            $result[$table] = ['rows' => count($rows), 'sha256' => hash('sha256', implode("\n", $encoded))];
        }
        ksort($result);
        echo json_encode($result, JSON_THROW_ON_ERROR);
        break;
    default:
        throw new RuntimeException('Unknown database operation.');
}
