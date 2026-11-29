<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';

const VISITOR_COOKIE_NAME = 'VSS_VISITOR_TOKEN';
const VISITOR_COOKIE_TTL_SECONDS = 15552000; // 180 days
const VISITOR_NAME_BASE_MAX = 70;            // leaves room for the numeric id suffix inside VARCHAR(80)

/**
 * Reads and validates the browser returning-visitor token cookie.
 */
function readVisitorTokenCookie(): ?string
{
    $raw = $_COOKIE[VISITOR_COOKIE_NAME] ?? null;
    if (!is_string($raw)) {
        return null;
    }
    $trimmed = trim($raw);
    return preg_match('/^[a-f0-9]{64}$/i', $trimmed) ? strtolower($trimmed) : null;
}

/**
 * Sets or refreshes the HTTP-only returning-visitor cookie.
 */
function setVisitorTokenCookie(string $rawToken): void
{
    if (headers_sent()) {
        return;
    }

    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie(VISITOR_COOKIE_NAME, $rawToken, [
        'expires' => time() + VISITOR_COOKIE_TTL_SECONDS,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[VISITOR_COOKIE_NAME] = $rawToken;
}

/**
 * Cleans a typed visitor name into its "base": letters, marks, numbers, space . _ ' -
 * with every trailing digit/space removed, so that base + numeric id is always unambiguous.
 * ("Maya", "Maya 12" and "Maya203" all become "Maya".)
 */
function normalizeVisitorBaseName(string $raw): string
{
    $s = preg_replace('/\s+/u', ' ', $raw) ?? '';
    $s = preg_replace('/[^\p{L}\p{M}\p{N} ._\'-]+/u', '', $s) ?? '';
    $s = trim(preg_replace('/ {2,}/', ' ', $s) ?? '');
    $s = preg_replace('/[\s0-9]+$/u', '', $s) ?? '';
    $s = mb_substr($s, 0, VISITOR_NAME_BASE_MAX);
    $s = preg_replace('/[\s0-9]+$/u', '', $s) ?? '';
    return trim($s);
}

/**
 * A usable base name has at least 2 characters and at least one letter.
 */
function isValidVisitorBaseName(string $base): bool
{
    return mb_strlen($base) >= 2 && preg_match('/\p{L}/u', $base) === 1;
}

/**
 * Final stored visitor name: base + visitor id (e.g. "Maya" + 203 => "Maya203").
 */
function buildVisitorUniqueName(string $base, int $visitorId): string
{
    $base = $base !== '' ? $base : 'Guest';
    return $base . $visitorId;
}

/**
 * Suggests the name a new visitor would receive and checks the database for clashes.
 * The number is a preview (next free visitor id); the real one is fixed at upload time.
 */
function previewVisitorUniqueName(PDO $pdo, string $base): array
{
    $next = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM visitors')->fetchColumn();
    $check = $pdo->prepare('SELECT 1 FROM visitors WHERE display_name = :name LIMIT 1');

    for ($i = 0; $i < 25; $i++) {
        $candidate = buildVisitorUniqueName($base, $next + $i);
        $check->execute([':name' => $candidate]);
        if ($check->fetchColumn() === false) {
            return ['name' => $candidate, 'number' => $next + $i, 'available' => true];
        }
    }

    return ['name' => buildVisitorUniqueName($base, $next), 'number' => $next, 'available' => false];
}

/**
 * Looks up a returning visitor by raw cookie token without mutating state.
 */
function findReturningVisitor(?PDO $pdo): ?array
{
    if (!$pdo instanceof PDO) {
        return null;
    }

    $rawToken = readVisitorTokenCookie();
    if ($rawToken === null) {
        return null;
    }

    $tokenHash = hash('sha256', $rawToken);

    try {
        $stmt = $pdo->prepare(
            'SELECT v.id, v.display_name, v.status, v.first_seen_at, v.last_seen_at,
                    va.upload_enabled, va.slideshow_enabled
             FROM visitors v
             LEFT JOIN visitor_access va ON va.visitor_id = v.id
             WHERE v.visitor_token_hash = :token_hash
             LIMIT 1'
        );
        $stmt->execute([':token_hash' => $tokenHash]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'display_name' => (string) $row['display_name'],
            'status' => (string) $row['status'],
            'upload_enabled' => (int) ($row['upload_enabled'] ?? 0) === 1,
            'slideshow_enabled' => (int) ($row['slideshow_enabled'] ?? 1) === 1,
            'first_seen_at' => (string) $row['first_seen_at'],
            'last_seen_at' => (string) $row['last_seen_at'],
            'raw_token' => $rawToken,
        ];
    } catch (PDOException) {
        return null;
    }
}

/**
 * Decides which photos the current viewer may see in the slideshow / home gallery.
 *
 *  - admin            => every photo ('all')
 *  - signed-in user   => own photos, plus photos uploaded earlier from this browser as a visitor ('own')
 *  - returning visitor=> only photos uploaded under their own visitor id, including all past visits ('own')
 *  - anyone else      => nothing yet ('none')
 *
 * @return array{mode: string, user_id: ?int, visitor_id: ?int}
 */
function getViewerPhotoScope(?PDO $pdo, ?array $currentUser): array
{
    if (isAdmin($currentUser)) {
        return ['mode' => 'all', 'user_id' => null, 'visitor_id' => null];
    }

    $userId = $currentUser !== null ? (int) $currentUser['id'] : null;
    $visitor = findReturningVisitor($pdo);
    $visitorId = $visitor !== null ? (int) $visitor['id'] : null;

    if ($userId === null && $visitorId === null) {
        return ['mode' => 'none', 'user_id' => null, 'visitor_id' => null];
    }

    return ['mode' => 'own', 'user_id' => $userId, 'visitor_id' => $visitorId];
}

/**
 * Resolves an existing returning visitor (updating last_seen_at) or creates a new active
 * visitor + visitor_access record.
 *
 * Names are unique: a new visitor is stored as "<base name><visitor id>" (e.g. Maya203).
 * A returning visitor keeps that name; the name typed on later visits is ignored.
 *
 * @throws RuntimeException when the visitor record is inactive or upload access is disabled.
 */
function resolveOrCreateVisitor(PDO $pdo, string $displayName, bool $canBypassWithActiveUser = false): array
{
    $existing = findReturningVisitor($pdo);

    if ($existing !== null) {
        $isActive = $existing['status'] === 'active';
        $uploadEnabled = $existing['upload_enabled'];

        if ((!$isActive || !$uploadEnabled) && !$canBypassWithActiveUser) {
            throw new RuntimeException(
                !$isActive
                    ? 'Your visitor profile has been marked inactive and cannot upload photos.'
                    : 'Uploads are currently disabled for your visitor profile.',
                403
            );
        }

        $storedName = $existing['display_name'];
        $canonicalName = buildVisitorUniqueName(normalizeVisitorBaseName($storedName), $existing['id']);

        // Older rows created before unique names existed are upgraded the first time they return.
        if ($canonicalName !== $storedName) {
            try {
                $pdo->prepare('UPDATE visitors SET display_name = :name WHERE id = :id')
                    ->execute([':name' => $canonicalName, ':id' => $existing['id']]);
                $pdo->prepare('UPDATE photos SET uploader_name = :name WHERE visitor_id = :id')
                    ->execute([':name' => $canonicalName, ':id' => $existing['id']]);
                $pdo->prepare('UPDATE upload_batches SET display_name = :name WHERE visitor_id = :id')
                    ->execute([':name' => $canonicalName, ':id' => $existing['id']]);
                $storedName = $canonicalName;
            } catch (PDOException) {
                // Name already taken by a legacy row: keep the current name rather than failing the upload.
            }
        }

        $pdo->prepare('UPDATE visitors SET last_seen_at = NOW() WHERE id = :id')
            ->execute([':id' => $existing['id']]);

        return [
            'id' => $existing['id'],
            'display_name' => $storedName,
            'is_returning' => true,
            'status' => $existing['status'],
            'upload_enabled' => $existing['upload_enabled'],
            'slideshow_enabled' => $existing['slideshow_enabled'],
            'cookie_token' => $existing['raw_token'],
        ];
    }

    // Create a fresh visitor identity + default enabled visitor_access record.
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $baseName = normalizeVisitorBaseName($displayName);
    if ($baseName === '') {
        $baseName = 'Guest';
    }

    // The id is only known after the INSERT, so a random placeholder keeps the UNIQUE name index happy
    // until the final "<base><id>" name is written (same transaction when the caller opened one).
    $placeholder = 'pending-' . bin2hex(random_bytes(12));
    $insertVisitor = $pdo->prepare(
        "INSERT INTO visitors (visitor_token_hash, display_name, status, first_seen_at, last_seen_at)
         VALUES (:token_hash, :display_name, 'active', NOW(), NOW())"
    );
    $insertVisitor->execute([
        ':token_hash' => $tokenHash,
        ':display_name' => $placeholder,
    ]);
    $visitorId = (int) $pdo->lastInsertId();

    $finalName = buildVisitorUniqueName($baseName, $visitorId);
    $setName = $pdo->prepare('UPDATE visitors SET display_name = :name WHERE id = :id');
    try {
        $setName->execute([':name' => $finalName, ':id' => $visitorId]);
    } catch (PDOException $e) {
        // Extremely rare: a legacy row already uses exactly this text. A dash keeps it unique and parseable.
        if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
            throw $e;
        }
        $finalName = $baseName . '-' . $visitorId;
        $setName->execute([':name' => $finalName, ':id' => $visitorId]);
    }

    $insertAccess = $pdo->prepare(
        'INSERT INTO visitor_access (visitor_id, upload_enabled, slideshow_enabled)
         VALUES (:visitor_id, 1, 1)'
    );
    $insertAccess->execute([':visitor_id' => $visitorId]);

    return [
        'id' => $visitorId,
        'display_name' => $finalName,
        'is_returning' => false,
        'status' => 'active',
        'upload_enabled' => true,
        'slideshow_enabled' => true,
        'cookie_token' => $rawToken,
    ];
}

/**
 * Generates a collision-safe UUIDv4-style identifier for upload_batch_id.
 */
function generateUploadBatchId(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20, 12)
    );
}
