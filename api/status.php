<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/visitor.php';

startSecureSession();

$pdo = null;
$dbConnected = false;

try {
    $pdo = getDbConnection();
    $dbConnected = true;
} catch (Throwable) {
    $pdo = null;
}

$user = getCurrentUser($pdo);
$overview = fetchSlideshowOverview($pdo, isAdmin($user), getViewerPhotoScope($pdo, $user));

jsonResponse([
    'ok' => true,
    'db_connected' => $dbConnected,
    'schema_ready' => $overview['schema_ready'],
    'role' => getEffectiveRole($user),
    'authenticated' => $user !== null,
    'settings' => $overview['settings'],
    'approved_count' => $overview['approved_count'],
    'pending_count' => isAdmin($user) ? $overview['pending_count'] : null,
    'recent_photos' => $overview['recent_photos'],
]);
