<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/visitor.php';

startSecureSession();

try {
    $pdo = getDbConnection();
} catch (Throwable) {
    header('Location: index.php?error=forbidden');
    exit;
}

// Strict server-side authorization: only active authenticated admins may access admin.php.
$currentUser = requireAdminUser($pdo, false);
$currentRole = getEffectiveRole($currentUser);
$csrfToken = getCsrfToken();
$activePage = 'admin';

$overview = fetchSlideshowOverview($pdo, true, getViewerPhotoScope($pdo, $currentUser));
$settings = $overview['settings'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= e($csrfToken) ?>">
  <title>Admin Console — PrismFrame</title>
  <link rel="stylesheet" href="assets/css/main.css">
</head>
<body
  data-authenticated="1"
  data-role="admin"
  data-current-admin-id="<?= (int) $currentUser['id'] ?>"
>
  <?php require __DIR__ . '/includes/partials/header.php'; ?>

  <main class="page-main">
    <section class="section-block">
      <div class="container">
        <div class="section-header">
          <div>
            <p class="section-eyebrow">Administrator Console</p>
            <h1 class="section-title">Live Slideshow, Users &amp; Visitor Controls</h1>
          </div>
          <div class="header-action-pair">
            <button type="button" class="btn btn-secondary btn-sm" id="btn-admin-refresh">Refresh Data</button>
            <a href="slideshow.php" class="btn btn-primary btn-sm">Launch Slideshow</a>
            <a href="index.php" class="btn btn-ghost btn-sm">&larr; Home</a>
          </div>
        </div>

        <!-- KPI Summary Strip -->
        <div class="admin-kpi-grid">
          <article class="kpi-card">
            <span class="kpi-label">Active / Total Photos</span>
            <strong class="kpi-value" id="kpi-photos">&mdash;</strong>
          </article>
          <article class="kpi-card">
            <span class="kpi-label">Active / Total Users</span>
            <strong class="kpi-value" id="kpi-users">&mdash;</strong>
          </article>
          <article class="kpi-card">
            <span class="kpi-label">Active / Total Visitors</span>
            <strong class="kpi-value" id="kpi-visitors">&mdash;</strong>
          </article>
          <article class="kpi-card">
            <span class="kpi-label">Slideshow Status</span>
            <strong class="kpi-value" id="kpi-broadcast">
              <?= !empty($settings['slideshow_enabled']) ? 'Live (' . (int) ($settings['slideshow_seconds'] ?? 8) . 's)' : 'Disabled' ?>
            </strong>
          </article>
        </div>

        <div class="admin-grid">
          <!-- 1. SLIDESHOW SETTINGS (AJAX) -->
          <section class="hub-card" aria-labelledby="adm-settings-heading">
            <div class="admin-card-head">
              <div>
                <h2 class="hub-card-title" id="adm-settings-heading">Slideshow &amp; Upload Settings</h2>
                <p class="admin-card-sub">Changes apply immediately across the upload page and live feed.</p>
              </div>
            </div>

            <div class="form-alert" id="admin-settings-alert" role="alert" hidden></div>

            <form id="admin-settings-form" class="admin-form" novalidate>
              <div class="form-group">
                <label for="adm-title" class="form-label">Slideshow Title</label>
                <input
                  type="text"
                  id="adm-title"
                  name="slideshow_title"
                  class="form-input"
                  maxlength="120"
                  value="<?= e((string) $settings['slideshow_title']) ?>"
                  required
                >
                <p class="field-error" data-error-for="slideshow_title"></p>
              </div>

              <div class="form-row-2">
                <div class="form-group">
                  <label for="adm-seconds" class="form-label">Slide Duration (seconds)</label>
                  <input
                    type="number"
                    id="adm-seconds"
                    name="slideshow_seconds"
                    class="form-input"
                    min="3"
                    max="120"
                    value="<?= (int) ($settings['slideshow_seconds'] ?? 8) ?>"
                    required
                  >
                  <p class="field-error" data-error-for="slideshow_seconds"></p>
                </div>

                <div class="form-group">
                  <label for="adm-transition" class="form-label">Transition Style</label>
                  <select id="adm-transition" name="transition_style" class="form-input">
                    <?php foreach (['fade', 'slide', 'zoom'] as $opt): ?>
                      <option value="<?= $opt ?>" <?= ($settings['transition_style'] ?? 'fade') === $opt ? 'selected' : '' ?>>
                        <?= ucfirst($opt) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                  <p class="field-error" data-error-for="transition_style"></p>
                </div>
              </div>

              <div class="form-row-2">
                <div class="form-group">
                  <label for="adm-min-photos" class="form-label">Min Photos / Upload</label>
                  <input
                    type="number"
                    id="adm-min-photos"
                    name="min_photos_per_upload"
                    class="form-input"
                    min="1"
                    max="20"
                    value="<?= (int) ($settings['min_photos_per_upload'] ?? 1) ?>"
                    required
                  >
                  <p class="field-error" data-error-for="min_photos_per_upload"></p>
                </div>

                <div class="form-group">
                  <label for="adm-max-photos" class="form-label">Max Photos / Upload</label>
                  <input
                    type="number"
                    id="adm-max-photos"
                    name="max_photos_per_upload"
                    class="form-input"
                    min="1"
                    max="30"
                    value="<?= (int) ($settings['max_photos_per_upload'] ?? 6) ?>"
                    required
                  >
                  <p class="field-error" data-error-for="max_photos_per_upload"></p>
                </div>
              </div>

              <div class="form-row-2">
                <div class="form-group">
                  <label for="adm-min-mb" class="form-label">Min File Size (MB)</label>
                  <input
                    type="number"
                    id="adm-min-mb"
                    name="min_file_size_mb"
                    class="form-input"
                    step="0.01"
                    min="0.01"
                    max="25"
                    value="<?= e(number_format((float) ($settings['min_file_size_mb'] ?? 0.01), 2, '.', '')) ?>"
                    required
                  >
                  <p class="field-error" data-error-for="min_file_size_mb"></p>
                </div>

                <div class="form-group">
                  <label for="adm-max-mb" class="form-label">Max File Size (MB)</label>
                  <input
                    type="number"
                    id="adm-max-mb"
                    name="max_file_size_mb"
                    class="form-input"
                    step="0.1"
                    min="0.1"
                    max="25"
                    value="<?= e(number_format((float) ($settings['max_file_size_mb'] ?? 3.00), 2, '.', '')) ?>"
                    required
                  >
                  <p class="field-error" data-error-for="max_file_size_mb"></p>
                </div>
              </div>

              <div class="form-row-2">
                <div class="form-group">
                  <label for="adm-extensions" class="form-label">Allowed Extensions</label>
                  <input
                    type="text"
                    id="adm-extensions"
                    name="allowed_extensions"
                    class="form-input form-input-mono"
                    value="<?= e((string) ($settings['allowed_extensions'] ?? 'jpg,jpeg,png,webp')) ?>"
                    placeholder="jpg,jpeg,png,webp"
                    required
                  >
                  <p class="field-error" data-error-for="allowed_extensions"></p>
                </div>

                <div class="form-group">
                  <label for="adm-max-caption" class="form-label">Max Caption Length</label>
                  <input
                    type="number"
                    id="adm-max-caption"
                    name="max_caption_length"
                    class="form-input"
                    min="40"
                    max="240"
                    value="<?= (int) ($settings['max_caption_length'] ?? 140) ?>"
                    required
                  >
                  <p class="field-error" data-error-for="max_caption_length"></p>
                </div>
              </div>

              <div class="admin-switch-stack">
                <label class="switch-row" for="adm-slideshow-enabled">
                  <input
                    type="checkbox"
                    id="adm-slideshow-enabled"
                    name="slideshow_enabled"
                    value="1"
                    <?= !empty($settings['slideshow_enabled']) ? 'checked' : '' ?>
                  >
                  <span><strong>slideshow_enabled</strong> &mdash; Enable live slideshow playback</span>
                </label>

                <label class="switch-row" for="adm-guest-uploads">
                  <input
                    type="checkbox"
                    id="adm-guest-uploads"
                    name="allow_guest_uploads"
                    value="1"
                    <?= !empty($settings['allow_guest_uploads']) ? 'checked' : '' ?>
                  >
                  <span>Allow guest/visitor uploads without login</span>
                </label>
              </div>

              <button type="submit" class="btn btn-primary btn-block" id="btn-save-settings">
                <span class="btn-label">Save Slideshow Settings</span>
              </button>
            </form>
          </section>

          <!-- 2. USERS MANAGEMENT (AJAX) -->
          <section class="hub-card" aria-labelledby="adm-users-heading">
            <div class="admin-card-head">
              <div>
                <h2 class="hub-card-title" id="adm-users-heading">Registered Users</h2>
                <p class="admin-card-sub">Toggle <code>users.status</code> between active and inactive.</p>
              </div>
              <div class="admin-filter-group">
                <input
                  type="search"
                  id="users-search"
                  class="form-input form-input-sm"
                  placeholder="Search user..."
                  aria-label="Filter users by username or email"
                >
                <select id="users-status-filter" class="form-input form-input-sm" aria-label="Filter users by status">
                  <option value="all">All</option>
                  <option value="active">Active</option>
                  <option value="inactive">Inactive</option>
                </select>
              </div>
            </div>

            <div class="table-wrap">
              <table class="data-table">
                <thead>
                  <tr>
                    <th>User</th>
                    <th>Role</th>
                    <th>Photos</th>
                    <th>Status</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody id="admin-users-tbody">
                  <tr>
                    <td colspan="5" class="muted-text">Loading users...</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </section>
        </div>

        <!-- 3. RETURNING VISITORS & VISITOR_ACCESS MANAGEMENT (AJAX) -->
        <section class="hub-card admin-section-card" aria-labelledby="adm-visitors-heading">
          <div class="admin-card-head">
            <div>
              <h2 class="hub-card-title" id="adm-visitors-heading">Visitors &amp; Access Permissions</h2>
              <p class="admin-card-sub">
                Manage <code>visitors.status</code>, <code>visitor_access.upload_enabled</code>, and <code>visitor_access.slideshow_enabled</code>.
              </p>
            </div>
            <div class="admin-filter-group">
              <input
                type="search"
                id="visitors-search"
                class="form-input form-input-sm"
                placeholder="Search visitor..."
                aria-label="Filter visitors by display name"
              >
              <select id="visitors-status-filter" class="form-input form-input-sm" aria-label="Filter visitors by status">
                <option value="all">All</option>
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
              </select>
            </div>
          </div>

          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th>Display Name</th>
                  <th>Photos</th>
                  <th>Last Seen</th>
                  <th>Visitor Status</th>
                  <th>Upload Enabled</th>
                  <th>Slideshow Enabled</th>
                </tr>
              </thead>
              <tbody id="admin-visitors-tbody">
                <tr>
                  <td colspan="6" class="muted-text">Loading visitors...</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <!-- 4. UPLOADED PHOTOS & UPLOADER DETAILS (AJAX) -->
        <section class="hub-card admin-section-card" aria-labelledby="adm-photos-heading">
          <div class="admin-card-head">
            <div>
              <h2 class="hub-card-title" id="adm-photos-heading">Photos &amp; Uploader Details</h2>
              <p class="admin-card-sub">
                Toggle <code>photos.status</code> between <code>active</code> and <code>inactive</code>. Inactive photos are excluded from the live slideshow immediately.
              </p>
            </div>
            <div class="admin-filter-group">
              <select id="photos-uploader-filter" class="form-input form-input-sm" aria-label="Filter photos by uploader type">
                <option value="all">All Uploaders</option>
                <option value="user">Registered Users</option>
                <option value="visitor">Visitors</option>
              </select>
              <select id="photos-status-filter" class="form-input form-input-sm" aria-label="Filter photos by status">
                <option value="all">All Statuses</option>
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
              </select>
            </div>
          </div>

          <div class="gallery-grid" id="admin-photos-grid">
            <p class="muted-text">Loading photos...</p>
          </div>
        </section>
      </div>
    </section>
  </main>

  <div class="toast-region" id="toast-region" aria-live="polite" aria-atomic="true"></div>

  <script src="assets/js/app.js" defer></script>
  <script src="assets/js/admin.js" defer></script>
</body>
</html>
