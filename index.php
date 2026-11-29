<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/visitor.php';

startSecureSession();

$pdo = null;
$dbConnected = false;
$dbErrorNotice = null;

try {
    $pdo = getDbConnection();
    $dbConnected = true;
} catch (Throwable $e) {
    $dbConnected = false;
    $dbErrorNotice = isLocalEnvironment()
        ? $e->getMessage()
        : 'Database connection is not configured yet.';
}

$currentUser = getCurrentUser($pdo);
$currentRole = getEffectiveRole($currentUser);
$userIsAdmin = isAdmin($currentUser);
$viewerScope = getViewerPhotoScope($pdo, $currentUser);
$overview = fetchSlideshowOverview($pdo, $userIsAdmin, $viewerScope);
$settings = $overview['settings'];
$approvedCount = (int) $overview['approved_count'];
$pendingCount = (int) $overview['pending_count'];
$recentPhotos = $overview['recent_photos'];

$csrfToken = getCsrfToken();
$activePage = 'home';

$isLive = !empty($settings['slideshow_enabled']);
$allowGuestUploads = !empty($settings['allow_guest_uploads']);
$canUploadNow = $allowGuestUploads || $currentUser !== null;

$initialAuthTab = isset($_GET['auth']) && in_array($_GET['auth'], ['login', 'register', 'reset'], true)
    ? (string) $_GET['auth']
    : '';
$resetTokenParam = isset($_GET['reset_token']) ? trim((string) $_GET['reset_token']) : '';
$errorParam = isset($_GET['error']) ? (string) $_GET['error'] : '';

// Prepare hero preview slides (approved photos from DB or crisp curated placeholders).
$heroSlides = [];
foreach ($recentPhotos as $photo) {
    $heroSlides[] = [
        'title' => (string) $photo['title'],
        'caption' => (string) ($photo['caption'] ?? ''),
        'author' => (string) $photo['uploader_name'],
        'image' => (string) $photo['file_path'],
        'is_placeholder' => false,
    ];
}

