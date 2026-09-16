#!/usr/bin/env php
<?php

declare(strict_types=1);

$envFile = __DIR__ . '/../app/.env';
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

$host     = $_ENV['DB_HOST']     ?? '';
$username  = $_ENV['DB_USERNAME'] ?? '';
$password  = $_ENV['DB_PASSWORD'] ?? '';
$dbName    = $_ENV['DB_NAME']     ?? '';

$dsn = "pgsql:host={$host};dbname={$dbName}";

try {
    $pdo = new PDO($dsn, $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage() . "\n");
}

echo "Connected to database '{$dbName}'.\n";

$pdo->exec("
    CREATE TABLE IF NOT EXISTS api_tokens (
        id           SERIAL PRIMARY KEY,
        user_id      INTEGER NOT NULL REFERENCES users(id),
        token_hash   VARCHAR(255) NOT NULL UNIQUE,
        device_name  VARCHAR(255) NULL,
        created_at   TIMESTAMP(0) WITH TIME ZONE NOT NULL,
        last_used_at TIMESTAMP(0) WITH TIME ZONE NULL,
        expires_at   TIMESTAMP(0) WITH TIME ZONE NOT NULL
    );
");
$pdo->exec("CREATE INDEX IF NOT EXISTS idx_api_tokens_token_hash ON api_tokens (token_hash);");

echo "Created table 'api_tokens'.\n";
