<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

/**
 * Starts a hardened PHP session once per request.
 */
function startSecureSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_name('VSS_SESSID');
    session_start();
}

/**
 * Returns (and initializes if needed) the per-session CSRF token.
 */
function getCsrfToken(): string
{
    startSecureSession();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Verifies a submitted CSRF token against the session token.
 */
function verifyCsrfToken(?string $submittedToken): bool
{
    startSecureSession();
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($submittedToken) || $submittedToken === '' || !is_string($sessionToken) || $sessionToken === '') {
        return false;
    }
    return hash_equals($sessionToken, $submittedToken);
}

/**
 * Extracts CSRF token from request body or X-CSRF-Token header.
 */
function extractCsrfFromRequest(array $input): ?string
{
    if (!empty($input['csrf_token']) && is_string($input['csrf_token'])) {
        return $input['csrf_token'];
    }
    $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    return is_string($headerToken) ? $headerToken : null;
}

/**
 * Establishes an authenticated session for an active user and rotates session ID.
 */
function loginUserSession(array $user): void
{
    startSecureSession();
    session_regenerate_id(true);

    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['username'] = (string) $user['username'];
    $_SESSION['role'] = (string) $user['role'];
    $_SESSION['logged_in_at'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/**
 * Terminates the current session and clears its cookie cleanly.
 */
function logoutUserSession(): void
{
    startSecureSession();
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => (bool) $params['secure'],
                'httponly' => (bool) $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]
        );
    }

    session_destroy();
}

/**
 * Resolves the currently authenticated active user from the database.
 * Automatically invalidates the session if the user was deleted or marked inactive.
 */
function getCurrentUser(?PDO $pdo): ?array
{
    startSecureSession();

    if (empty($_SESSION['user_id']) || !$pdo instanceof PDO) {
        return null;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT id, username, email, role, status, last_login_at, created_at
             FROM users
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => (int) $_SESSION['user_id']]);
        $user = $stmt->fetch();

        if (!is_array($user) || ($user['status'] ?? 'inactive') !== 'active') {
            logoutUserSession();
            return null;
        }

        // Keep session metadata synchronized with database role/username changes.
        $_SESSION['role'] = (string) $user['role'];
        $_SESSION['username'] = (string) $user['username'];

        return [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'email' => (string) $user['email'],
            'role' => (string) $user['role'],
            'status' => (string) $user['status'],
            'last_login_at' => $user['last_login_at'],
            'created_at' => $user['created_at'],
        ];
    } catch (PDOException) {
        return null;
    }
}

/**
 * Returns the effective role label: 'admin', 'user', or 'visitor'.
 */
function getEffectiveRole(?array $user): string
{
    if ($user === null) {
        return 'visitor';
    }
    return $user['role'] === 'admin' ? 'admin' : 'user';
}

/**
 * Returns true strictly when an active authenticated user holds the admin role.
 */
function isAdmin(?array $user): bool
{
    return $user !== null
        && ($user['role'] ?? '') === 'admin'
        && ($user['status'] ?? '') === 'active';
}

/**
 * Enforces an active authenticated session on protected routes.
 */
function requireAuthenticatedUser(?PDO $pdo, bool $asJson = false): array
{
    $user = getCurrentUser($pdo);
    if ($user === null) {
        if ($asJson) {
            jsonResponse([
                'ok' => false,
                'code' => 'UNAUTHENTICATED',
                'message' => 'Authentication is required to perform this action.',
            ], 401);
        }
        header('Location: index.php?auth=login');
        exit;
    }
    return $user;
}

/**
 * Enforces strict admin authorization on admin-only routes.
 */
function requireAdminUser(?PDO $pdo, bool $asJson = false): array
{
    $user = requireAuthenticatedUser($pdo, $asJson);
    if (!isAdmin($user)) {
        if ($asJson) {
            jsonResponse([
                'ok' => false,
                'code' => 'FORBIDDEN',
                'message' => 'Administrator privileges are required.',
            ], 403);
        }
        header('Location: index.php?error=forbidden');
        exit;
    }
    return $user;
}
