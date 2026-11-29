<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/visitor.php';

startSecureSession();

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jsonResponse(['ok' => false, 'message' => 'Method not allowed.'], 405);
}

// Detect PHP post_max_size overflow before CSRF check, since PHP drops $_POST/$_FILES when exceeded.
$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 0 && $_POST === [] && $_FILES === []) {
    jsonResponse([
        'ok' => false,
        'code' => 'POST_TOO_LARGE',
        'message' => 'Total upload batch exceeds PHP post_max_size limit (' . (string) ini_get('post_max_size') . '). Upload fewer or smaller photos.',
    ], 413);
}

if (!verifyCsrfToken(extractCsrfFromRequest($_POST))) {
    jsonResponse([
        'ok' => false,
        'code' => 'INVALID_CSRF',
        'message' => 'Security token expired or invalid. Please refresh and try again.',
        'csrf_token' => getCsrfToken(),
    ], 403);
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

$currentUser = getCurrentUser($pdo);
$overview = fetchSlideshowOverview($pdo, false, getViewerPhotoScope($pdo, $currentUser));

if (!$overview['schema_ready']) {
    jsonResponse([
        'ok' => false,
        'code' => 'SCHEMA_NOT_READY',
        'message' => 'Database tables are not initialized. Run database/schema.sql first.',
    ], 503);
}

$settings = $overview['settings'];
$allowGuestUploads = !empty($settings['allow_guest_uploads']);
$returningVisitor = findReturningVisitor($pdo);

// Enforce access: either an active authenticated user OR guest uploads enabled with active visitor + upload_enabled = 1.
if ($currentUser === null) {
    if (!$allowGuestUploads) {
        jsonResponse([
            'ok' => false,
            'code' => 'AUTH_REQUIRED',
            'message' => 'Guest uploads are disabled. Please sign in with an active account to upload.',
        ], 403);
    }
    if ($returningVisitor !== null) {
        if ($returningVisitor['status'] !== 'active') {
            jsonResponse([
                'ok' => false,
                'code' => 'VISITOR_INACTIVE',
                'message' => 'Your visitor profile is inactive and cannot upload photos.',
            ], 403);
        }
        if (!$returningVisitor['upload_enabled']) {
            jsonResponse([
                'ok' => false,
                'code' => 'VISITOR_UPLOAD_DISABLED',
                'message' => 'Photo uploads have been disabled for your visitor profile.',
            ], 403);
        }
    }
}

// Extract and validate form fields
$displayName = trim((string) ($_POST['display_name'] ?? ''));
$visitorNameLocked = false;
if ($currentUser !== null) {
    if ($displayName === '') {
        $displayName = $currentUser['username'];
    }
} elseif ($returningVisitor !== null) {
    // A returning visitor keeps the unique name they were given on their first upload.
    $displayName = $returningVisitor['display_name'];
    $visitorNameLocked = true;
}

$caption = trim((string) ($_POST['caption'] ?? ''));
$batchTitle = trim((string) ($_POST['title'] ?? ''));
$consentRaw = strtolower(trim((string) ($_POST['public_consent'] ?? '')));
$hasConsent = in_array($consentRaw, ['1', 'true', 'on', 'yes'], true);

$maxCaptionLen = max(40, (int) ($settings['max_caption_length'] ?? 140));
$errors = [];

if ($currentUser !== null || $visitorNameLocked) {
    if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 80) {
        $errors['display_name'] = 'Please enter your display name (2-80 characters).';
    }
} elseif (!isValidVisitorBaseName(normalizeVisitorBaseName($displayName))) {
    // New visitor: the unique number is appended automatically, so only the name part is validated.
    $errors['display_name'] = 'Please enter a name with at least 2 characters including a letter (a number is added for you).';
}
if (!$hasConsent) {
    $errors['public_consent'] = 'You must agree to public slideshow display before uploading.';
}
if (mb_strlen($caption) > $maxCaptionLen) {
    $errors['caption'] = sprintf('Caption must be %d characters or fewer.', $maxCaptionLen);
}
if (mb_strlen($batchTitle) > 120) {
    $errors['title'] = 'Title must be 120 characters or fewer.';
}

