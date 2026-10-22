<?php

declare(strict_types=1);

/*
 * Shared by the 2026-10 menu migrations: loads app/.env, opens PDO with exceptions,
 * and reports whether --dry-run was passed. Returns [PDO, bool $dryRun].
 */

$envFile = __DIR__ . '/../../app/.env';
if (!file_exists($envFile)) {
    die("Error: .env file not found at {$envFile}\n");
}

foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) {
        continue;
    }
    [$key, $value] = explode('=', $line, 2);
    $_ENV[trim($key)] = trim($value, " \t\n\r\0\x0B\"'");
}

$dsn = sprintf('pgsql:host=%s;dbname=%s', $_ENV['DB_HOST'] ?? '', $_ENV['DB_NAME'] ?? '');

try {
    $pdo = new PDO($dsn, $_ENV['DB_USERNAME'] ?? '', $_ENV['DB_PASSWORD'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage() . "\n");
}

$dryRun = in_array('--dry-run', $argv ?? [], true);
echo "Connected to database '{$_ENV['DB_NAME']}'" . ($dryRun ? ' (dry run, nothing will be written)' : '') . ".\n";

return [$pdo, $dryRun];
