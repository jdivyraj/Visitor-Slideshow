<?php
/**
 * Shared top navigation bar.
 * Expects: $currentUser (?array), $settings (array), $activePage (string).
 */
$currentRole = getEffectiveRole($currentUser ?? null);
$userIsAdmin = isAdmin($currentUser ?? null);
$isLive = !empty($settings['slideshow_enabled']);
$activePage = $activePage ?? 'home';
$displayTitle = (string) ($settings['slideshow_title'] ?? 'Live Visitor Showcase');
?>
<header class="site-header" id="site-header">
  <div class="container header-inner">
    <a href="index.php" class="brand" aria-label="PrismFrame Home">
      <span class="brand-mark" aria-hidden="true">
        <svg viewBox="0 0 28 28" fill="none" xmlns="http://www.w3.org/2000/svg">
          <rect x="2.5" y="4.5" width="23" height="19" rx="4.5" stroke="currentColor" stroke-width="2"/>
          <circle cx="10" cy="11.5" r="2.2" fill="currentColor"/>
          <path d="M5.5 20L11.5 14L15.5 17.5L19.5 13L23.5 20" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </span>
      <span class="brand-text">
        <span class="brand-name">PrismFrame</span>
        <span class="brand-sub"><?= e($displayTitle) ?></span>
      </span>
    </a>

    <div class="header-status-wrap">
      <span class="status-pill <?= $isLive ? 'is-live' : 'is-standby' ?>" id="header-live-pill">
        <span class="status-dot" aria-hidden="true"></span>
        <span><?= $isLive ? 'Slideshow Live' : 'Standby' ?></span>
      </span>
    </div>

    <button
      type="button"
      class="nav-toggle"
      id="nav-toggle"
      aria-expanded="false"
      aria-controls="primary-nav"
      aria-label="Toggle navigation menu"
    >
      <span class="nav-toggle-bar"></span>
      <span class="nav-toggle-bar"></span>
      <span class="nav-toggle-bar"></span>
    </button>

    <div class="header-nav-group" id="primary-nav">
      <nav class="main-nav" aria-label="Primary Navigation">
        <a href="index.php" class="nav-link <?= $activePage === 'home' ? 'is-active' : '' ?>">Home</a>
        <a href="upload.php" class="nav-link <?= $activePage === 'upload' ? 'is-active' : '' ?>">Upload Photos</a>
        <a href="slideshow.php" class="nav-link <?= $activePage === 'slideshow' ? 'is-active' : '' ?>">Launch Slideshow</a>
        <?php if ($userIsAdmin): ?>
          <a href="admin.php" class="nav-link nav-link-admin <?= $activePage === 'admin' ? 'is-active' : '' ?>">
            Admin Panel
            <?php if (!empty($overview['pending_count'])): ?>
              <span class="nav-badge"><?= (int) $overview['pending_count'] ?></span>
            <?php endif; ?>
          </a>
        <?php endif; ?>
      </nav>

      <div class="auth-controls" id="header-auth-controls">
        <?php if ($currentUser !== null): ?>
          <div class="user-chip" title="<?= e($currentUser['email']) ?>">
            <span class="user-avatar" aria-hidden="true">
              <?= e(strtoupper(substr($currentUser['username'], 0, 1))) ?>
            </span>
            <span class="user-meta">
              <span class="user-name"><?= e($currentUser['username']) ?></span>
              <span class="role-badge role-<?= e($currentRole) ?>"><?= e(ucfirst($currentRole)) ?></span>
            </span>
          </div>
          <button type="button" class="btn btn-ghost btn-sm" id="btn-logout" data-auth-logout>
            Sign Out
          </button>
        <?php else: ?>
          <button type="button" class="btn btn-ghost btn-sm" data-open-auth="login">
            Sign In
          </button>
          <button type="button" class="btn btn-primary btn-sm" data-open-auth="register">
            Register
          </button>
        <?php endif; ?>
      </div>
    </div>
  </div>
</header>
