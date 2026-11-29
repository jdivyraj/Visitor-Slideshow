<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/helpers.php';

startSecureSession();

try {
    $pdo = getDbConnection();
} catch (Throwable $e) {
    jsonResponse([
        'ok' => false,
        'code' => 'DB_UNAVAILABLE',
        'message' => isLocalEnvironment() ? $e->getMessage() : 'Database unavailable.',
    ], 503);
}

// Restrict all admin AJAX endpoints strictly to active authenticated admin sessions.
$currentUser = requireAdminUser($pdo, true);

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = (string) ($_GET['action'] ?? '');
$input = $method === 'POST' ? readRequestData() : [];
if ($action === '' && isset($input['action']) && is_string($input['action'])) {
    $action = $input['action'];
}

if ($method === 'GET' && ($action === '' || $action === 'overview')) {
    jsonResponse([
        'ok' => true,
        'data' => loadAdminDashboardData($pdo),
        'csrf_token' => getCsrfToken(),
    ]);
}

if ($method !== 'POST') {
    jsonResponse(['ok' => false, 'message' => 'Method not allowed.'], 405);
}

if (!verifyCsrfToken(extractCsrfFromRequest($input))) {
    jsonResponse([
        'ok' => false,
        'code' => 'INVALID_CSRF',
        'message' => 'Security token expired or invalid. Please refresh the page.',
        'csrf_token' => getCsrfToken(),
    ], 403);
}

switch ($action) {
    case 'toggle_user_status':
        handleToggleUserStatus($pdo, $currentUser, $input);
        break;
    case 'toggle_photo_status':
        handleTogglePhotoStatus($pdo, $input);
        break;
    case 'update_visitor_access':
        handleUpdateVisitorAccess($pdo, $input);
        break;
    case 'update_settings':
        handleUpdateSettings($pdo, $input);
        break;
    default:
        jsonResponse([
            'ok' => false,
            'message' => 'Unknown admin action.',
        ], 400);
}

/**
 * Loads full admin dashboard dataset (settings, users, visitors, photos, counts).
 */
function loadAdminDashboardData(PDO $pdo): array
{
    $settings = getDefaultSlideshowSettings();
    $settingsRow = $pdo->query(
        'SELECT slideshow_title, slideshow_enabled, slideshow_seconds, transition_style,
                allow_guest_uploads, min_photos_per_upload, max_photos_per_upload,
                min_file_size_mb, max_file_size_mb, allowed_extensions, max_caption_length, updated_at
         FROM slideshow_settings
         WHERE id = 1
         LIMIT 1'
    )->fetch();
    if (is_array($settingsRow)) {
        $settings = array_merge($settings, $settingsRow);
    }

    $users = $pdo->query(
        'SELECT u.id, u.username, u.email, u.role, u.status, u.last_login_at, u.created_at,
                (SELECT COUNT(*) FROM photos p WHERE p.user_id = u.id) AS photo_count
         FROM users u
         ORDER BY FIELD(u.role, "admin", "user"), u.created_at DESC
         LIMIT 100'
    )->fetchAll() ?: [];

    $visitors = $pdo->query(
        'SELECT v.id, v.display_name, v.status, v.first_seen_at, v.last_seen_at,
                COALESCE(va.upload_enabled, 1) AS upload_enabled,
                COALESCE(va.slideshow_enabled, 1) AS slideshow_enabled,
                (SELECT COUNT(*) FROM photos p WHERE p.visitor_id = v.id) AS photo_count
         FROM visitors v
         LEFT JOIN visitor_access va ON va.visitor_id = v.id
         ORDER BY v.last_seen_at DESC
         LIMIT 100'
    )->fetchAll() ?: [];

    $photos = $pdo->query(
        'SELECT p.id, p.user_id, p.visitor_id, p.upload_batch_id, p.uploader_name,
                p.title, p.caption, p.file_path, p.mime_type, p.file_size_bytes,
                p.public_consent, p.consented_at, p.status, p.created_at,
                u.username AS user_username, u.email AS user_email, u.status AS user_status,
                v.display_name AS visitor_display_name, v.status AS visitor_status,
                COALESCE(va.slideshow_enabled, 1) AS visitor_slideshow_enabled
         FROM photos p
         LEFT JOIN users u ON u.id = p.user_id
         LEFT JOIN visitors v ON v.id = p.visitor_id
         LEFT JOIN visitor_access va ON va.visitor_id = v.id
         ORDER BY p.created_at DESC, p.id DESC
         LIMIT 120'
    )->fetchAll() ?: [];

    $formattedPhotos = array_map(static function (array $row): array {
        $isRegisteredUser = $row['user_id'] !== null;
        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'caption' => (string) ($row['caption'] ?? ''),
            'file_path' => (string) $row['file_path'],
            'file_size_bytes' => (int) ($row['file_size_bytes'] ?? 0),
            'upload_batch_id' => (string) $row['upload_batch_id'],
            'status' => (string) $row['status'],
            'created_at' => (string) $row['created_at'],
            'uploader_type' => $isRegisteredUser ? 'user' : 'visitor',
            'uploader_name' => (string) $row['uploader_name'],
            'user_username' => $row['user_username'],
            'user_email' => $row['user_email'],
            'user_status' => $row['user_status'],
            'visitor_display_name' => $row['visitor_display_name'],
            'visitor_status' => $row['visitor_status'],
            'visitor_slideshow_enabled' => (int) ($row['visitor_slideshow_enabled'] ?? 1) === 1,
        ];
    }, $photos);

    return [
        'settings' => $settings,
        'users' => $users,
        'visitors' => $visitors,
        'photos' => $formattedPhotos,
        'counts' => computeDashboardCounts($users, $visitors, $formattedPhotos),
    ];
}

