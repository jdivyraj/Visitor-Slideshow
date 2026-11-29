<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/visitor.php';

startSecureSession();

$pdo = null;
$dbConnected = false;
try {
    $pdo = getDbConnection();
    $dbConnected = true;
} catch (Throwable) {
    $pdo = null;
}

$currentUser = getCurrentUser($pdo);
$currentRole = getEffectiveRole($currentUser);
$returningVisitor = findReturningVisitor($pdo);
$overview = fetchSlideshowOverview($pdo, isAdmin($currentUser), getViewerPhotoScope($pdo, $currentUser));
$settings = $overview['settings'];
$csrfToken = getCsrfToken();
$activePage = 'upload';

$allowGuestUploads = !empty($settings['allow_guest_uploads']);
$allowedExts = parseAllowedExtensions((string) ($settings['allowed_extensions'] ?? 'jpg,jpeg,png,webp'));
$minPhotos = max(1, (int) ($settings['min_photos_per_upload'] ?? 1));
$maxPhotos = max($minPhotos, (int) ($settings['max_photos_per_upload'] ?? 6));
$minMb = max(0.0, (float) ($settings['min_file_size_mb'] ?? 0.01));
$maxMb = max($minMb, (float) ($settings['max_file_size_mb'] ?? 3.00));
$maxCaption = max(40, (int) ($settings['max_caption_length'] ?? 140));

$acceptTokens = array_map(static fn(string $ext): string => '.' . $ext, $allowedExts);
if (in_array('jpg', $allowedExts, true) || in_array('jpeg', $allowedExts, true)) {
    $acceptTokens[] = 'image/jpeg';
}
if (in_array('png', $allowedExts, true)) {
    $acceptTokens[] = 'image/png';
}
if (in_array('webp', $allowedExts, true)) {
    $acceptTokens[] = 'image/webp';
}
$acceptAttr = implode(',', $acceptTokens);

$visitorBlockedReason = null;
if ($currentUser === null) {
    if (!$allowGuestUploads) {
        $visitorBlockedReason = 'Guest uploads are currently disabled by the administrator. Sign in with an active account to upload.';
    } elseif ($returningVisitor !== null) {
        if ($returningVisitor['status'] !== 'active') {
            $visitorBlockedReason = 'Your visitor profile is currently inactive and cannot upload photos.';
        } elseif (!$returningVisitor['upload_enabled']) {
            $visitorBlockedReason = 'Uploads have been disabled for your visitor profile.';
        }
    }
}