// Validate slideshow_settings limits
$allowedExts = parseAllowedExtensions((string) ($settings['allowed_extensions'] ?? 'jpg,jpeg,png,webp'));
$minPhotos = max(1, (int) ($settings['min_photos_per_upload'] ?? 1));
$maxPhotos = max($minPhotos, (int) ($settings['max_photos_per_upload'] ?? 6));
$minMb = max(0.0, (float) ($settings['min_file_size_mb'] ?? 0.01));
$maxMb = max($minMb, (float) ($settings['max_file_size_mb'] ?? 3.00));
$minBytes = (int) floor($minMb * 1024 * 1024);
$maxBytes = (int) ceil($maxMb * 1024 * 1024);

$files = normalizeUploadedFiles($_FILES['photos'] ?? ($_FILES['photo'] ?? null));

if (count($files) < $minPhotos) {
    $errors['photos'] = sprintf('Please select at least %d photo%s to upload.', $minPhotos, $minPhotos === 1 ? '' : 's');
} elseif (count($files) > $maxPhotos) {
    $errors['photos'] = sprintf('You can upload at most %d photos per batch.', $maxPhotos);
}

if ($errors !== []) {
    jsonResponse([
        'ok' => false,
        'message' => 'Please fix the highlighted upload details.',
        'errors' => $errors,
        'csrf_token' => getCsrfToken(),
    ], 422);
}

$mimeToExtMap = [
    'image/jpeg' => ['jpg', 'jpeg'],
    'image/png' => ['png'],
    'image/webp' => ['webp'],
];

$finfo = new finfo(FILEINFO_MIME_TYPE);
$validatedFiles = [];
$fileErrors = [];

foreach ($files as $idx => $file) {
    $origName = (string) ($file['name'] ?? ('photo_' . ($idx + 1)));
    $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

    if ($errCode !== UPLOAD_ERR_OK) {
        $fileErrors[] = sprintf('%s: %s', $origName, uploadErrorMessage($errCode));
        continue;
    }

    $sizeBytes = (int) ($file['size'] ?? 0);
    if ($sizeBytes < $minBytes) {
        $fileErrors[] = sprintf('%s is smaller than the minimum %.2f MB requirement.', $origName, $minMb);
        continue;
    }
    if ($sizeBytes > $maxBytes) {
        $fileErrors[] = sprintf('%s exceeds the %.2f MB maximum file size.', $origName, $maxMb);
        continue;
    }

    $origExt = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if (!in_array($origExt, $allowedExts, true)) {
        $fileErrors[] = sprintf('%s has an unsupported extension (.%s). Allowed: %s.', $origName, $origExt ?: 'none', implode(', ', $allowedExts));
        continue;
    }

    $tmpPath = (string) $file['tmp_name'];
    $detectedMime = $finfo->file($tmpPath) ?: '';
    if (!isset($mimeToExtMap[$detectedMime])) {
        $fileErrors[] = sprintf('%s is not a valid JPG, PNG, or WebP image.', $origName);
        continue;
    }

    $matchedExts = array_intersect($mimeToExtMap[$detectedMime], $allowedExts);
    if ($matchedExts === []) {
        $fileErrors[] = sprintf('%s MIME type (%s) is not permitted by current settings.', $origName, $detectedMime);
        continue;
    }

    $imgInfo = @getimagesize($tmpPath);
    if ($imgInfo === false || empty($imgInfo[0]) || empty($imgInfo[1])) {
        $fileErrors[] = sprintf('%s appears corrupted or unreadable as an image.', $origName);
        continue;
    }

    $canonicalExt = $origExt === 'jpeg' && in_array('jpeg', $allowedExts, true)
        ? 'jpeg'
        : $matchedExts[array_key_first($matchedExts)];

    $validatedFiles[] = [
        'tmp_name' => $tmpPath,
        'original_filename' => mb_substr(basename($origName), 0, 255),
        'canonical_ext' => $canonicalExt,
        'mime_type' => $detectedMime,
        'size_bytes' => $sizeBytes,
        'derived_title' => derivePhotoTitle($batchTitle, $origName, $idx + 1, count($files)),
    ];
}

