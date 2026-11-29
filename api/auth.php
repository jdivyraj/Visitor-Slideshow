<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';

startSecureSession();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = (string) ($_GET['action'] ?? '');
$input = $method === 'POST' ? readRequestData() : [];
if ($action === '' && isset($input['action']) && is_string($input['action'])) {
    $action = $input['action'];
}

try {
    $pdo = getDbConnection();
} catch (Throwable $e) {
    jsonResponse([
        'ok' => false,
        'code' => 'DB_UNAVAILABLE',
        'message' => isLocalEnvironment()
            ? $e->getMessage()
            : 'Service temporarily unavailable. Please verify database configuration.',
    ], 503);
}

if ($method === 'GET' && $action === 'me') {
    $user = getCurrentUser($pdo);
    jsonResponse([
        'ok' => true,
        'authenticated' => $user !== null,
        'role' => getEffectiveRole($user),
        'user' => $user,
        'csrf_token' => getCsrfToken(),
    ]);
}

if ($method !== 'POST') {
    jsonResponse([
        'ok' => false,
        'message' => 'Method not allowed.',
    ], 405);
}

if (!verifyCsrfToken(extractCsrfFromRequest($input))) {
    jsonResponse([
        'ok' => false,
        'code' => 'INVALID_CSRF',
        'message' => 'Security token expired or invalid. Please refresh the page and try again.',
        'csrf_token' => getCsrfToken(),
    ], 403);
}

switch ($action) {
    case 'register':
        handleRegister($pdo, $input);
        break;
    case 'login':
        handleLogin($pdo, $input);
        break;
    case 'logout':
        handleLogout();
        break;
    case 'request_reset':
        handleRequestReset($pdo, $input);
        break;
    case 'confirm_reset':
        handleConfirmReset($pdo, $input);
        break;
    default:
        jsonResponse([
            'ok' => false,
            'message' => 'Unknown authentication action.',
        ], 400);
}

/**
 * Registers a new active standard user account and opens a session.
 */