if ($heroSlides === []) {
    $heroSlides = [
        [
            'title' => 'Main Atrium Arrival',
            'caption' => 'Visitor photos appear here in real time once uploaded and approved.',
            'author' => 'Showcase Preview',
            'theme' => 'aurora',
            'is_placeholder' => true,
        ],
        [
            'title' => 'Evening Keynote Crowd',
            'caption' => 'High-resolution JPG, PNG, and WebP shots scale cleanly to any screen.',
            'author' => 'Showcase Preview',
            'theme' => 'sunset',
            'is_placeholder' => true,
        ],
        [
            'title' => 'Studio Gallery Wall',
            'caption' => 'Curated moderation keeps every live projection crisp and event-ready.',
            'author' => 'Showcase Preview',
            'theme' => 'ocean',
            'is_placeholder' => true,
        ],
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= e($csrfToken) ?>">
  <title>PrismFrame — Live Visitor Photo Slideshow</title>
  <link rel="stylesheet" href="assets/css/main.css">
</head>
<body
  data-authenticated="<?= $currentUser !== null ? '1' : '0' ?>"
  data-role="<?= e($currentRole) ?>"
  data-initial-auth="<?= e($initialAuthTab) ?>"
  data-reset-token="<?= e($resetTokenParam) ?>"
>
  <?php require __DIR__ . '/includes/partials/header.php'; ?>

  <main class="page-main">
    <?php if ($errorParam === 'forbidden'): ?>
      <div class="container banner-wrap">
        <div class="notice-banner notice-warning" role="alert">
          <strong>Access restricted:</strong> The Admin Panel is only accessible to active administrator accounts.
        </div>
      </div>
    <?php endif; ?>

    <?php if (!$dbConnected || !$overview['schema_ready']): ?>
      <div class="container banner-wrap">
        <div class="notice-banner notice-info" role="status">
          <strong>Local Setup Notice:</strong>
          <?php if (!$dbConnected): ?>
            <?= e($dbErrorNotice ?? 'Configure .env from .env.example to connect MySQL (visitor_slideshow_db).') ?>
          <?php else: ?>
            Connected to MySQL, but tables are not imported yet. Run <code>database/schema.sql</code> in phpMyAdmin or MySQL CLI.
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>

    <!-- HERO & LIVE STAGE -->
    <section class="hero-section">
      <div class="container hero-grid">
        <div class="hero-content">
          <div class="hero-badges">
            <span class="pill <?= $isLive ? 'pill-live' : 'pill-standby' ?>">
              <span class="status-dot" aria-hidden="true"></span>
              <?= $isLive ? 'Live Broadcast Active' : 'Slideshow Paused' ?>
            </span>
            <span class="pill pill-role">
              <?php if ($currentUser !== null): ?>
                Signed in as @<?= e($currentUser['username']) ?> (<?= e(ucfirst($currentRole)) ?>)
              <?php else: ?>
                Browsing as Visitor
              <?php endif; ?>
            </span>
          </div>

          <h1 class="hero-title">
            Share the Moment. <span class="text-gradient">Watch It Live.</span>
          </h1>

          <p class="hero-lead">
            Welcome to <strong><?= e((string) $settings['slideshow_title']) ?></strong> — a real-time visitor photo wall
            built for live venues, showcases, and community gatherings. Snap a photo, add a caption, and see approved
            moments glide across the big screen.
          </p>

          <div class="hero-actions">
            <a href="slideshow.php" class="btn btn-primary btn-lg">
              <span>Launch Slideshow</span>
              <span aria-hidden="true">&rarr;</span>
            </a>

            <?php if ($canUploadNow): ?>
              <a href="upload.php" class="btn btn-secondary btn-lg">
                Upload Photos
              </a>
            <?php else: ?>
              <button type="button" class="btn btn-secondary btn-lg" data-open-auth="login">
                Sign In to Upload
              </button>
            <?php endif; ?>

            <?php if ($userIsAdmin): ?>
              <a href="admin.php" class="btn btn-admin btn-lg">
                Open Admin Panel
                <?php if ($pendingCount > 0): ?>
                  <span class="btn-counter"><?= $pendingCount ?> pending</span>
                <?php endif; ?>
              </a>
            <?php endif; ?>
          </div>

          <?php if ($currentUser === null): ?>
            <p class="hero-auth-hint">
              Have an account or want to track your uploads?
              <button type="button" class="link-btn" data-open-auth="login">Sign In</button>,
              <button type="button" class="link-btn" data-open-auth="register">Create Account</button>, or
              <button type="button" class="link-btn" data-open-auth="reset">Reset Password</button>.
            </p>
          <?php endif; ?>

          <dl class="hero-metrics">
            <div class="metric-item">
              <dt>Active Slides</dt>
              <dd id="metric-approved-count"><?= $approvedCount ?></dd>
            </div>
            <div class="metric-item">
              <dt>Slide Interval</dt>
              <dd><?= (int) ($settings['slideshow_seconds'] ?? 8) ?>s</dd>
            </div>
            <div class="metric-item">
              <dt>Upload Policy</dt>
              <dd><?= $allowGuestUploads ? 'Guests &amp; Members' : 'Members Only' ?></dd>
            </div>
          </dl>
        </div>

        <!-- LIVE SLIDESHOW PREVIEW STAGE -->
        <div class="hero-showcase" aria-label="Live slideshow preview">
          <div class="stage-frame" id="hero-stage-frame" data-interval="<?= (int) ($settings['slideshow_seconds'] ?? 8) * 1000 ?>">
            <div class="stage-topbar">
              <div class="stage-live-tag">
                <span class="status-dot" aria-hidden="true"></span>
                <span><?= $isLive ? 'LIVE FEED' : 'STANDBY PREVIEW' ?></span>
              </div>
              <div class="stage-controls">
                <button type="button" class="stage-btn" id="stage-prev" aria-label="Previous preview slide">&lsaquo;</button>
                <button type="button" class="stage-btn" id="stage-toggle" aria-label="Pause preview rotation">Pause</button>
                <button type="button" class="stage-btn" id="stage-next" aria-label="Next preview slide">&rsaquo;</button>
              </div>
            </div>

            <div class="stage-viewport">
              <?php foreach ($heroSlides as $idx => $slide): ?>
                <article
                  class="stage-slide <?= $idx === 0 ? 'is-active' : '' ?> <?= $slide['is_placeholder'] ? 'is-placeholder theme-' . e($slide['theme']) : '' ?>"
                  data-slide-index="<?= $idx ?>"
                >
                  <?php if (!$slide['is_placeholder']): ?>
                    <img
                      src="<?= e($slide['image']) ?>"
                      alt="<?= e($slide['title']) ?>"
                      class="stage-img"
                      loading="<?= $idx === 0 ? 'eager' : 'lazy' ?>"
                    >
                  <?php else: ?>
                    <div class="stage-art" aria-hidden="true">
                      <div class="art-orb art-orb-1"></div>
                      <div class="art-orb art-orb-2"></div>
                      <div class="art-frame-icon">
                        <svg viewBox="0 0 64 64" fill="none" xmlns="http://www.w3.org/2000/svg">
                          <rect x="6" y="12" width="52" height="40" rx="8" stroke="currentColor" stroke-width="2.5"/>
                          <circle cx="22" cy="26" r="5" fill="currentColor" fill-opacity="0.85"/>
                          <path d="M12 44L25 31L35 39L44 29L54 44" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                      </div>
                    </div>
                  <?php endif; ?>

                  <div class="stage-overlay">
                    <span class="stage-meta-pill"><?= e(ucfirst((string) $settings['transition_style'])) ?> &bull; <?= (int) ($settings['slideshow_seconds'] ?? 8) ?>s</span>
                    <h2 class="stage-slide-title"><?= e($slide['title']) ?></h2>
                    <?php if ($slide['caption'] !== ''): ?>
                      <p class="stage-slide-caption"><?= e($slide['caption']) ?></p>
                    <?php endif; ?>
                    <p class="stage-slide-author">By <?= e($slide['author']) ?></p>
                  </div>
                </article>
              <?php endforeach; ?>
            </div>

            <div class="stage-dots" role="tablist" aria-label="Preview slide selector">
              <?php foreach ($heroSlides as $idx => $slide): ?>
                <button
                  type="button"
                  class="stage-dot <?= $idx === 0 ? 'is-active' : '' ?>"
                  data-slide-target="<?= $idx ?>"
                  aria-label="Show slide <?= $idx + 1 ?>"
                ></button>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- ACTIVE SLIDESHOW RULES & STATUS -->
    <section class="section-block" aria-labelledby="rules-heading">
      <div class="container">
        <div class="section-header">
          <div>
            <p class="section-eyebrow">Live Configuration</p>
            <h2 class="section-title" id="rules-heading">Active Slideshow Rules &amp; Status</h2>
          </div>
          <button type="button" class="btn btn-ghost btn-sm" id="btn-refresh-status">
            Refresh Status
          </button>
        </div>

        <div class="rules-grid">
          <article class="rule-card">
            <div class="rule-icon <?= $isLive ? 'tone-emerald' : 'tone-amber' ?>" aria-hidden="true">
              <span class="status-dot"></span>
            </div>
            <h3 class="rule-title">Broadcast State</h3>
            <p class="rule-value" id="rule-live-state"><?= $isLive ? 'Live &amp; Broadcasting' : 'Standby Mode' ?></p>
            <p class="rule-desc">
              <?= $isLive
                ? 'The live projector display is actively cycling approved visitor photos.'
                : 'Live rotation is paused by an administrator; uploads remain queued.' ?>
            </p>
          </article>

          <article class="rule-card">
            <div class="rule-icon tone-indigo" aria-hidden="true">&#9201;</div>
            <h3 class="rule-title">Playback Timing</h3>
            <p class="rule-value" id="rule-timing">
              <?= (int) ($settings['slideshow_seconds'] ?? 8) ?>s &bull; <?= e(ucfirst((string) $settings['transition_style'])) ?>
            </p>
            <p class="rule-desc">
              Each active photo displays for <?= (int) ($settings['slideshow_seconds'] ?? 8) ?> seconds before transitioning smoothly.
            </p>
          </article>

          <article class="rule-card">
            <div class="rule-icon tone-sky" aria-hidden="true">&#128247;</div>
            <h3 class="rule-title">Upload Eligibility</h3>
            <p class="rule-value" id="rule-upload-access">
              <?= $allowGuestUploads ? 'Visitors &amp; Members' : 'Signed-In Members Only' ?>
            </p>
            <p class="rule-desc">
              <?= $allowGuestUploads
                ? 'Anyone at the venue can contribute photos immediately, with or without an account.'
                : 'Sign in or register an active member account before submitting photos.' ?>
            </p>
          </article>

          <article class="rule-card">
            <div class="rule-icon tone-violet" aria-hidden="true">&#128737;</div>
            <h3 class="rule-title">Publishing &amp; Limits</h3>
            <p class="rule-value" id="rule-moderation">Instant Live Publish</p>
            <p class="rule-desc">
              <?= (int) ($settings['min_photos_per_upload'] ?? 1) ?>&ndash;<?= (int) ($settings['max_photos_per_upload'] ?? 6) ?> photos/batch,
              <?= number_format((float) ($settings['min_file_size_mb'] ?? 0.01), 2) ?>&ndash;<?= number_format((float) ($settings['max_file_size_mb'] ?? 3), 2) ?> MB
              (<?= e(strtoupper((string) $settings['allowed_extensions'])) ?>).
            </p>
          </article>
        </div>
      </div>
    </section>

    <!-- CENTRAL ACTION HUB & UPLOAD / ROLE CARDS -->
    <section class="section-block section-alt" aria-labelledby="hub-heading">
      <div class="container">
        <div class="section-header">
          <div>
            <p class="section-eyebrow">Action Hub</p>
            <h2 class="section-title" id="hub-heading">Everything Starts Here</h2>
          </div>
          <p class="section-subtitle">
            Jump straight into contributing photos, launching the big-screen display, or managing your account.
          </p>
        </div>

        <div class="hub-grid">
          <!-- Upload Photos Card -->
          <article class="hub-card hub-card-upload">
            <div class="hub-card-top">
              <span class="hub-tag">Contribute</span>
              <span class="hub-access-tag"><?= $canUploadNow ? 'Available Now' : 'Sign In Required' ?></span>
            </div>
            <h3 class="hub-card-title">Upload Visitor Photos</h3>
            <p class="hub-card-text">
              Drop in favorite moments from your phone or laptop with a custom title and caption.
            </p>

            <div class="upload-preview-box">
              <div class="upload-preview-icon" aria-hidden="true">&#8682;</div>
              <p class="upload-preview-label">Accepted: <?= e(strtoupper((string) $settings['allowed_extensions'])) ?></p>
              <p class="upload-preview-hint">
                <?= (int) ($settings['min_photos_per_upload'] ?? 1) ?>&ndash;<?= (int) ($settings['max_photos_per_upload'] ?? 6) ?> photos &bull;
                Max <?= number_format((float) ($settings['max_file_size_mb'] ?? 3), 2) ?> MB each
              </p>
            </div>

            <div class="hub-card-footer">
              <?php if ($canUploadNow): ?>
                <a href="upload.php" class="btn btn-primary btn-block">Go to Photo Uploader</a>
              <?php else: ?>
                <button type="button" class="btn btn-primary btn-block" data-open-auth="login">
                  Sign In to Upload Photos
                </button>
              <?php endif; ?>
            </div>
          </article>

          <!-- Launch Slideshow Card -->
          <article class="hub-card">
            <div class="hub-card-top">
              <span class="hub-tag">Display</span>
              <span class="hub-access-tag"><?= $approvedCount ?> Ready</span>
            </div>
            <h3 class="hub-card-title">Fullscreen Live Slideshow</h3>
            <p class="hub-card-text">
              Open the distraction-free projector view with automatic refresh, smooth transitions, and keyboard controls.
            </p>

            <ul class="feature-checklist">
              <li>Auto-polls newly approved visitor photos</li>
              <li>Keyboard shortcuts: Space (pause), Arrows, Fullscreen</li>
              <li>Responsive framing for TVs, tablets, and laptops</li>
            </ul>

            <div class="hub-card-footer">
              <a href="slideshow.php" class="btn btn-secondary btn-block">Launch Fullscreen View</a>
            </div>
          </article>

          <!-- Role-Aware Account / Admin Card -->
          <?php if ($userIsAdmin): ?>
            <article class="hub-card hub-card-admin">
              <div class="hub-card-top">
                <span class="hub-tag hub-tag-admin">Administrator</span>
                <span class="hub-access-tag"><?= $pendingCount ?> Pending</span>
              </div>
              <h3 class="hub-card-title">Moderation &amp; Admin Panel</h3>
              <p class="hub-card-text">
                Approve or reject submitted photos, toggle live slideshow rules, and manage active/inactive user accounts.
              </p>

              <ul class="feature-checklist">
                <li>Approve pending visitor submissions</li>
                <li>Adjust interval, transition &amp; guest upload rules</li>
                <li>Activate or deactivate user accounts</li>
              </ul>

              <div class="hub-card-footer">
                <a href="admin.php" class="btn btn-admin btn-block">Open Admin Panel</a>
              </div>
            </article>
          <?php elseif ($currentUser !== null): ?>
            <article class="hub-card">
              <div class="hub-card-top">
                <span class="hub-tag">Member Account</span>
                <span class="hub-access-tag">Active</span>
              </div>
              <h3 class="hub-card-title">Signed In as @<?= e($currentUser['username']) ?></h3>
              <p class="hub-card-text">
                Your member account is active. Uploads are attributed to your username and appear in the showcase once approved.
              </p>

              <ul class="feature-checklist">
                <li>Role: Standard Member (<code>user</code>)</li>
                <li>Email: <?= e($currentUser['email']) ?></li>
                <li>Session protected with HTTP-only cookies &amp; CSRF</li>
              </ul>

              <div class="hub-card-footer hub-footer-split">
                <a href="upload.php" class="btn btn-secondary">Upload</a>
                <button type="button" class="btn btn-ghost" data-auth-logout>Sign Out</button>
              </div>
            </article>
          <?php else: ?>
            <article class="hub-card">
              <div class="hub-card-top">
                <span class="hub-tag">Account Access</span>
                <span class="hub-access-tag">Visitor Mode</span>
              </div>
              <h3 class="hub-card-title">Member &amp; Admin Sign In</h3>
              <p class="hub-card-text">
                Create a free member account to track your photo attribution, sign in, or securely reset a forgotten password.
              </p>

              <ul class="feature-checklist">
                <li>Instant registration &amp; session management</li>
                <li>Token-based password reset (30-min expiry)</li>
                <li>Inactive accounts are automatically blocked</li>
              </ul>

              <div class="hub-card-footer hub-footer-split">
                <button type="button" class="btn btn-secondary" data-open-auth="login">Sign In</button>
                <button type="button" class="btn btn-ghost" data-open-auth="register">Register</button>
              </div>
            </article>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <!-- RECENT APPROVED SHOWCASE GALLERY -->
    <section class="section-block" aria-labelledby="gallery-heading">
      <div class="container">
        <div class="section-header">
          <div>
            <p class="section-eyebrow">Recent Moments</p>
            <h2 class="section-title" id="gallery-heading"><?= $userIsAdmin ? 'Approved Visitor Showcase' : 'Your Recent Photos' ?></h2>
          </div>
          <a href="slideshow.php" class="btn btn-ghost btn-sm">View Fullscreen &rarr;</a>
        </div>

        <?php if ($recentPhotos !== []): ?>
          <div class="gallery-grid" id="recent-gallery-grid">
            <?php foreach ($recentPhotos as $photo): ?>
              <figure class="photo-card">
                <div class="photo-thumb-wrap">
                  <img
                    src="<?= e($photo['file_path']) ?>"
                    alt="<?= e($photo['title']) ?>"
                    class="photo-thumb"
                    loading="lazy"
                  >
                </div>
                <figcaption class="photo-card-body">
                  <h3 class="photo-title"><?= e($photo['title']) ?></h3>
                  <?php if (!empty($photo['caption'])): ?>
                    <p class="photo-caption"><?= e($photo['caption']) ?></p>
                  <?php endif; ?>
                  <div class="photo-meta">
                    <span>By <?= e($photo['uploader_name']) ?></span>
                    <time datetime="<?= e($photo['created_at']) ?>">
                      <?= e(date('M j, g:i A', strtotime((string) $photo['created_at']))) ?>
                    </time>
                  </div>
                </figcaption>
              </figure>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <div class="empty-showcase-card">
            <div class="empty-showcase-icon" aria-hidden="true">&#127912;</div>
            <h3><?= $userIsAdmin ? 'No Approved Photos in the Showcase Yet' : 'You Have No Photos Yet' ?></h3>
            <p>
              <?= $userIsAdmin
                ? 'Be the first to share a photo! Uploaded images appear here and in the live slideshow as soon as they are approved.'
                : 'Upload your first photo. Only your own photos are shown to you here and in the slideshow, including those from your earlier visits.' ?>
            </p>
            <div class="empty-showcase-actions">
              <?php if ($canUploadNow): ?>
                <a href="upload.php" class="btn btn-primary">Upload First Photo</a>
              <?php else: ?>
                <button type="button" class="btn btn-primary" data-open-auth="login">Sign In to Upload</button>
              <?php endif; ?>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <footer class="site-footer">
    <div class="container footer-inner">
      <p class="footer-brand">
        <strong>PrismFrame</strong> &mdash; Local Visitor Photo Slideshow (XAMPP / MySQL)
      </p>
      <div class="footer-links">
        <a href="index.php">Home</a>
        <a href="upload.php">Upload</a>
        <a href="slideshow.php">Slideshow</a>
        <?php if ($userIsAdmin): ?>
          <a href="admin.php">Admin Panel</a>
        <?php endif; ?>
      </div>
    </div>
  </footer>

  <?php require __DIR__ . '/includes/partials/auth-modal.php'; ?>

  <div class="toast-region" id="toast-region" aria-live="polite" aria-atomic="true"></div>

  <script src="assets/js/app.js" defer></script>
</body>
</html>
