/**
 * PrismFrame Full-Screen Live Slideshow Player & AJAX Feed Controller
 * - Zero scrollbars, 100% viewport scaling without stretching/cropping
 * - Polls api/slideshow_feed.php without reload
 * - Plays newly uploaded photos promptly & excludes inactive photos/users/visitors immediately
 * - Handles empty queue, paused standby, and transient connection drop retries cleanly
 */
(() => {
  'use strict';

  const BASE_POLL_MS = 4000;
  const MAX_BACKOFF_MS = 12000;
  const HUD_IDLE_MS = 3500;

  const shell = document.getElementById('live-slideshow-shell');
  const stage = document.getElementById('fs-stage');
  const stateOverlay = document.getElementById('fs-state-overlay');
  const stateIcon = document.getElementById('fs-state-icon');
  const stateTitle = document.getElementById('fs-state-title');
  const stateDesc = document.getElementById('fs-state-desc');
  const stateUploadBtn = document.getElementById('fs-state-upload-btn');
  const stateRetryBtn = document.getElementById('fs-state-retry-btn');

  const statusPill = document.getElementById('fs-status-pill');
  const statusLabel = document.getElementById('fs-status-label');
  const titleEl = document.getElementById('fs-slideshow-title');
  const liveAlertPill = document.getElementById('fs-live-alert');
  const counterEl = document.getElementById('fs-counter');
  const progressBar = document.getElementById('fs-progress-bar');

  const prevBtn = document.getElementById('fs-prev');
  const nextBtn = document.getElementById('fs-next');
  const toggleBtn = document.getElementById('fs-toggle');
  const fullscreenBtn = document.getElementById('fs-fullscreen');

  if (!shell || !stage) return;

  const batchParam = document.body.dataset.batch || '';
  const feedUrl = batchParam
    ? `api/slideshow_feed.php?batch=${encodeURIComponent(batchParam)}`
    : 'api/slideshow_feed.php';

  let slides = [];
  let currentPhotoId = null;
  let knownPhotoIds = new Set();
  let hasInitialSync = false;
  let viewerScope = 'none'; // 'all' (admin) | 'own' (visitor / member) | 'none' (no cookie yet)

  let slideshowEnabled = true;
  let slideSeconds = Math.max(3, parseInt(shell.dataset.seconds || '8', 10));
  let transitionStyle = shell.dataset.transition || 'fade';

  let isPlaying = true;
  let slideTimerId = null;
  let pollTimerId = null;
  let hudIdleTimerId = null;
  let retryBackoffMs = BASE_POLL_MS;
  let alertHideTimerId = null;

  /* ------------------------------------------------------------------------
     HUD & Alerts
     ------------------------------------------------------------------------ */
  function showLiveAlert(message, tone = 'info', autoHideMs = 4500) {
    if (!liveAlertPill) return;
    window.clearTimeout(alertHideTimerId);
    liveAlertPill.textContent = message;
    liveAlertPill.className = `fs-notice-pill tone-${tone}`;
    liveAlertPill.hidden = false;

    if (autoHideMs > 0) {
      alertHideTimerId = window.setTimeout(() => {
        liveAlertPill.hidden = true;
      }, autoHideMs);
    }
  }

  function clearLiveAlert() {
    if (!liveAlertPill) return;
    window.clearTimeout(alertHideTimerId);
    liveAlertPill.hidden = true;
  }

  function updateStatusPill(mode) {
    if (!statusPill || !statusLabel) return;
    statusPill.classList.remove('is-live', 'is-standby', 'is-retrying');

    if (mode === 'live') {
      statusPill.classList.add('is-live');
      statusLabel.textContent = 'LIVE';
    } else if (mode === 'retrying') {
      statusPill.classList.add('is-retrying');
      statusLabel.textContent = 'RETRYING';
    } else {
      statusPill.classList.add('is-standby');
      statusLabel.textContent = 'STANDBY';
    }
  }

  function resetHudIdleTimer() {
    shell.classList.remove('is-hud-idle');
    window.clearTimeout(hudIdleTimerId);
    if (isPlaying && slides.length > 0 && slideshowEnabled) {
      hudIdleTimerId = window.setTimeout(() => {
        shell.classList.add('is-hud-idle');
      }, HUD_IDLE_MS);
    }
  }

  /* ------------------------------------------------------------------------
     Fallback State Overlay (Standby / Empty / Connection Drop)
     ------------------------------------------------------------------------ */
  function showFallbackOverlay(mode, detail = '') {
    if (!stateOverlay) return;
    stateOverlay.hidden = false;
    stage.hidden = true;
    stopSlideTimer();
    resetProgressBar();

    if (mode === 'standby') {
      if (stateIcon) stateIcon.textContent = '\u23F8';
      if (stateTitle) stateTitle.textContent = 'Slideshow Paused';
      if (stateDesc) stateDesc.textContent = 'The live broadcast is currently paused by an administrator. Playback will resume automatically when enabled.';
      if (stateUploadBtn) stateUploadBtn.hidden = false;
      if (stateRetryBtn) stateRetryBtn.hidden = true;
    } else if (mode === 'empty') {
      if (stateIcon) stateIcon.textContent = '\u2728';
      if (viewerScope === 'all') {
        if (stateTitle) stateTitle.textContent = 'Waiting for Active Visitor Photos';
        if (stateDesc) stateDesc.textContent = 'Upload photos from any phone or computer and they will appear live on this screen automatically.';
      } else {
        if (stateTitle) stateTitle.textContent = 'No Photos of Yours Yet';
        if (stateDesc) stateDesc.textContent = 'This slideshow shows only your own photos, including those from your earlier visits. Upload a photo and it will appear here automatically.';
      }
      if (stateUploadBtn) stateUploadBtn.hidden = false;
      if (stateRetryBtn) stateRetryBtn.hidden = true;
    } else if (mode === 'retrying') {
      if (stateIcon) stateIcon.textContent = '\u21BB';
      if (stateTitle) stateTitle.textContent = 'Connection Interrupted';
      if (stateDesc) stateDesc.textContent = detail || 'Unable to reach the local server. Retrying automatically...';
      if (stateUploadBtn) stateUploadBtn.hidden = true;
      if (stateRetryBtn) stateRetryBtn.hidden = false;
    }

    updateCounter();
  }

  function hideFallbackOverlay() {
    if (!stateOverlay) return;
    stateOverlay.hidden = true;
    stage.hidden = false;
  }

  /* ------------------------------------------------------------------------
     Slide DOM Rendering & Smooth Transitions
     ------------------------------------------------------------------------ */
  function createSlideNode(photo) {
    const figure = document.createElement('figure');
    figure.className = 'fs-slide';
    figure.dataset.photoId = String(photo.id);

    const backdrop = document.createElement('img');
    backdrop.src = photo.file_path;
    backdrop.alt = '';
    backdrop.className = 'fs-backdrop-img';
    backdrop.setAttribute('aria-hidden', 'true');

    const img = document.createElement('img');
    img.src = photo.file_path;
    img.alt = photo.title || 'Visitor photo';
    img.className = 'fs-slide-img';

    const captionBox = document.createElement('figcaption');
    captionBox.className = 'fs-slide-caption';

    const badgesRow = document.createElement('div');
    badgesRow.className = 'fs-caption-badges';

    if (photo.is_returning_visitor_photo) {
      const ownTag = document.createElement('span');
      ownTag.className = 'stage-meta-pill stage-meta-own';
      ownTag.textContent = 'Your Shared Photo';
      badgesRow.appendChild(ownTag);
    }

    const h1 = document.createElement('h1');
    h1.textContent = photo.title || 'Visitor Moment';

    captionBox.appendChild(badgesRow);
    captionBox.appendChild(h1);

    if (photo.caption) {
      const p = document.createElement('p');
      p.textContent = photo.caption;
      captionBox.appendChild(p);
    }

    const author = document.createElement('span');
    author.className = 'stage-slide-author';
    author.textContent = `Shared by ${photo.uploader_name || 'Guest Visitor'}`;
    captionBox.appendChild(author);

    figure.appendChild(backdrop);
    figure.appendChild(img);
    figure.appendChild(captionBox);

    return figure;
  }

  function syncStageDom() {
    const desiredIds = new Set(slides.map((p) => String(p.id)));

    // Immediately remove any slide excluded by status/user/visitor deactivation.
    Array.from(stage.querySelectorAll('.fs-slide')).forEach((node) => {
      if (!desiredIds.has(node.dataset.photoId)) {
        node.remove();
      }
    });

    // Add newly arriving active slides.
    slides.forEach((photo) => {
      const idStr = String(photo.id);
      if (!stage.querySelector(`.fs-slide[data-photo-id="${idStr}"]`)) {
        stage.appendChild(createSlideNode(photo));
      }
    });
  }

  function getCurrentIndex() {
    if (slides.length === 0) return -1;
    const idx = slides.findIndex((p) => p.id === currentPhotoId);
    return idx >= 0 ? idx : 0;
  }

  function updateCounter() {
    if (!counterEl) return;
    if (!slideshowEnabled || slides.length === 0) {
      counterEl.textContent = '0 / 0';
      return;
    }
    const idx = getCurrentIndex();
    counterEl.textContent = `${idx + 1} / ${slides.length}`;
  }

  function resetProgressBar() {
    if (!progressBar) return;
    progressBar.style.transition = 'none';
    progressBar.style.width = '0%';
  }

  function animateProgressBar() {
    if (!progressBar) return;
    resetProgressBar();
    if (!isPlaying || !slideshowEnabled || slides.length === 0) return;

    // Force reflow before starting smooth CSS width animation.
    void progressBar.offsetWidth;
    progressBar.style.transition = `width ${slideSeconds * 1000}ms linear`;
    progressBar.style.width = '100%';
  }

  function showSlideByIndex(targetIndex) {
    if (!slideshowEnabled) {
      showFallbackOverlay('standby');
      return;
    }
    if (slides.length === 0) {
      currentPhotoId = null;
      showFallbackOverlay('empty');
      return;
    }

    hideFallbackOverlay();

    const safeIndex = ((targetIndex % slides.length) + slides.length) % slides.length;
    const activePhoto = slides[safeIndex];
    currentPhotoId = activePhoto.id;

    const nodes = Array.from(stage.querySelectorAll('.fs-slide'));
    nodes.forEach((node) => {
      const isMatch = node.dataset.photoId === String(currentPhotoId);
      node.classList.toggle('is-active', isMatch);
    });

    updateCounter();
    restartSlideTimer();
  }

  function stopSlideTimer() {
    if (slideTimerId !== null) {
      window.clearTimeout(slideTimerId);
      slideTimerId = null;
    }
  }

  function restartSlideTimer() {
    stopSlideTimer();
    animateProgressBar();
    if (!isPlaying || !slideshowEnabled || slides.length <= 1) return;

    slideTimerId = window.setTimeout(() => {
      showSlideByIndex(getCurrentIndex() + 1);
    }, slideSeconds * 1000);
  }

  function togglePlayPause() {
    isPlaying = !isPlaying;
    if (toggleBtn) {
      toggleBtn.textContent = isPlaying ? 'Pause' : 'Play';
    }
    if (isPlaying) {
      restartSlideTimer();
    } else {
      stopSlideTimer();
      resetProgressBar();
    }
    resetHudIdleTimer();
  }

  /* ------------------------------------------------------------------------
     Fullscreen API & Keyboard Controls ('F', Space, Arrows)
     ------------------------------------------------------------------------ */
  function updateFullscreenButton() {
    if (!fullscreenBtn) return;
    const isFs = Boolean(document.fullscreenElement);
    fullscreenBtn.innerHTML = isFs
      ? 'Exit Fullscreen <kbd class="kbd-hint">F</kbd>'
      : 'Fullscreen <kbd class="kbd-hint">F</kbd>';
  }

  function toggleFullscreen() {
    if (!document.fullscreenElement) {
      document.documentElement.requestFullscreen?.().catch(() => {
        showLiveAlert('Fullscreen blocked by browser. Click the Fullscreen button directly.', 'warn', 3500);
      });
    } else {
      document.exitFullscreen?.().catch(() => {});
    }
  }

  /* ------------------------------------------------------------------------
     AJAX Feed Polling (Live Updates, Immediate Exclusions, Retrying)
     ------------------------------------------------------------------------ */
  async function fetchFeed() {
    window.clearTimeout(pollTimerId);

    try {
      const response = await fetch(feedUrl, {
        method: 'GET',
        cache: 'no-store',
        credentials: 'same-origin',
      });

      if (!response.ok) {
        throw new Error(`Server responded with HTTP ${response.status}`);
      }

      const data = await response.json();
      if (!data.ok) {
        throw new Error(data.message || 'Feed error');
      }

      retryBackoffMs = BASE_POLL_MS;
      viewerScope = (data.viewer && data.viewer.scope) || 'none';
      const incomingSettings = data.settings || {};
      const nextEnabled = Boolean(incomingSettings.slideshow_enabled);
      const nextSeconds = Math.max(3, parseInt(incomingSettings.slideshow_seconds || '8', 10));
      const nextTransition = incomingSettings.transition_style || 'fade';
      const nextTitle = incomingSettings.slideshow_title || 'Live Visitor Showcase';

      if (titleEl) titleEl.textContent = nextTitle;
      if (shell.dataset.transition !== nextTransition) {
        shell.dataset.transition = nextTransition;
        transitionStyle = nextTransition;
      }

      const timingChanged = nextSeconds !== slideSeconds;
      slideSeconds = nextSeconds;
      slideshowEnabled = nextEnabled;

      if (!slideshowEnabled) {
        slides = [];
        currentPhotoId = null;
        syncStageDom();
        updateStatusPill('standby');
        clearLiveAlert();
        showFallbackOverlay('standby');
        scheduleNextPoll(BASE_POLL_MS);
        return;
      }

      updateStatusPill('live');

      const incomingPhotos = Array.isArray(data.photos) ? data.photos : [];
      const incomingIdSet = new Set(incomingPhotos.map((p) => p.id));

      // Detect newly uploaded photos since player started.
      const newlyAdded = hasInitialSync
        ? incomingPhotos.filter((p) => !knownPhotoIds.has(p.id))
        : [];

      const currentWasRemoved = currentPhotoId !== null && !incomingIdSet.has(currentPhotoId);
      const previousIndex = getCurrentIndex();

      slides = incomingPhotos;
      knownPhotoIds = incomingIdSet;
      syncStageDom();

      if (slides.length === 0) {
        currentPhotoId = null;
        clearLiveAlert();
        showFallbackOverlay('empty');
      } else if (!hasInitialSync) {
        clearLiveAlert();
        showSlideByIndex(0);
      } else if (newlyAdded.length > 0) {
        // Promptly play the newest uploaded photo right away.
        const newestIdx = slides.findIndex((p) => p.id === newlyAdded[0].id);
        showLiveAlert(
          newlyAdded.length === 1
            ? `New photo live: "${newlyAdded[0].title}"`
            : `${newlyAdded.length} new photos added live!`,
          'live',
          4500
        );
        showSlideByIndex(newestIdx >= 0 ? newestIdx : 0);
      } else if (currentWasRemoved) {
        // Current photo, user, or visitor became inactive -> advance immediately.
        showSlideByIndex(previousIndex);
      } else {
        clearLiveAlert();
        updateCounter();
        if (timingChanged) {
          restartSlideTimer();
        }
      }

      hasInitialSync = true;
      scheduleNextPoll(BASE_POLL_MS);
    } catch (err) {
      updateStatusPill('retrying');
      const retrySec = Math.round(retryBackoffMs / 1000);

      if (slides.length > 0 && slideshowEnabled) {
        // Keep playing cached active slides during brief local drops.
        showLiveAlert(`Connection lost — retrying in ${retrySec}s...`, 'warn', 0);
      } else {
        showFallbackOverlay(
          'retrying',
          `Local connection dropped (${err.message}). Retrying in ${retrySec}s...`
        );
      }

      scheduleNextPoll(retryBackoffMs);
      retryBackoffMs = Math.min(MAX_BACKOFF_MS, Math.round(retryBackoffMs * 1.5));
    }
  }

  function scheduleNextPoll(delayMs) {
    window.clearTimeout(pollTimerId);
    pollTimerId = window.setTimeout(fetchFeed, delayMs);
  }

  /* ------------------------------------------------------------------------
     Event Bindings & Boot
     ------------------------------------------------------------------------ */
  if (prevBtn) {
    prevBtn.addEventListener('click', () => {
      showSlideByIndex(getCurrentIndex() - 1);
      resetHudIdleTimer();
    });
  }

  if (nextBtn) {
    nextBtn.addEventListener('click', () => {
      showSlideByIndex(getCurrentIndex() + 1);
      resetHudIdleTimer();
    });
  }

  if (toggleBtn) {
    toggleBtn.addEventListener('click', togglePlayPause);
  }

  if (fullscreenBtn) {
    fullscreenBtn.addEventListener('click', () => {
      toggleFullscreen();
      resetHudIdleTimer();
    });
  }

  if (stateRetryBtn) {
    stateRetryBtn.addEventListener('click', () => {
      retryBackoffMs = BASE_POLL_MS;
      fetchFeed();
    });
  }

  document.addEventListener('fullscreenchange', updateFullscreenButton);

  document.addEventListener('keydown', (event) => {
    if (event.target.closest('input, textarea, select')) return;

    if (event.key.toLowerCase() === 'f') {
      event.preventDefault();
      toggleFullscreen();
    } else if (event.key === 'ArrowRight') {
      event.preventDefault();
      showSlideByIndex(getCurrentIndex() + 1);
    } else if (event.key === 'ArrowLeft') {
      event.preventDefault();
      showSlideByIndex(getCurrentIndex() - 1);
    } else if (event.key === ' ') {
      event.preventDefault();
      togglePlayPause();
    }
    resetHudIdleTimer();
  });

  ['mousemove', 'touchstart', 'click'].forEach((evt) => {
    shell.addEventListener(evt, resetHudIdleTimer, { passive: true });
  });

  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
      fetchFeed();
    }
  });

  updateFullscreenButton();
  resetHudIdleTimer();
  fetchFeed();
})();
