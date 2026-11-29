<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/visitor.php';

startSecureSession();

$pdo = null;
try {
    $pdo = getDbConnection();
} catch (Throwable) {
    $pdo = null;
}

$currentUser = getCurrentUser($pdo);
$currentRole = getEffectiveRole($currentUser);
$overview = fetchSlideshowOverview($pdo, false, getViewerPhotoScope($pdo, $currentUser));
$settings = $overview['settings'];

$slideshowTitle = (string) ($settings['slideshow_title'] ?? 'Live Visitor Showcase');
$slideshowEnabled = !empty($settings['slideshow_enabled']);
$slideshowSeconds = max(3, (int) ($settings['slideshow_seconds'] ?? 8));
$transitionStyle = (string) ($settings['transition_style'] ?? 'fade');
$batchParam = isset($_GET['batch']) ? trim((string) $_GET['batch']) : '';
?>
<!DOCTYPE html>
<html lang="en" class="slideshow-html">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Live Slideshow — <?= e($slideshowTitle) ?></title>
  <link rel="stylesheet" href="assets/css/main.css">
</head>
<body
  class="slideshow-body"
  data-authenticated="<?= $currentUser !== null ? '1' : '0' ?>"
  data-role="<?= e($currentRole) ?>"
  data-batch="<?= e($batchParam) ?>"
>
  <div
    class="slideshow-shell"
    id="live-slideshow-shell"
    data-transition="<?= e($transitionStyle) ?>"
    data-seconds="<?= $slideshowSeconds ?>"
  >
    <!-- Auto-hiding top HUD for TV / Projector / Monitor -->
    <header class="slideshow-hud" id="slideshow-hud">
      <div class="slideshow-hud-left">
        <a href="index.php" class="stage-btn stage-btn-link">&larr; Home</a>
        <a href="upload.php" class="stage-btn stage-btn-link">+ Upload</a>

        <span class="status-pill <?= $slideshowEnabled ? 'is-live' : 'is-standby' ?>" id="fs-status-pill">
          <span class="status-dot" aria-hidden="true"></span>
          <span id="fs-status-label"><?= $slideshowEnabled ? 'LIVE' : 'STANDBY' ?></span>
        </span>

        <span class="slideshow-hud-title" id="fs-slideshow-title"><?= e($slideshowTitle) ?></span>

        <span class="fs-notice-pill" id="fs-live-alert" hidden></span>
      </div>

      <div class="slideshow-hud-actions">
        <span class="fs-counter-pill" id="fs-counter">0 / 0</span>
        <button type="button" class="stage-btn" id="fs-prev" aria-label="Previous slide">&lsaquo; Prev</button>
        <button type="button" class="stage-btn" id="fs-toggle" aria-label="Pause or resume slideshow">Pause</button>
        <button type="button" class="stage-btn" id="fs-next" aria-label="Next slide">Next &rsaquo;</button>
        <button type="button" class="stage-btn stage-btn-accent" id="fs-fullscreen" aria-label="Toggle fullscreen (F)">
          Fullscreen <kbd class="kbd-hint">F</kbd>
        </button>
      </div>
    </header>

    <!-- 100vw x 100dvh Stage -->
    <main class="slideshow-canvas" id="slideshow-canvas">
      <div class="fs-stage" id="fs-stage" aria-live="polite"></div>

      <!-- Standby / Empty / Connection Retrying Fallback Overlay -->
      <section class="fs-state-overlay" id="fs-state-overlay" aria-live="polite">
        <div class="fs-state-card">
          <div class="fs-state-icon" id="fs-state-icon" aria-hidden="true">&#9654;</div>
          <h1 class="fs-state-title" id="fs-state-title">Loading Live Slideshow&hellip;</h1>
          <p class="fs-state-desc" id="fs-state-desc">
            Connecting to the live visitor photo feed.
          </p>
          <div class="fs-state-actions" id="fs-state-actions">
            <a href="upload.php" class="btn btn-primary" id="fs-state-upload-btn">Upload Photos</a>
            <button type="button" class="btn btn-secondary" id="fs-state-retry-btn" hidden>Retry Now</button>
          </div>
        </div>
      </section>
    </main>

    <!-- Bottom Slide Timing Progress Bar -->
    <div class="fs-progress-track" aria-hidden="true">
      <div class="fs-progress-bar" id="fs-progress-bar"></div>
    </div>
  </div>

  <script src="assets/js/slideshow.js" defer></script>
</body>
</html>
