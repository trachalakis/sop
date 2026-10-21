#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Grants the /admin/api/tables JSON endpoints to the same roles that may open /admin/tables.
 * Idempotent: re-running only adds roles that are missing.
 */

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

$dsn = sprintf('pgsql:host=%s;dbname=%s', $_ENV['DB_HOST'] ?? '', $_ENV['DB_NAME'] ?? '');

try {
    $pdo = new PDO($dsn, $_ENV['DB_USERNAME'] ?? '', $_ENV['DB_PASSWORD'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage() . "\n");
}

$pagePath = '/admin/tables';
$apiPath = 'admin/api/tables';

$pdo->beginTransaction();

try {
    // Find every permission row whose stored regex matches the page path, union their roles.
    $roles = [];
    foreach ($pdo->query('SELECT path, allowed_roles FROM user_permissions')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $regex = '/' . str_replace('/', '\/', $row['path']) . '/';
        if (@preg_match($regex, $pagePath) === 1) {
            $roles = array_merge($roles, array_filter(explode(',', (string) $row['allowed_roles'])));
        }
    }
    $roles = array_values(array_unique(array_map('trim', $roles)));

    if ($roles === []) {
        echo "No permission row matches {$pagePath}; nothing granted (webmaster always has access).\n";
        $pdo->commit();
        exit(0);
    }

    $existing = $pdo->prepare('SELECT id, allowed_roles FROM user_permissions WHERE path = :path');
    $existing->execute(['path' => $apiPath]);
    $row = $existing->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        $merged = array_values(array_unique(array_merge(array_filter(explode(',', (string) $row['allowed_roles'])), $roles)));
        $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id')
            ->execute(['roles' => implode(',', $merged), 'id' => $row['id']]);
        echo "Updated '{$apiPath}' with roles: " . implode(', ', $merged) . "\n";
    } else {
        $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)')
            ->execute(['path' => $apiPath, 'roles' => implode(',', $roles)]);
        echo "Inserted '{$apiPath}' with roles: " . implode(', ', $roles) . "\n";
    }

    $pdo->commit();
    echo "Migration completed successfully.\n";
} catch (PDOException $e) {
    $pdo->rollBack();
    die("Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
}
