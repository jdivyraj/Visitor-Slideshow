<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/env.php';

/**
 * HTML-escapes dynamic output safely for UTF-8 templates.
 */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Emits a JSON response with security headers and exits.
 */
function jsonResponse(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Reads request body from JSON payload or standard POST form fields.
 */
function readRequestData(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        if ($raw !== false && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
    }
    return $_POST;
}

/**
 * Checks whether the application is running in local development mode.
 */
function isLocalEnvironment(): bool
{
    return strtolower((string) envValue('APP_ENV', 'production')) === 'local';
}

/**
 * Builds an absolute or base-relative URL for the local app.
 */
function appBaseUrl(): string
{
    $configured = rtrim((string) envValue('APP_URL', ''), '/');
    if ($configured !== '') {
        return $configured;
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $basePath = preg_replace('#/(api|includes|config)$#', '', rtrim($scriptDir, '/'));
    return $scheme . '://' . $host . ($basePath === '/' ? '' : $basePath);
}

/**
 * Default slideshow rules used when database is not yet initialized.
 */
function getDefaultSlideshowSettings(): array
{
    return [
        'slideshow_title' => 'Live Visitor Showcase',
        'slideshow_enabled' => 1,
        'slideshow_seconds' => 8,
        'transition_style' => 'fade',
        'allow_guest_uploads' => 1,
        'min_photos_per_upload' => 1,
        'max_photos_per_upload' => 6,
        'min_file_size_mb' => 0.01,
        'max_file_size_mb' => 3.00,
        'allowed_extensions' => 'jpg,jpeg,png,webp',
        'max_caption_length' => 140,
        'updated_at' => null,
    ];
}

/**
 * Parses and normalizes allowed file extensions from slideshow_settings.
 *
 * @return string[]
 */
function parseAllowedExtensions(string $rawExtensions): array
{
    $parts = array_filter(array_map(
        static fn(string $ext): string => strtolower(trim($ext)),
        explode(',', $rawExtensions)
    ));

    $supported = ['jpg', 'jpeg', 'png', 'webp'];
    $filtered = array_values(array_intersect($parts, $supported));
    return $filtered !== [] ? $filtered : $supported;
}

/**
 * Builds the SQL fragment + bound parameters that limit photos to what a viewer may see.
 * $scope comes from getViewerPhotoScope(): mode 'all' (admin), 'own' (user/visitor), 'none'.
 * Anything unrecognised is treated as 'none' so a missing scope never leaks other people's photos.
 *
 * @return array{0: string, 1: array<string, int>}
 */
function viewerScopeClause(?array $scope, string $alias = 'p'): array
{
    $mode = (string) ($scope['mode'] ?? 'none');

    if ($mode === 'all') {
        return ['1 = 1', []];
    }

    $parts = [];
    $params = [];
    if ($mode === 'own') {
        if (!empty($scope['user_id'])) {
            $parts[] = $alias . '.user_id = :scope_user_id';
            $params[':scope_user_id'] = (int) $scope['user_id'];
        }
        if (!empty($scope['visitor_id'])) {
            $parts[] = $alias . '.visitor_id = :scope_visitor_id';
            $params[':scope_visitor_id'] = (int) $scope['visitor_id'];
        }
    }

    if ($parts === []) {
        return ['1 = 0', []];
    }

    return ['(' . implode(' OR ', $parts) . ')', $params];
}

/**
 * Loads slideshow rules, live counts, and recent approved photos cleanly.
 * Photo counts and the recent list are limited to $viewerScope (see getViewerPhotoScope()).
 */
function fetchSlideshowOverview(?PDO $pdo, bool $includeInactiveCount = false, ?array $viewerScope = null): array
{
    $settings = getDefaultSlideshowSettings();
    $activeCount = 0;
    $inactiveCount = 0;
    $recentPhotos = [];
    $schemaReady = false;

    if (!$pdo instanceof PDO) {
        return [
            'schema_ready'   => false,
            'settings'       => $settings,
            'approved_count' => 0,
            'pending_count'  => 0,
            'recent_photos'  => [],
        ];
    }

    try {
        $stmt = $pdo->query(
            'SELECT slideshow_title, slideshow_enabled, slideshow_seconds, transition_style,
                    allow_guest_uploads,
                    min_photos_per_upload, max_photos_per_upload,
                    min_file_size_mb, max_file_size_mb,
                    allowed_extensions, max_caption_length, updated_at
             FROM slideshow_settings
             WHERE id = 1
             LIMIT 1'
        );
        $row = $stmt->fetch();
        if (is_array($row)) {
            $settings = array_merge($settings, $row);
        }

        [$scopeSql, $scopeParams] = viewerScopeClause($viewerScope);

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM photos p
             LEFT JOIN users u ON u.id = p.user_id
             LEFT JOIN visitors v ON v.id = p.visitor_id
             LEFT JOIN visitor_access va ON va.visitor_id = v.id
             WHERE p.status = 'active'
               AND p.public_consent = 1
               AND (p.user_id IS NULL OR u.status = 'active')
               AND (p.visitor_id IS NULL OR (v.status = 'active' AND COALESCE(va.slideshow_enabled, 1) = 1))
               AND {$scopeSql}"
        );
        $countStmt->execute($scopeParams);
        $activeCount = (int) $countStmt->fetchColumn();

        if ($includeInactiveCount) {
            $inactiveCount = (int) $pdo->query("SELECT COUNT(*) FROM photos WHERE status = 'inactive'")->fetchColumn();
        }

        $photoStmt = $pdo->prepare(
            "SELECT p.id, p.uploader_name, p.title, p.caption, p.file_path, p.created_at
             FROM photos p
             LEFT JOIN users u ON u.id = p.user_id
             LEFT JOIN visitors v ON v.id = p.visitor_id
             LEFT JOIN visitor_access va ON va.visitor_id = v.id
             WHERE p.status = 'active'
               AND p.public_consent = 1
               AND (p.user_id IS NULL OR u.status = 'active')
               AND (p.visitor_id IS NULL OR (v.status = 'active' AND COALESCE(va.slideshow_enabled, 1) = 1))
               AND {$scopeSql}
             ORDER BY p.created_at DESC, p.id DESC
             LIMIT 6"
        );
        $photoStmt->execute($scopeParams);
        $recentPhotos = $photoStmt->fetchAll() ?: [];
        $schemaReady = true;
    } catch (PDOException) {
        $schemaReady = false;
    }

    return [
        'schema_ready'   => $schemaReady,
        'settings'       => $settings,
        'approved_count' => $activeCount,
        'pending_count'  => $inactiveCount,
        'recent_photos'  => $recentPhotos,
    ];
}
