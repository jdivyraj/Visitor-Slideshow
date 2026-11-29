<?php
declare(strict_types=1);

/**
 * Lightweight zero-dependency .env loader.
 * Populates environment variables from project .env without overriding host env values.
 */
function loadAppEnv(string $envFilePath): void
{
    static $loaded = false;
    if ($loaded || !is_file($envFilePath) || !is_readable($envFilePath)) {
        $loaded = true;
        return;
    }

    $lines = file($envFilePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        $loaded = true;
        return;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        $eqPos = strpos($trimmed, '=');
        if ($eqPos === false) {
            continue;
        }

        $key = trim(substr($trimmed, 0, $eqPos));
        $value = trim(substr($trimmed, $eqPos + 1));

        if ($key === '') {
            continue;
        }

        // Strip matching surrounding single or double quotes.
        $len = strlen($value);
        if ($len >= 2 && (($value[0] === '"' && $value[$len - 1] === '"') || ($value[0] === "'" && $value[$len - 1] === "'"))) {
            $value = substr($value, 1, -1);
        }

        if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key . '=' . $value);
        }
    }

    $loaded = true;
}

/**
 * Reads a configuration variable from environment sources.
 */
function envValue(string $key, ?string $default = null): ?string
{
    if (array_key_exists($key, $_ENV)) {
        return (string) $_ENV[$key];
    }
    $val = getenv($key);
    if ($val !== false) {
        return (string) $val;
    }
    return $default;
}

loadAppEnv(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');