function computeDashboardCounts(array $users, array $visitors, array $photos): array
{
    $activeUsers = 0;
    foreach ($users as $u) {
        if (($u['status'] ?? '') === 'active') {
            $activeUsers++;
        }
    }

    $activeVisitors = 0;
    foreach ($visitors as $v) {
        if (($v['status'] ?? '') === 'active') {
            $activeVisitors++;
        }
    }

    $activePhotos = 0;
    foreach ($photos as $p) {
        if (($p['status'] ?? '') === 'active') {
            $activePhotos++;
        }
    }

    return [
        'total_users' => count($users),
        'active_users' => $activeUsers,
        'total_visitors' => count($visitors),
        'active_visitors' => $activeVisitors,
        'total_photos' => count($photos),
        'active_photos' => $activePhotos,
    ];
}

function handleToggleUserStatus(PDO $pdo, array $currentUser, array $input): never
{
    $targetId = (int) ($input['user_id'] ?? 0);
    $nextStatus = (string) ($input['status'] ?? '');

    if ($targetId <= 0 || !in_array($nextStatus, ['active', 'inactive'], true)) {
        jsonResponse(['ok' => false, 'message' => 'Invalid user or status value.'], 422);
    }

    if ($targetId === (int) $currentUser['id']) {
        jsonResponse([
            'ok' => false,
            'message' => 'You cannot deactivate your own currently signed-in admin account.',
        ], 400);
    }

    $stmt = $pdo->prepare('UPDATE users SET status = :status WHERE id = :id');
    $stmt->execute([
        ':status' => $nextStatus,
        ':id' => $targetId,
    ]);

    if ($stmt->rowCount() === 0) {
        $exists = $pdo->prepare('SELECT id FROM users WHERE id = :id LIMIT 1');
        $exists->execute([':id' => $targetId]);
        if (!$exists->fetch()) {
            jsonResponse(['ok' => false, 'message' => 'User account not found.'], 404);
        }
    }

    jsonResponse([
        'ok' => true,
        'message' => sprintf('User status updated to %s.', $nextStatus),
        'user_id' => $targetId,
        'status' => $nextStatus,
        'data' => loadAdminDashboardData($pdo),
        'csrf_token' => getCsrfToken(),
    ]);
}

