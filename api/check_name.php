<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/visitor.php';

startSecureSession();

if (!in_array(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), ['GET', 'POST'], true)) {
    jsonResponse(['ok' => false, 'message' => 'Method not allowed.'], 405);
}

try {
    $pdo = getDbConnection();
} catch (Throwable $e) {
    jsonResponse([
        'ok' => false,
        'code' => 'DB_UNAVAILABLE',
        'message' => isLocalEnvironment() ? $e->getMessage() : 'Database is currently unavailable.',
    ], 503);
}

// Read-only suggestion endpoint: it never writes, so no CSRF token is needed.
$currentUser = getCurrentUser($pdo);

// Signed-in members use their account username; the numbered visitor name does not apply.
if ($currentUser !== null) {
    jsonResponse([
        'ok' => true,
        'mode' => 'member',
        'display_name' => $currentUser['username'],
    ]);
}

// Returning visitors keep the unique name from their first upload.
$returning = findReturningVisitor($pdo);
if ($returning !== null) {
    jsonResponse([
        'ok' => true,
        'mode' => 'locked',
        'display_name' => $returning['display_name'],
    ]);
}

$typed = (string) ($_GET['name'] ?? $_POST['name'] ?? '');
$base = normalizeVisitorBaseName($typed);

if (!isValidVisitorBaseName($base)) {
    jsonResponse([
        'ok' => true,
        'mode' => 'guest',
        'valid' => false,
        'base' => $base,
        'message' => 'Type at least 2 characters including a letter. A unique number is added automatically.',
    ]);
}

try {
    $preview = previewVisitorUniqueName($pdo, $base);
} catch (PDOException) {
    jsonResponse([
        'ok' => false,
        'code' => 'SCHEMA_NOT_READY',
        'message' => 'Visitor table is not ready yet.',
    ], 503);
}

jsonResponse([
    'ok' => true,
    'mode' => 'guest',
    'valid' => true,
    'base' => $base,
    'suggested_name' => $preview['name'],
    'suggested_number' => $preview['number'],
    'available' => $preview['available'],
    'message' => $preview['available']
        ? 'This name is free. The final number is fixed when you upload.'
        : 'That exact name is taken; a different number will be assigned when you upload.',
]);