if ($fileErrors !== []) {
    jsonResponse([
        'ok' => false,
        'message' => $fileErrors[0],
        'errors' => ['photos' => implode(' ', $fileErrors)],
        'file_errors' => $fileErrors,
        'csrf_token' => getCsrfToken(),
    ], 422);
}

$uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads';
if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true)) {
    jsonResponse([
        'ok' => false,
        'message' => 'Server could not create the uploads directory.',
    ], 500);
}

$batchId = generateUploadBatchId();
$movedFiles = [];
$storedItems = [];

try {
    foreach ($validatedFiles as $vf) {
        $storedFilename = sprintf(
            'vss_%s_%s.%s',
            date('Ymd_His'),
            bin2hex(random_bytes(12)),
            $vf['canonical_ext']
        );
        $destPath = $uploadDir . DIRECTORY_SEPARATOR . $storedFilename;

        if (!move_uploaded_file($vf['tmp_name'], $destPath)) {
            throw new RuntimeException('Failed to store uploaded file: ' . $vf['original_filename']);
        }

        $movedFiles[] = $destPath;
        $storedItems[] = [
            'original_filename' => $vf['original_filename'],
            'stored_filename' => $storedFilename,
            'file_path' => 'uploads/' . $storedFilename,
            'mime_type' => $vf['mime_type'],
            'size_bytes' => $vf['size_bytes'],
            'title' => $vf['derived_title'],
        ];
    }

    $pdo->beginTransaction();

    $visitor = null;
    $visitorId = null;
    if ($currentUser === null) {
        $visitor = resolveOrCreateVisitor($pdo, $displayName, false);
        $visitorId = $visitor['id'];
        $effectiveUploaderName = $visitor['display_name'];
    } else {
        // Keep registered user uploads decoupled from any shared browser visitor cookie.
        $effectiveUploaderName = $displayName;
    }

    $batchStmt = $pdo->prepare(
        'INSERT INTO upload_batches (id, visitor_id, user_id, display_name, photo_count, public_consent, consented_at)
         VALUES (:id, :visitor_id, :user_id, :display_name, :photo_count, 1, NOW())'
    );
    $batchStmt->execute([
        ':id' => $batchId,
        ':visitor_id' => $visitorId,
        ':user_id' => $currentUser !== null ? (int) $currentUser['id'] : null,
        ':display_name' => $effectiveUploaderName,
        ':photo_count' => count($storedItems),
    ]);

    // Valid uploads go straight to 'active' for immediate live slideshow playback.
    $photoStmt = $pdo->prepare(
        "INSERT INTO photos (
            user_id, visitor_id, upload_batch_id, uploader_name, title, caption,
            original_filename, stored_filename, file_path, mime_type, file_size_bytes,
            public_consent, consented_at, status
         ) VALUES (
            :user_id, :visitor_id, :upload_batch_id, :uploader_name, :title, :caption,
            :original_filename, :stored_filename, :file_path, :mime_type, :file_size_bytes,
            1, NOW(), 'active'
         )"
    );

    $responsePhotos = [];
    foreach ($storedItems as $item) {
        $photoStmt->execute([
            ':user_id' => $currentUser !== null ? (int) $currentUser['id'] : null,
            ':visitor_id' => $visitorId,
            ':upload_batch_id' => $batchId,
            ':uploader_name' => $effectiveUploaderName,
            ':title' => $item['title'],
            ':caption' => $caption !== '' ? $caption : null,
            ':original_filename' => $item['original_filename'],
            ':stored_filename' => $item['stored_filename'],
            ':file_path' => $item['file_path'],
            ':mime_type' => $item['mime_type'],
            ':file_size_bytes' => $item['size_bytes'],
        ]);

        $responsePhotos[] = [
            'id' => (int) $pdo->lastInsertId(),
            'title' => $item['title'],
            'file_path' => $item['file_path'],
            'stored_filename' => $item['stored_filename'],
            'size_bytes' => $item['size_bytes'],
        ];
    }

    $pdo->commit();

    // Issue returning-visitor cookie only after the DB transaction commits.
    if ($visitor !== null && !empty($visitor['cookie_token'])) {
        setVisitorTokenCookie((string) $visitor['cookie_token']);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach ($movedFiles as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    $status = ($e instanceof RuntimeException && $e->getCode() === 403) ? 403 : 500;
    jsonResponse([
        'ok' => false,
        'message' => $status === 403
            ? $e->getMessage()
            : (isLocalEnvironment() ? $e->getMessage() : 'Upload failed while saving photos.'),
        'csrf_token' => getCsrfToken(),
    ], $status);
}

$count = count($responsePhotos);
jsonResponse([
    'ok' => true,
    'message' => sprintf(
        '%d photo%s uploaded and added straight to the live slideshow!',
        $count,
        $count === 1 ? '' : 's'
    ),
    'upload_batch_id' => $batchId,
    'slideshow_url' => 'slideshow.php?batch=' . urlencode($batchId),
    'visitor' => [
        'display_name' => $effectiveUploaderName,
        'is_returning' => $visitor !== null ? $visitor['is_returning'] : false,
        'is_member' => $currentUser !== null,
    ],
    'photos' => $responsePhotos,
    'csrf_token' => getCsrfToken(),
], 201);

/**
 * Normalizes PHP single or multi-file $_FILES entries into a flat list.
 */
function normalizeUploadedFiles(?array $fileInput): array
{
    if ($fileInput === null || !isset($fileInput['name'])) {
        return [];
    }

    if (!is_array($fileInput['name'])) {
        return ((int) ($fileInput['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE)
            ? []
            : [$fileInput];
    }

    $normalized = [];
    $total = count($fileInput['name']);
    for ($i = 0; $i < $total; $i++) {
        $err = (int) ($fileInput['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        $name = (string) ($fileInput['name'][$i] ?? '');
        if ($err === UPLOAD_ERR_NO_FILE && $name === '') {
            continue;
        }
        $normalized[] = [
            'name' => $name,
            'type' => $fileInput['type'][$i] ?? '',
            'tmp_name' => $fileInput['tmp_name'][$i] ?? '',
            'error' => $err,
            'size' => $fileInput['size'][$i] ?? 0,
        ];
    }
    return $normalized;
}

function uploadErrorMessage(int $code): string
{
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File exceeds server upload size limit.',
        UPLOAD_ERR_PARTIAL => 'File was only partially uploaded.',
        UPLOAD_ERR_NO_TMP_DIR => 'Missing server temporary folder.',
        UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
        default => 'Unexpected upload error.',
    };
}

function derivePhotoTitle(string $batchTitle, string $origName, int $index, int $total): string
{
    if ($batchTitle !== '') {
        return $total > 1
            ? mb_substr(sprintf('%s (%d/%d)', $batchTitle, $index, $total), 0, 120)
            : mb_substr($batchTitle, 0, 120);
    }

    $base = pathinfo($origName, PATHINFO_FILENAME);
    $clean = trim((string) preg_replace('/[_-]+/', ' ', $base));
    if ($clean === '') {
        $clean = 'Visitor Moment #' . $index;
    }
    return mb_substr(ucwords($clean), 0, 120);
}