function handleTogglePhotoStatus(PDO $pdo, array $input): never
{
    $photoId = (int) ($input['photo_id'] ?? 0);
    $nextStatus = (string) ($input['status'] ?? '');

    if ($photoId <= 0 || !in_array($nextStatus, ['active', 'inactive'], true)) {
        jsonResponse(['ok' => false, 'message' => 'Invalid photo or status value.'], 422);
    }

    $stmt = $pdo->prepare('UPDATE photos SET status = :status WHERE id = :id');
    $stmt->execute([
        ':status' => $nextStatus,
        ':id' => $photoId,
    ]);

    if ($stmt->rowCount() === 0) {
        $exists = $pdo->prepare('SELECT id FROM photos WHERE id = :id LIMIT 1');
        $exists->execute([':id' => $photoId]);
        if (!$exists->fetch()) {
            jsonResponse(['ok' => false, 'message' => 'Photo record not found.'], 404);
        }
    }

    jsonResponse([
        'ok' => true,
        'message' => $nextStatus === 'active'
            ? 'Photo activated and restored to the live slideshow.'
            : 'Photo set to inactive and removed from the live slideshow.',
        'photo_id' => $photoId,
        'status' => $nextStatus,
        'data' => loadAdminDashboardData($pdo),
        'csrf_token' => getCsrfToken(),
    ]);
}

