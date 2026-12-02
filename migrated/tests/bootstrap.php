<?php

declare(strict_types=1);

/**
 * PHPUnit bootstrap.
 *
 * Loads Composer's autoloader and the DB settings from migrated/.env.
 * Real environment variables always win over .env, so CI can override
 * DB_HOST / DB_USER / DB_PASS / DB_NAME_MIGRATED / DB_NAME_TEST.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

(static function (string $envFile): void {
    if (!is_readable($envFile)) {
        return;
    }

    foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = array_map('trim', explode('=', $line, 2));

        // Strip matching surrounding quotes: DB_PASS='abc#123' -> abc#123
        if (strlen($value) >= 2 && ($value[0] === "'" || $value[0] === '"') && $value[-1] === $value[0]) {
            $value = substr($value, 1, -1);
        }

        if ($key !== '' && getenv($key) === false) {
            putenv($key . '=' . $value);
        }
    }
})(dirname(__DIR__) . '/.env');