// member: account username | locked: returning visitor keeps their unique name | guest: types a name, number is added.
$nameMode = $currentUser !== null ? 'member' : ($returningVisitor !== null ? 'locked' : 'guest');
$prefilledName = $nameMode === 'member'
    ? $currentUser['username']
    : ($nameMode === 'locked' ? $returningVisitor['display_name'] : '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= e($csrfToken) ?>">
  <title>Upload Visitor Photos — PrismFrame</title>
  <link rel="stylesheet" href="assets/css/main.css">
</head>
<body data-authenticated="<?= $currentUser !== null ? '1' : '0' ?>" data-role="<?= e($currentRole) ?>">
  <?php require __DIR__ . '/includes/partials/header.php'; ?>

  <main class="page-main">
    <section class="section-block">
      <div class="container container-narrow">
        <div class="section-header">
          <div>
            <p class="section-eyebrow">Direct Live Broadcast</p>
            <h1 class="section-title">Upload Visitor Photos</h1>
          </div>
          <div class="header-action-pair">
            <a href="slideshow.php" class="btn btn-secondary btn-sm">View Slideshow</a>
            <a href="index.php" class="btn btn-ghost btn-sm">&larr; Home</a>
          </div>
        </div>

        <?php if (!$dbConnected || !$overview['schema_ready']): ?>
          <div class="notice-banner notice-info" role="status">
            <strong>Setup Required:</strong> Configure <code>.env</code> and run <code>database/schema.sql</code> before uploading photos.
          </div>
        <?php endif; ?>

        <?php if ($returningVisitor !== null && $currentUser === null && $visitorBlockedReason === null): ?>
          <div class="returning-visitor-banner" role="status">
            <span class="returning-badge">Welcome Back</span>
            <span>
              Recognized returning visitor <strong><?= e($returningVisitor['display_name']) ?></strong>
              &bull; Last seen <?= e(date('M j, g:i A', strtotime($returningVisitor['last_seen_at']))) ?>
            </span>
          </div>
        <?php endif; ?>

        <?php if ($visitorBlockedReason !== null): ?>
          <div class="hub-card">
            <h2 class="hub-card-title">Upload Access Restricted</h2>
            <p class="hub-card-text"><?= e($visitorBlockedReason) ?></p>
            <div class="hub-card-footer hub-footer-split">
              <button type="button" class="btn btn-primary" data-open-auth="login">Sign In</button>
              <a href="slideshow.php" class="btn btn-secondary">Watch Live Slideshow</a>
            </div>
          </div>
        <?php else: ?>
          <div class="upload-shell">
            <form
              class="upload-card"
              id="ajax-upload-form"
              enctype="multipart/form-data"
              novalidate
              data-allowed-exts="<?= e(implode(',', $allowedExts)) ?>"
              data-min-photos="<?= $minPhotos ?>"
              data-max-photos="<?= $maxPhotos ?>"
              data-min-mb="<?= e(number_format($minMb, 2, '.', '')) ?>"
              data-max-mb="<?= e(number_format($maxMb, 2, '.', '')) ?>"
              data-max-caption="<?= $maxCaption ?>"
            >
              <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

              <div class="form-alert" id="upload-global-alert" role="alert" hidden></div>

              <!-- Multi-Photo Dropzone & Picker -->
              <div class="form-group">
                <div class="form-label-row">
                  <label for="photo-file-input" class="form-label">
                    Select Photos (<?= $minPhotos ?>&ndash;<?= $maxPhotos ?> photos)
                  </label>
                  <span class="selection-counter" id="upload-selection-count">0 / <?= $maxPhotos ?> selected</span>
                </div>

                <label class="upload-dropzone" for="photo-file-input" id="upload-dropzone">
                  <input
                    type="file"
                    id="photo-file-input"
                    name="photos[]"
                    accept="<?= e($acceptAttr) ?>"
                    multiple
                    class="sr-only"
                  >
                  <div class="upload-preview-icon" aria-hidden="true">&#8682;</div>
                  <p class="upload-drop-title" id="upload-file-name">
                    Drop multiple photos here or click to browse
                  </p>
                  <p class="upload-preview-hint">
                    Allowed: <?= e(strtoupper(implode(', ', $allowedExts))) ?> &bull;
                    <?= number_format($minMb, 2) ?>&ndash;<?= number_format($maxMb, 2) ?> MB per photo &bull;
                    Goes straight to live slideshow
                  </p>
                </label>
                <p class="field-error" data-error-for="photos"></p>

                <div class="upload-preview-grid" id="upload-preview-grid" hidden></div>
              </div>

              <!-- Visitor Name & Optional Batch Title -->
              <div class="form-row-2">
                <div class="form-group">
                  <label for="upload-display-name" class="form-label">Your Display Name</label>
                  <input
                    type="text"
                    id="upload-display-name"
                    name="display_name"
                    class="form-input"
                    maxlength="80"
                    value="<?= e($prefilledName) ?>"
                    placeholder="e.g. Maya"
                    data-name-mode="<?= e($nameMode) ?>"
                    data-check-url="api/check_name.php"
                    autocomplete="off"
                    <?= $nameMode === 'locked' ? 'readonly' : '' ?>
                    required
                  >
                  <?php if ($nameMode === 'guest'): ?>
                    <p class="name-preview" id="upload-name-preview" aria-live="polite">
                      Type your name &mdash; a unique number is added automatically (e.g. Maya203).
                    </p>
                  <?php elseif ($nameMode === 'locked'): ?>
                    <p class="name-preview is-locked" id="upload-name-preview">
                      This is your unique visitor name from your first upload. Your earlier photos stay linked to it.
                    </p>
                  <?php endif; ?>
                  <p class="field-error" data-error-for="display_name"></p>
                </div>

                <div class="form-group">
                  <label for="upload-title" class="form-label">Moment Title (Optional)</label>
                  <input
                    type="text"
                    id="upload-title"
                    name="title"
                    class="form-input"
                    maxlength="120"
                    placeholder="Auto-filled from photo name if blank"
                  >
                  <p class="field-error" data-error-for="title"></p>
                </div>
              </div>

              <!-- Caption -->
              <div class="form-group">
                <div class="form-label-row">
                  <label for="upload-caption" class="form-label">Caption (Optional)</label>
                  <span class="char-counter" id="upload-caption-counter">0 / <?= $maxCaption ?></span>
                </div>
                <textarea
                  id="upload-caption"
                  name="caption"
                  class="form-input"
                  rows="2"
                  maxlength="<?= $maxCaption ?>"
                  placeholder="Share a short note to display beneath your photos..."
                ></textarea>
                <p class="field-error" data-error-for="caption"></p>
              </div>

              <!-- Required Public-Display Consent -->
              <div class="consent-box">
                <label class="consent-label" for="upload-public-consent">
                  <input
                    type="checkbox"
                    id="upload-public-consent"
                    name="public_consent"
                    value="1"
                    required
                  >
                  <span>
                    <strong>Public Slideshow Consent (Required):</strong>
                    I confirm these photos are appropriate to share and agree to display them immediately on the public live visitor slideshow with my display name.
                  </span>
                </label>
                <p class="field-error" data-error-for="public_consent"></p>
              </div>

              <!-- Upload Progress Bar -->
              <div class="upload-progress-wrap" id="upload-progress-wrap" hidden>
                <div class="upload-progress-meta">
                  <span>Uploading photos...</span>
                  <span id="upload-progress-pct">0%</span>
                </div>
                <div class="upload-progress-track">
                  <div class="upload-progress-bar" id="upload-progress-bar" style="width: 0%"></div>
                </div>
              </div>

              <div class="upload-card-footer">
                <p class="auth-footnote">
                  Unique batch &amp; filenames are generated automatically so concurrent uploads stay safe.
                </p>
                <button type="submit" class="btn btn-primary btn-lg" id="btn-submit-upload">
                  <span class="btn-label">Upload &amp; Publish Live</span>
                </button>
              </div>
            </form>

            <!-- Post-Upload Live Confirmation & Immediate Slideshow CTA -->
            <div class="upload-success-panel" id="upload-success-panel" hidden>
              <div class="success-panel-head">
                <span class="pill pill-live">
                  <span class="status-dot" aria-hidden="true"></span>
                  Live on Slideshow Now
                </span>
                <span class="batch-id-tag" id="success-batch-id"></span>
              </div>
              <h2 class="hub-card-title" id="success-heading">Photos Published!</h2>
              <p class="hub-card-text" id="success-subtext"></p>

              <div class="upload-result-thumbs" id="upload-result-thumbs"></div>

              <div class="success-panel-actions">
                <a href="slideshow.php" class="btn btn-primary btn-lg" id="btn-launch-live-slideshow">
                  Start / View Live Slideshow &rarr;
                </a>
                <button type="button" class="btn btn-secondary btn-lg" id="btn-upload-another">
                  Upload More Photos
                </button>
              </div>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <?php require __DIR__ . '/includes/partials/auth-modal.php'; ?>
  <div class="toast-region" id="toast-region" aria-live="polite" aria-atomic="true"></div>
  <script src="assets/js/app.js" defer></script>
</body>
</html>