function handleRegister(PDO $pdo, array $input): never
{
    $username = trim((string) ($input['username'] ?? ''));
    $email = strtolower(trim((string) ($input['email'] ?? '')));
    $password = (string) ($input['password'] ?? '');
    $passwordConfirm = (string) ($input['password_confirm'] ?? '');

    $errors = [];

    if (!preg_match('/^[a-zA-Z0-9_.-]{3,32}$/', $username)) {
        $errors['username'] = 'Username must be 3-32 characters (letters, numbers, _, ., -).';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        $errors['email'] = 'Please enter a valid email address.';
    }
    if (strlen($password) < 8) {
        $errors['password'] = 'Password must be at least 8 characters long.';
    }
    if ($password !== $passwordConfirm) {
        $errors['password_confirm'] = 'Passwords do not match.';
    }

    if ($errors !== []) {
        jsonResponse([
            'ok' => false,
            'message' => 'Please correct the highlighted fields.',
            'errors' => $errors,
        ], 422);
    }

    $existsStmt = $pdo->prepare(
        'SELECT username, email FROM users WHERE username = :username OR email = :email LIMIT 1'
    );
    $existsStmt->execute([
        ':username' => $username,
        ':email' => $email,
    ]);
    $existing = $existsStmt->fetch();

    if (is_array($existing)) {
        if (strcasecmp((string) $existing['username'], $username) === 0) {
            $errors['username'] = 'That username is already taken.';
        }
        if (strcasecmp((string) $existing['email'], $email) === 0) {
            $errors['email'] = 'An account with that email already exists.';
        }
        jsonResponse([
            'ok' => false,
            'message' => 'Account details are already in use.',
            'errors' => $errors,
        ], 409);
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

    $insertStmt = $pdo->prepare(
        "INSERT INTO users (username, email, password_hash, role, status, last_login_at)
         VALUES (:username, :email, :password_hash, 'user', 'active', NOW())"
    );
    $insertStmt->execute([
        ':username' => $username,
        ':email' => $email,
        ':password_hash' => $passwordHash,
    ]);

    $newUserId = (int) $pdo->lastInsertId();
    $user = [
        'id' => $newUserId,
        'username' => $username,
        'email' => $email,
        'role' => 'user',
        'status' => 'active',
    ];

    loginUserSession($user);

    jsonResponse([
        'ok' => true,
        'message' => 'Welcome aboard! Your account has been created.',
        'role' => 'user',
        'user' => $user,
        'csrf_token' => getCsrfToken(),
    ], 201);
}

/**
 * Authenticates an existing user while blocking inactive accounts.
 */
function handleLogin(PDO $pdo, array $input): never
{
    $identifier = trim((string) ($input['identifier'] ?? ''));
    $password = (string) ($input['password'] ?? '');

    if ($identifier === '' || $password === '') {
        jsonResponse([
            'ok' => false,
            'message' => 'Please enter your username or email and password.',
            'errors' => [
                'identifier' => $identifier === '' ? 'Username or email is required.' : '',
                'password' => $password === '' ? 'Password is required.' : '',
            ],
        ], 422);
    }

    $stmt = $pdo->prepare(
        'SELECT id, username, email, password_hash, role, status
         FROM users
         WHERE email = :id_email OR username = :id_user
         LIMIT 1'
    );
    $stmt->execute([
        ':id_email' => strtolower($identifier),
        ':id_user' => $identifier,
    ]);
    $user = $stmt->fetch();

    if (!is_array($user) || !password_verify($password, (string) $user['password_hash'])) {
        jsonResponse([
            'ok' => false,
            'code' => 'INVALID_CREDENTIALS',
            'message' => 'Invalid username/email or password.',
        ], 401);
    }

    // Enforce account status check: inactive users must be blocked from logging in.
    if (($user['status'] ?? 'inactive') !== 'active') {
        jsonResponse([
            'ok' => false,
            'code' => 'ACCOUNT_INACTIVE',
            'message' => 'Your account is inactive and cannot sign in. Contact an administrator for reactivation.',
        ], 403);
    }

    if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
        $rehashStmt = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
        $rehashStmt->execute([
            ':hash' => password_hash($password, PASSWORD_DEFAULT),
            ':id' => (int) $user['id'],
        ]);
    }

    $loginUpdate = $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id');
    $loginUpdate->execute([':id' => (int) $user['id']]);

    $safeUser = [
        'id' => (int) $user['id'],
        'username' => (string) $user['username'],
        'email' => (string) $user['email'],
        'role' => (string) $user['role'],
        'status' => (string) $user['status'],
    ];

    loginUserSession($safeUser);

    jsonResponse([
        'ok' => true,
        'message' => 'Signed in successfully.',
        'role' => getEffectiveRole($safeUser),
        'user' => $safeUser,
        'csrf_token' => getCsrfToken(),
    ]);
}

/**
 * Signs out the active user and returns a fresh guest CSRF token.
 */
function handleLogout(): never
{
    logoutUserSession();
    startSecureSession();

    jsonResponse([
        'ok' => true,
        'message' => 'You have been signed out.',
        'role' => 'visitor',
        'user' => null,
        'csrf_token' => getCsrfToken(),
    ]);
}

/**
 * Generates a single-use password reset token in password_reset_tokens.
 */
