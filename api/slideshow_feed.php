<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/visitor.php';

startSecureSession();

try {
    $pdo = getDbConnection();
} catch (Throwable $e) {
    jsonResponse([
        'ok' => false,
        'code' => 'DB_UNAVAILABLE',
        'message' => isLocalEnvironment()
            ? $e->getMessage()
            : 'Database connection unavailable. Retrying shortly.',
    ], 503);
}

// Both visitors and logged-in users may watch the slideshow, but only their own photos (admins: all).
$currentUser = getCurrentUser($pdo);
$returningVisitor = findReturningVisitor($pdo);
$returningVisitorId = $returningVisitor !== null ? (int) $returningVisitor['id'] : null;

// Each viewer only gets their own photos (admins get everything, see getViewerPhotoScope()).
$viewerScope = getViewerPhotoScope($pdo, $currentUser);
[$scopeSql, $scopeParams] = viewerScopeClause($viewerScope);

try {
    $settingsStmt = $pdo->query(
        'SELECT slideshow_title, slideshow_enabled, slideshow_seconds, transition_style, updated_at
         FROM slideshow_settings
         WHERE id = 1
         LIMIT 1'
    );
    $rawSettings = $settingsStmt->fetch() ?: [];
} catch (PDOException) {
    jsonResponse([
        'ok' => false,
        'code' => 'SCHEMA_NOT_READY',
        'message' => 'Slideshow tables are not ready yet.',
    ], 503);
}

$slideshowTitle = (string) ($rawSettings['slideshow_title'] ?? 'Live Visitor Showcase');
$slideshowEnabled = (int) ($rawSettings['slideshow_enabled'] ?? 1) === 1;
$slideshowSeconds = max(3, min(120, (int) ($rawSettings['slideshow_seconds'] ?? 8)));
$transitionStyle = in_array($rawSettings['transition_style'] ?? 'fade', ['fade', 'slide', 'zoom'], true)
    ? (string) $rawSettings['transition_style']
    : 'fade';

$photos = [];

if ($slideshowEnabled) {
    $batchFilter = isset($_GET['batch']) ? trim((string) $_GET['batch']) : '';
    $projectRoot = dirname(__DIR__) . DIRECTORY_SEPARATOR;

    $sql = "
        SELECT
            p.id,
            p.user_id,
            p.visitor_id,
            p.upload_batch_id,
            p.uploader_name,
            p.title,
            p.caption,
            p.file_path,
            p.created_at
        FROM photos p
        LEFT JOIN users u ON u.id = p.user_id
        LEFT JOIN visitors v ON v.id = p.visitor_id
        LEFT JOIN visitor_access va ON va.visitor_id = v.id
        WHERE p.status = 'active'
          AND p.public_consent = 1
          AND (
            (p.user_id IS NOT NULL AND u.status = 'active')
            OR (p.user_id IS NULL AND p.visitor_id IS NOT NULL AND v.status = 'active' AND COALESCE(va.slideshow_enabled, 1) = 1)
          )
          AND (p.visitor_id IS NULL OR (v.status = 'active' AND COALESCE(va.slideshow_enabled, 1) = 1))
          AND {$scopeSql}
        ORDER BY
          CASE WHEN :batch_id <> '' AND p.upload_batch_id = :batch_id_sort THEN 0 ELSE 1 END ASC,
          p.created_at DESC,
          p.id DESC
        LIMIT 120
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($scopeParams + [
        ':batch_id' => $batchFilter,
        ':batch_id_sort' => $batchFilter,
    ]);

    foreach ($stmt->fetchAll() as $row) {
        $relPath = str_replace(['\\', '../'], ['/', ''], (string) $row['file_path']);
        if ($relPath === '' || !is_file($projectRoot . $relPath)) {
            continue;
        }

        $isOwnVisitorPhoto = $returningVisitorId !== null && (int) ($row['visitor_id'] ?? 0) === $returningVisitorId;

        $photos[] = [
            'id' => (int) $row['id'],
            'upload_batch_id' => (string) $row['upload_batch_id'],
            'uploader_name' => (string) $row['uploader_name'],
            'title' => (string) $row['title'],
            'caption' => (string) ($row['caption'] ?? ''),
            'file_path' => $relPath,
            'created_at' => (string) $row['created_at'],
            'is_returning_visitor_photo' => $isOwnVisitorPhoto,
        ];
    }
}

$feedHash = hash('sha256', json_encode([
    'enabled' => $slideshowEnabled,
    'seconds' => $slideshowSeconds,
    'transition' => $transitionStyle,
    'title' => $slideshowTitle,
    'ids' => array_column($photos, 'id'),
    'scope' => $viewerScope['mode'],
]));

jsonResponse([
    'ok' => true,
    'server_time' => gmdate('c'),
    'feed_hash' => $feedHash,
    'settings' => [
        'slideshow_title' => $slideshowTitle,
        'slideshow_enabled' => $slideshowEnabled,
        'slideshow_seconds' => $slideshowSeconds,
        'transition_style' => $transitionStyle,
    ],
    'viewer' => [
        'authenticated' => $currentUser !== null,
        'role' => getEffectiveRole($currentUser),
        'returning_visitor' => $returningVisitor !== null ? $returningVisitor['display_name'] : null,
        'scope' => $viewerScope['mode'],
    ],
    'photo_count' => count($photos),
    'photos' => $photos,
]);
