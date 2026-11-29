<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';

/**
 * Returns a shared PDO connection to visitor_slideshow_db using environment config.
 * Never hardcodes database credentials in source code.
 *
 * @throws RuntimeException when required database environment settings are missing.
 * @throws PDOException when the MySQL connection fails.
 */
function getDbConnection(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = envValue('DB_HOST', '127.0.0.1');
    $port = envValue('DB_PORT', '3306');
    $dbName = envValue('DB_NAME');
    $user = envValue('DB_USER');
    $pass = envValue('DB_PASS');
    $charset = envValue('DB_CHARSET', 'utf8mb4');

    if ($dbName === null || $dbName === '' || $user === null || $user === '' || $pass === null) {
        throw new RuntimeException(
            'Database environment variables (DB_NAME, DB_USER, DB_PASS) are not configured. ' .
            'Copy .env.example to .env and set your local MySQL credentials.'
        );
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        $host,
        $port,
        $dbName,
        $charset
    );

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}