function handleRequestReset(PDO $pdo, array $input): never
{
    $email = strtolower(trim((string) ($input['email'] ?? '')));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonResponse([
            'ok' => false,
            'message' => 'Please enter a valid email address.',
            'errors' => ['email' => 'Valid email address is required.'],
        ], 422);
    }

    $stmt = $pdo->prepare(
        'SELECT id, username, email, status FROM users WHERE email = :email LIMIT 1'
    );
    $stmt->execute([':email' => $email]);
    $user = $stmt->fetch();

    $genericMessage = 'If an active account matches that email, a password reset link has been generated (valid for 30 minutes).';
    $devResetUrl = null;
    $devResetToken = null;

    if (is_array($user) && ($user['status'] ?? 'inactive') === 'active') {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        $pdo->beginTransaction();
        try {
            $invalidate = $pdo->prepare(
                'UPDATE password_reset_tokens
                 SET used_at = NOW()
                 WHERE user_id = :user_id AND used_at IS NULL'
            );
            $invalidate->execute([':user_id' => (int) $user['id']]);

            $insert = $pdo->prepare(
                'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at)
                 VALUES (:user_id, :token_hash, DATE_ADD(NOW(), INTERVAL 30 MINUTE))'
            );
            $insert->execute([
                ':user_id' => (int) $user['id'],
                ':token_hash' => $tokenHash,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $resetUrl = appBaseUrl() . '/index.php?reset_token=' . urlencode($rawToken);
        logResetDispatch((string) $user['email'], $resetUrl);

        if (isLocalEnvironment()) {
            $devResetUrl = $resetUrl;
            $devResetToken = $rawToken;
        }
    }

    $payload = [
        'ok' => true,
        'message' => $genericMessage,
    ];

    if ($devResetUrl !== null) {
        $payload['dev_reset_url'] = $devResetUrl;
        $payload['dev_reset_token'] = $devResetToken;
    }

    jsonResponse($payload);
}

/**
 * Validates a reset token and updates the user's password inside a transaction.
 */
function handleConfirmReset(PDO $pdo, array $input): never
{
    $rawToken = trim((string) ($input['token'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $passwordConfirm = (string) ($input['password_confirm'] ?? '');

    $errors = [];
    if ($rawToken === '' || !preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
        $errors['token'] = 'Reset token is missing or malformed.';
    }
    if (strlen($password) < 8) {
        $errors['password'] = 'New password must be at least 8 characters long.';
    }
    if ($password !== $passwordConfirm) {
        $errors['password_confirm'] = 'Passwords do not match.';
    }

    if ($errors !== []) {
        jsonResponse([
            'ok' => false,
            'message' => 'Please check the reset details and try again.',
            'errors' => $errors,
        ], 422);
    }

    $tokenHash = hash('sha256', $rawToken);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT prt.id AS token_id, prt.user_id, u.status
             FROM password_reset_tokens prt
             INNER JOIN users u ON u.id = prt.user_id
             WHERE prt.token_hash = :token_hash
               AND prt.used_at IS NULL
               AND prt.expires_at > NOW()
             LIMIT 1
             FOR UPDATE'
        );
        $stmt->execute([':token_hash' => $tokenHash]);
        $record = $stmt->fetch();

        if (!is_array($record)) {
            $pdo->rollBack();
            jsonResponse([
                'ok' => false,
                'code' => 'TOKEN_INVALID',
                'message' => 'This reset token is invalid or has expired. Please request a new one.',
            ], 400);
        }

        if (($record['status'] ?? 'inactive') !== 'active') {
            $pdo->rollBack();
            jsonResponse([
                'ok' => false,
                'code' => 'ACCOUNT_INACTIVE',
                'message' => 'This account is inactive and cannot complete a password reset.',
            ], 403);
        }

        $newHash = password_hash($password, PASSWORD_DEFAULT);

        $updateUser = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :uid');
        $updateUser->execute([
            ':hash' => $newHash,
            ':uid' => (int) $record['user_id'],
        ]);

        $markUsed = $pdo->prepare(
            'UPDATE password_reset_tokens
             SET used_at = NOW()
             WHERE user_id = :uid AND used_at IS NULL'
        );
        $markUsed->execute([':uid' => (int) $record['user_id']]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    jsonResponse([
        'ok' => true,
        'message' => 'Your password has been updated. You can now sign in with your new password.',
    ]);
}

/**
 * Logs reset links locally for XAMPP development when SMTP is not configured.
 */
function logResetDispatch(string $email, string $resetUrl): void
{
    $logDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0755, true);
    }
    $entry = sprintf("[%s] Password reset for %s: %s\n", date('Y-m-d H:i:s'), $email, $resetUrl);
    @file_put_contents($logDir . DIRECTORY_SEPARATOR . 'password_resets.log', $entry, FILE_APPEND);
}