function handleUpdateVisitorAccess(PDO $pdo, array $input): never
{
    $visitorId = (int) ($input['visitor_id'] ?? 0);
    $status = (string) ($input['status'] ?? '');
    $uploadEnabled = !empty($input['upload_enabled']) ? 1 : 0;
    $slideshowEnabled = !empty($input['slideshow_enabled']) ? 1 : 0;

    if ($visitorId <= 0 || !in_array($status, ['active', 'inactive'], true)) {
        jsonResponse(['ok' => false, 'message' => 'Invalid visitor access payload.'], 422);
    }

    $exists = $pdo->prepare('SELECT id FROM visitors WHERE id = :id LIMIT 1');
    $exists->execute([':id' => $visitorId]);
    if (!$exists->fetch()) {
        jsonResponse(['ok' => false, 'message' => 'Visitor record not found.'], 404);
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE visitors SET status = :status WHERE id = :id')
            ->execute([':status' => $status, ':id' => $visitorId]);

        $pdo->prepare(
            'INSERT INTO visitor_access (visitor_id, upload_enabled, slideshow_enabled)
             VALUES (:visitor_id, :upload_enabled, :slideshow_enabled)
             ON DUPLICATE KEY UPDATE
               upload_enabled = VALUES(upload_enabled),
               slideshow_enabled = VALUES(slideshow_enabled)'
        )->execute([
            ':visitor_id' => $visitorId,
            ':upload_enabled' => $uploadEnabled,
            ':slideshow_enabled' => $slideshowEnabled,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    jsonResponse([
        'ok' => true,
        'message' => 'Visitor status and access permissions updated.',
        'visitor_id' => $visitorId,
        'data' => loadAdminDashboardData($pdo),
        'csrf_token' => getCsrfToken(),
    ]);
}

function handleUpdateSettings(PDO $pdo, array $input): never
{
    $title = trim((string) ($input['slideshow_title'] ?? ''));
    $slideshowEnabled = !empty($input['slideshow_enabled']) ? 1 : 0;
    $allowGuestUploads = !empty($input['allow_guest_uploads']) ? 1 : 0;
    $seconds = (int) ($input['slideshow_seconds'] ?? 8);
    $transition = (string) ($input['transition_style'] ?? 'fade');
    $minPhotos = (int) ($input['min_photos_per_upload'] ?? 1);
    $maxPhotos = (int) ($input['max_photos_per_upload'] ?? 6);
    $minMb = (float) ($input['min_file_size_mb'] ?? 0.01);
    $maxMb = (float) ($input['max_file_size_mb'] ?? 3.00);
    $maxCaption = (int) ($input['max_caption_length'] ?? 140);
    $rawExtensions = (string) ($input['allowed_extensions'] ?? 'jpg,jpeg,png,webp');

    $errors = [];

    if ($title === '' || mb_strlen($title) > 120) {
        $errors['slideshow_title'] = 'Slideshow title must be 1-120 characters.';
    }
    if ($seconds < 3 || $seconds > 120) {
        $errors['slideshow_seconds'] = 'Slide duration must be between 3 and 120 seconds.';
    }
    if (!in_array($transition, ['fade', 'slide', 'zoom'], true)) {
        $errors['transition_style'] = 'Transition style must be fade, slide, or zoom.';
    }
    if ($minPhotos < 1 || $minPhotos > 20) {
        $errors['min_photos_per_upload'] = 'Minimum photo count must be between 1 and 20.';
    }
    if ($maxPhotos < $minPhotos || $maxPhotos > 30) {
        $errors['max_photos_per_upload'] = 'Maximum photo count must be >= minimum and at most 30.';
    }
    if ($minMb < 0.01 || $minMb > 25.0) {
        $errors['min_file_size_mb'] = 'Minimum file size must be between 0.01 MB and 25 MB.';
    }
    if ($maxMb < $minMb || $maxMb > 25.0) {
        $errors['max_file_size_mb'] = 'Maximum file size must be >= minimum and at most 25 MB.';
    }
    if ($maxCaption < 40 || $maxCaption > 240) {
        $errors['max_caption_length'] = 'Max caption length must be between 40 and 240 characters.';
    }

    $supported = ['jpg', 'jpeg', 'png', 'webp'];
    $parsedExts = array_values(array_unique(array_filter(array_map(
        static fn(string $ext): string => strtolower(trim($ext)),
        explode(',', $rawExtensions)
    ))));

    $invalidExts = array_diff($parsedExts, $supported);
    if ($parsedExts === [] || $invalidExts !== []) {
        $errors['allowed_extensions'] = 'Use comma-separated values from: jpg, jpeg, png, webp.';
    }

    if ($errors !== []) {
        jsonResponse([
            'ok' => false,
            'message' => 'Please fix the invalid slideshow settings.',
            'errors' => $errors,
            'csrf_token' => getCsrfToken(),
        ], 422);
    }

    $normalizedExts = implode(',', $parsedExts);

    $stmt = $pdo->prepare(
        'UPDATE slideshow_settings
         SET slideshow_title = :title,
             slideshow_enabled = :slideshow_enabled,
             slideshow_seconds = :slideshow_seconds,
             transition_style = :transition,
             allow_guest_uploads = :allow_guests,
             min_photos_per_upload = :min_photos,
             max_photos_per_upload = :max_photos,
             min_file_size_mb = :min_mb,
             max_file_size_mb = :max_mb,
             allowed_extensions = :allowed_exts,
             max_caption_length = :max_caption
         WHERE id = 1'
    );
    $stmt->execute([
        ':title' => $title,
        ':slideshow_enabled' => $slideshowEnabled,
        ':slideshow_seconds' => $seconds,
        ':transition' => $transition,
        ':allow_guests' => $allowGuestUploads,
        ':min_photos' => $minPhotos,
        ':max_photos' => $maxPhotos,
        ':min_mb' => round($minMb, 2),
        ':max_mb' => round($maxMb, 2),
        ':allowed_exts' => $normalizedExts,
        ':max_caption' => $maxCaption,
    ]);

    jsonResponse([
        'ok' => true,
        'message' => 'Slideshow settings saved and applied live.',
        'data' => loadAdminDashboardData($pdo),
        'csrf_token' => getCsrfToken(),
    ]);
}
