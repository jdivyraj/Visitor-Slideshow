/**
 * PrismFrame Home Page, Auth Modal (AJAX), Slider & Navigation Controller
 */
(() => {
  'use strict';

  const AUTH_ENDPOINT = 'api/auth.php';
  const STATUS_ENDPOINT = 'api/status.php';

  let lastFocusedElement = null;

  /* ------------------------------------------------------------------------
     CSRF & Toast Utilities
     ------------------------------------------------------------------------ */
  function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') || '' : '';
  }

  function setCsrfToken(token) {
    if (!token) return;
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) {
      meta.setAttribute('content', token);
    }
    document.querySelectorAll('input[name="csrf_token"]').forEach((input) => {
      input.value = token;
    });
  }

  function showToast(message, type = 'info') {
    const region = document.getElementById('toast-region');
    if (!region || !message) return;

    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    toast.textContent = message;
    region.appendChild(toast);

    window.setTimeout(() => {
      toast.remove();
    }, 4200);
  }

  /* ------------------------------------------------------------------------
     Mobile Header Navigation Toggle
     ------------------------------------------------------------------------ */
  function initMobileNav() {
    const toggle = document.getElementById('nav-toggle');
    const navGroup = document.getElementById('primary-nav');
    if (!toggle || !navGroup) return;

    toggle.addEventListener('click', () => {
      const isOpen = navGroup.classList.toggle('is-open');
      toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });

    navGroup.addEventListener('click', (event) => {
      if (event.target.closest('a, button[data-open-auth]')) {
        navGroup.classList.remove('is-open');
        toggle.setAttribute('aria-expanded', 'false');
      }
    });
  }

  /* ------------------------------------------------------------------------
     Auth Modal & Tabbed Forms (Register, Login, Password Reset, Logout)
     ------------------------------------------------------------------------ */
  function initAuthModal() {
    const modal = document.getElementById('auth-modal');
    if (!modal) return;

    const closeBtn = document.getElementById('auth-modal-close');
    const modalTitle = document.getElementById('auth-modal-title');
    const globalAlert = document.getElementById('auth-global-alert');
    const devResetBox = document.getElementById('dev-reset-box');
    const useDevResetBtn = document.getElementById('btn-use-dev-reset');

    const tabs = Array.from(modal.querySelectorAll('[data-auth-tab]'));
    const panels = Array.from(modal.querySelectorAll('[data-auth-panel]'));

    const titlesByPanel = {
      login: 'Sign In to Your Account',
      register: 'Create a Visitor Account',
      reset: 'Reset Your Password',
      'confirm-reset': 'Set a New Password',
    };

    let activeDevResetToken = '';

    function clearMessages() {
      if (globalAlert) {
        globalAlert.hidden = true;
        globalAlert.textContent = '';
        globalAlert.className = 'form-alert';
      }
      modal.querySelectorAll('.field-error').forEach((el) => {
        el.textContent = '';
      });
      modal.querySelectorAll('.form-input.is-invalid').forEach((el) => {
        el.classList.remove('is-invalid');
      });
    }

    function showAlert(message, isSuccess = false) {
      if (!globalAlert || !message) return;
      globalAlert.textContent = message;
      globalAlert.className = `form-alert ${isSuccess ? 'is-success' : 'is-error'}`;
      globalAlert.hidden = false;
    }

    function applyFieldErrors(form, errors) {
      if (!errors || typeof errors !== 'object') return;
      Object.entries(errors).forEach(([fieldName, errMsg]) => {
        if (!errMsg) return;
        const errEl = form.querySelector(`[data-error-for="${fieldName}"]`);
        const inputEl = form.querySelector(`[name="${fieldName}"]`);
        if (errEl) errEl.textContent = errMsg;
        if (inputEl) inputEl.classList.add('is-invalid');
      });
    }

    function switchPanel(panelName, preserveAlert = false) {
      if (!preserveAlert) {
        clearMessages();
      }
      if (devResetBox && panelName !== 'reset') {
        devResetBox.hidden = true;
      }

      const activeTabName = panelName === 'confirm-reset' ? 'reset' : panelName;
      tabs.forEach((tab) => {
        const isMatch = tab.dataset.authTab === activeTabName;
        tab.classList.toggle('is-active', isMatch);
        tab.setAttribute('aria-selected', isMatch ? 'true' : 'false');
      });

      panels.forEach((panel) => {
        panel.hidden = panel.dataset.authPanel !== panelName;
      });

      if (modalTitle) {
        modalTitle.textContent = titlesByPanel[panelName] || 'Account Access';
      }

      const visiblePanel = panels.find((p) => !p.hidden);
      const firstInput = visiblePanel ? visiblePanel.querySelector('input:not([type="hidden"])') : null;
      if (firstInput) {
        window.requestAnimationFrame(() => firstInput.focus());
      }
    }

    function openModal(panelName = 'login') {
      lastFocusedElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
      modal.hidden = false;
      document.body.style.overflow = 'hidden';
      switchPanel(panelName);
    }

    function closeModal() {
      modal.hidden = true;
      document.body.style.overflow = '';
      clearMessages();
      if (lastFocusedElement && typeof lastFocusedElement.focus === 'function') {
        lastFocusedElement.focus();
      }
    }

    document.addEventListener('click', (event) => {
      const opener = event.target.closest('[data-open-auth]');
      if (opener) {
        event.preventDefault();
        openModal(opener.getAttribute('data-open-auth') || 'login');
        return;
      }

      const switcher = event.target.closest('[data-auth-switch]');
      if (switcher) {
        event.preventDefault();
        switchPanel(switcher.getAttribute('data-auth-switch') || 'login');
      }
    });

    tabs.forEach((tab) => {
      tab.addEventListener('click', () => {
        switchPanel(tab.dataset.authTab || 'login');
      });
    });

    if (closeBtn) {
      closeBtn.addEventListener('click', closeModal);
    }

    modal.addEventListener('click', (event) => {
      if (event.target === modal) {
        closeModal();
      }
    });

    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && !modal.hidden) {
        closeModal();
      }
    });

    // Password show/hide toggles
    modal.querySelectorAll('[data-toggle-password]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const targetId = btn.getAttribute('data-toggle-password');
        const input = targetId ? document.getElementById(targetId) : null;
        if (!input) return;
        const showing = input.type === 'text';
        input.type = showing ? 'password' : 'text';
        btn.textContent = showing ? 'Show' : 'Hide';
      });
    });

    if (useDevResetBtn) {
      useDevResetBtn.addEventListener('click', () => {
        const tokenInput = document.getElementById('confirm-reset-token');
        if (tokenInput && activeDevResetToken) {
          tokenInput.value = activeDevResetToken;
        }
        switchPanel('confirm-reset');
      });
    }

    async function submitAuthForm(form, action, onSuccess) {
      clearMessages();
      const submitBtn = form.querySelector('button[type="submit"]');
      const btnLabel = submitBtn ? submitBtn.querySelector('.btn-label') : null;
      const originalText = btnLabel ? btnLabel.textContent : '';

      if (submitBtn) submitBtn.disabled = true;
      if (btnLabel) btnLabel.textContent = 'Please wait...';

      const formData = new FormData(form);
      const payload = Object.fromEntries(formData.entries());

      try {
        const response = await fetch(`${AUTH_ENDPOINT}?action=${encodeURIComponent(action)}`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': getCsrfToken(),
          },
          credentials: 'same-origin',
          body: JSON.stringify(payload),
        });

        const data = await response.json();
        if (data.csrf_token) {
          setCsrfToken(data.csrf_token);
        }

        if (!response.ok || !data.ok) {
          applyFieldErrors(form, data.errors);
          showAlert(data.message || 'Unable to complete request.', false);
          return;
        }

        onSuccess(data);
      } catch (err) {
        showAlert('Network or server error occurred. Please verify XAMPP Apache/MySQL is running.', false);
      } finally {
        if (submitBtn) submitBtn.disabled = false;
        if (btnLabel) btnLabel.textContent = originalText;
      }
    }

    // Login submit
    const loginForm = document.getElementById('form-login');
    if (loginForm) {
      loginForm.addEventListener('submit', (e) => {
        e.preventDefault();
        submitAuthForm(loginForm, 'login', (data) => {
          showAlert(data.message || 'Signed in!', true);
          showToast(`Signed in as @${data.user?.username || 'member'}`, 'success');
          window.setTimeout(() => {
            window.location.href = 'index.php';
          }, 420);
        });
      });
    }

    // Register submit
    const registerForm = document.getElementById('form-register');
    if (registerForm) {
      registerForm.addEventListener('submit', (e) => {
        e.preventDefault();
        submitAuthForm(registerForm, 'register', (data) => {
          showAlert(data.message || 'Account created!', true);
          showToast('Account created and signed in.', 'success');
          window.setTimeout(() => {
            window.location.href = 'index.php';
          }, 450);
        });
      });
    }

    // Request password reset submit
    const requestResetForm = document.getElementById('form-request-reset');
    if (requestResetForm) {
      requestResetForm.addEventListener('submit', (e) => {
        e.preventDefault();
        submitAuthForm(requestResetForm, 'request_reset', (data) => {
          showAlert(data.message || 'Reset link generated.', true);
          if (data.dev_reset_token && devResetBox) {
            activeDevResetToken = data.dev_reset_token;
            devResetBox.hidden = false;
          }
        });
      });
    }

    // Confirm password reset submit
    const confirmResetForm = document.getElementById('form-confirm-reset');
    if (confirmResetForm) {
      confirmResetForm.addEventListener('submit', (e) => {
        e.preventDefault();
        submitAuthForm(confirmResetForm, 'confirm_reset', (data) => {
          confirmResetForm.reset();
          switchPanel('login', true);
          showAlert(data.message || 'Password updated. You may now sign in.', true);
          showToast('Password updated successfully.', 'success');
        });
      });
    }

    // Check URL-driven initial modal state (?auth=login|register|reset or ?reset_token=...)
    const resetToken = document.body.dataset.resetToken || '';
    const initialAuth = document.body.dataset.initialAuth || '';

    if (resetToken) {
      const tokenInput = document.getElementById('confirm-reset-token');
      if (tokenInput) {
        tokenInput.value = resetToken;
      }
      openModal('confirm-reset');
    } else if (initialAuth) {
      openModal(initialAuth);
    }
  }

  /* ------------------------------------------------------------------------
     Logout Handler
     ------------------------------------------------------------------------ */
  function initLogoutButtons() {
    document.addEventListener('click', async (event) => {
      const logoutBtn = event.target.closest('[data-auth-logout]');
      if (!logoutBtn) return;

      event.preventDefault();
      logoutBtn.disabled = true;

      try {
        const response = await fetch(`${AUTH_ENDPOINT}?action=logout`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': getCsrfToken(),
          },
          credentials: 'same-origin',
          body: JSON.stringify({}),
        });
        const data = await response.json();
        if (data.csrf_token) {
          setCsrfToken(data.csrf_token);
        }
        showToast('Signed out successfully.', 'success');
        window.setTimeout(() => {
          window.location.href = 'index.php';
        }, 350);
      } catch {
        showToast('Could not sign out cleanly. Please refresh.', 'error');
        logoutBtn.disabled = false;
      }
    });
  }

  /* ------------------------------------------------------------------------
     Slider Controller (Hero Stage + Fullscreen Slideshow)
     ------------------------------------------------------------------------ */
  function initSlider({
    containerId,
    slideSelector,
    dotSelector,
    prevBtnId,
    nextBtnId,
    toggleBtnId,
    fullscreenBtnId = null,
    enableKeyboard = false,
  }) {
    const container = document.getElementById(containerId);
    if (!container) return;

    const slides = Array.from(container.querySelectorAll(slideSelector));
    if (slides.length <= 1) {
      const toggleBtn = document.getElementById(toggleBtnId);
      if (toggleBtn && slides.length === 0) toggleBtn.disabled = true;
      if (!fullscreenBtnId) return;
    }

    const dots = dotSelector ? Array.from(container.querySelectorAll(dotSelector)) : [];
    const prevBtn = document.getElementById(prevBtnId);
    const nextBtn = document.getElementById(nextBtnId);
    const toggleBtn = document.getElementById(toggleBtnId);
    const fsBtn = fullscreenBtnId ? document.getElementById(fullscreenBtnId) : null;

    const intervalMs = Math.max(3000, parseInt(container.dataset.interval || '8000', 10));
    let currentIndex = 0;
    let isPlaying = slides.length > 1;
    let timerId = null;

    function goTo(index) {
      if (slides.length === 0) return;
      currentIndex = (index + slides.length) % slides.length;
      slides.forEach((slide, idx) => {
        slide.classList.toggle('is-active', idx === currentIndex);
      });
      dots.forEach((dot, idx) => {
        dot.classList.toggle('is-active', idx === currentIndex);
      });
    }

    function startTimer() {
      stopTimer();
      if (!isPlaying || slides.length <= 1) return;
      timerId = window.setInterval(() => goTo(currentIndex + 1), intervalMs);
    }

    function stopTimer() {
      if (timerId !== null) {
        window.clearInterval(timerId);
        timerId = null;
      }
    }

    function togglePlay() {
      isPlaying = !isPlaying;
      if (toggleBtn) {
        toggleBtn.textContent = isPlaying ? 'Pause' : 'Play';
      }
      if (isPlaying) {
        startTimer();
      } else {
        stopTimer();
      }
    }

    if (prevBtn) {
      prevBtn.addEventListener('click', () => {
        goTo(currentIndex - 1);
        startTimer();
      });
    }

    if (nextBtn) {
      nextBtn.addEventListener('click', () => {
        goTo(currentIndex + 1);
        startTimer();
      });
    }

    if (toggleBtn) {
      toggleBtn.addEventListener('click', togglePlay);
    }

    dots.forEach((dot) => {
      dot.addEventListener('click', () => {
        const target = parseInt(dot.dataset.slideTarget || '0', 10);
        goTo(target);
        startTimer();
      });
    });

    if (fsBtn) {
      fsBtn.addEventListener('click', () => {
        if (!document.fullscreenElement) {
          container.requestFullscreen?.().catch(() => {});
        } else {
          document.exitFullscreen?.().catch(() => {});
        }
      });
    }

    if (enableKeyboard) {
      document.addEventListener('keydown', (e) => {
        if (e.target.closest('input, textarea, select')) return;
        if (e.key === 'ArrowRight') {
          goTo(currentIndex + 1);
          startTimer();
        } else if (e.key === 'ArrowLeft') {
          goTo(currentIndex - 1);
          startTimer();
        } else if (e.key === ' ') {
          e.preventDefault();
          togglePlay();
        } else if (e.key.toLowerCase() === 'f' && fsBtn) {
          fsBtn.click();
        }
      });
    }

    startTimer();
  }

  /* ------------------------------------------------------------------------
     Home Page Live Rules & Status Refresh (AJAX)
     ------------------------------------------------------------------------ */
  function initStatusRefresh() {
    const refreshBtn = document.getElementById('btn-refresh-status');
    if (!refreshBtn) return;

    refreshBtn.addEventListener('click', async () => {
      refreshBtn.disabled = true;
      try {
        const res = await fetch(STATUS_ENDPOINT, { credentials: 'same-origin' });
        const data = await res.json();
        if (!res.ok || !data.ok) {
          showToast('Unable to refresh slideshow status.', 'error');
          return;
        }

        const settings = data.settings || {};
        const isLive = Boolean(Number(settings.slideshow_enabled ?? 1));
        const liveStateEl = document.getElementById('rule-live-state');
        const timingEl = document.getElementById('rule-timing');
        const accessEl = document.getElementById('rule-upload-access');
        const modEl = document.getElementById('rule-moderation');
        const countEl = document.getElementById('metric-approved-count');
        const headerPill = document.getElementById('header-live-pill');

        if (liveStateEl) liveStateEl.textContent = isLive ? 'Live & Broadcasting' : 'Standby Mode';
        if (timingEl) {
          const style = String(settings.transition_style || 'fade');
          timingEl.textContent = `${settings.slideshow_seconds || 8}s \u2022 ${style.charAt(0).toUpperCase() + style.slice(1)}`;
        }
        if (accessEl) {
          accessEl.textContent = Number(settings.allow_guest_uploads) ? 'Visitors & Members' : 'Signed-In Members Only';
        }
        if (modEl) {
          modEl.textContent = 'Instant Live Publish';
        }
        if (countEl && typeof data.approved_count === 'number') {
          countEl.textContent = String(data.approved_count);
        }
        if (headerPill) {
          headerPill.classList.toggle('is-live', isLive);
          headerPill.classList.toggle('is-standby', !isLive);
          const labelSpan = headerPill.querySelector('span:last-child');
          if (labelSpan) labelSpan.textContent = isLive ? 'Slideshow Live' : 'Standby';
        }

        showToast('Live slideshow status refreshed.', 'success');
      } catch {
        showToast('Failed to reach status endpoint.', 'error');
      } finally {
        refreshBtn.disabled = false;
      }
    });
  }

  /* ------------------------------------------------------------------------
     Multi-Photo Upload Dropzone, Client Validation & AJAX Uploader
     ------------------------------------------------------------------------ */
  function initUploadExperience() {
    const form = document.getElementById('ajax-upload-form');
    const dropzone = document.getElementById('upload-dropzone');
    const fileInput = document.getElementById('photo-file-input');
    const previewGrid = document.getElementById('upload-preview-grid');
    const countLabel = document.getElementById('upload-selection-count');
    const globalAlert = document.getElementById('upload-global-alert');
    const captionInput = document.getElementById('upload-caption');
    const captionCounter = document.getElementById('upload-caption-counter');
    const progressWrap = document.getElementById('upload-progress-wrap');
    const progressBar = document.getElementById('upload-progress-bar');
    const progressPct = document.getElementById('upload-progress-pct');
    const submitBtn = document.getElementById('btn-submit-upload');
    const successPanel = document.getElementById('upload-success-panel');
    const uploadAnotherBtn = document.getElementById('btn-upload-another');

    if (!form || !dropzone || !fileInput) return;

    const allowedExts = (form.dataset.allowedExts || 'jpg,jpeg,png,webp')
      .split(',')
      .map((s) => s.trim().toLowerCase())
      .filter(Boolean);
    const minPhotos = Math.max(1, parseInt(form.dataset.minPhotos || '1', 10));
    const maxPhotos = Math.max(minPhotos, parseInt(form.dataset.maxPhotos || '6', 10));
    const minMb = Math.max(0, parseFloat(form.dataset.minMb || '0.01'));
    const maxMb = Math.max(minMb, parseFloat(form.dataset.maxMb || '3'));
    const maxCaption = Math.max(40, parseInt(form.dataset.maxCaption || '140', 10));

    const minBytes = Math.floor(minMb * 1024 * 1024);
    const maxBytes = Math.ceil(maxMb * 1024 * 1024);

    let selectedFiles = [];
    let objectUrls = [];

    /* ---- Unique visitor name: "Maya" -> suggestion "Maya203" (checked against the database) ---- */
    const nameInput = document.getElementById('upload-display-name');
    const namePreview = document.getElementById('upload-name-preview');
    const nameCheckUrl = nameInput?.dataset.checkUrl || 'api/check_name.php';
    let nameMode = nameInput?.dataset.nameMode || 'member';
    let nameTimer = null;
    let nameRequestId = 0;
    const NAME_HINT = 'Type your name \u2014 a unique number is added automatically (e.g. Maya203).';

    // Mirrors normalizeVisitorBaseName() in includes/visitor.php.
    function normalizeVisitorBase(raw) {
      let s = String(raw || '').replace(/\s+/g, ' ');
      s = s.replace(/[^\p{L}\p{M}\p{N} ._'-]+/gu, '');
      s = s.replace(/ {2,}/g, ' ').trim();
      s = s.replace(/[\s0-9]+$/u, '');
      s = Array.from(s).slice(0, 70).join('');
      s = s.replace(/[\s0-9]+$/u, '');
      return s.trim();
    }

    function isValidVisitorBase(base) {
      return Array.from(base).length >= 2 && /\p{L}/u.test(base);
    }

    function setNamePreview(text, tone) {
      if (!namePreview) return;
      namePreview.textContent = text;
      namePreview.classList.remove('is-ok', 'is-warn');
      if (tone) namePreview.classList.add(tone);
    }

    function updateNamePreview() {
      if (nameMode !== 'guest' || !nameInput || !namePreview) return;

      window.clearTimeout(nameTimer);
      const base = normalizeVisitorBase(nameInput.value);
      if (!isValidVisitorBase(base)) {
        nameRequestId += 1;
        setNamePreview(NAME_HINT, null);
        return;
      }

      setNamePreview('Checking name\u2026', null);
      const requestId = ++nameRequestId;
      nameTimer = window.setTimeout(async () => {
        try {
          const res = await fetch(`${nameCheckUrl}?name=${encodeURIComponent(nameInput.value)}`, {
            credentials: 'same-origin',
            cache: 'no-store',
          });
          const data = await res.json();
          if (requestId !== nameRequestId) return;
          if (!data.ok) throw new Error(data.message || 'Name check failed');
          if (data.mode === 'guest' && data.valid) {
            setNamePreview(
              `Your unique name: ${data.suggested_name}. ${data.message}`,
              data.available ? 'is-ok' : 'is-warn'
            );
          } else if (data.mode === 'guest') {
            setNamePreview(data.message || NAME_HINT, null);
          }
        } catch {
          if (requestId !== nameRequestId) return;
          setNamePreview(`Your name will be saved as ${base} + a unique number.`, null);
        }
      }, 350);
    }

    if (nameInput && nameMode === 'guest') {
      nameInput.addEventListener('input', updateNamePreview);
      updateNamePreview();
    }

    function clearUploadErrors() {
      if (globalAlert) {
        globalAlert.hidden = true;
        globalAlert.textContent = '';
        globalAlert.className = 'form-alert';
      }
      form.querySelectorAll('.field-error').forEach((el) => {
        el.textContent = '';
      });
      form.querySelectorAll('.is-invalid').forEach((el) => {
        el.classList.remove('is-invalid');
      });
    }

    function showUploadAlert(msg, isSuccess = false) {
      if (!globalAlert) return;
      globalAlert.textContent = msg;
      globalAlert.className = `form-alert ${isSuccess ? 'is-success' : 'is-error'}`;
      globalAlert.hidden = false;
    }

    function setFieldError(name, msg) {
      const errEl = form.querySelector(`[data-error-for="${name}"]`);
      const inputEl = form.querySelector(`[name="${name}"]`);
      if (errEl) errEl.textContent = msg;
      if (inputEl) inputEl.classList.add('is-invalid');
    }

    function validateSingleFile(file) {
      const ext = (file.name.split('.').pop() || '').toLowerCase();
      if (!allowedExts.includes(ext)) {
        return `Unsupported format (.${ext || 'unknown'}). Allowed: ${allowedExts.join(', ').toUpperCase()}.`;
      }
      if (file.size < minBytes) {
        return `File too small (min ${minMb.toFixed(2)} MB).`;
      }
      if (file.size > maxBytes) {
        return `Exceeds ${maxMb.toFixed(2)} MB limit (${(file.size / (1024 * 1024)).toFixed(2)} MB).`;
      }
      return null;
    }

    function renderPreviews() {
      objectUrls.forEach((url) => URL.revokeObjectURL(url));
      objectUrls = [];

      if (countLabel) {
        countLabel.textContent = `${selectedFiles.length} / ${maxPhotos} selected`;
      }

      if (!previewGrid) return;
      previewGrid.innerHTML = '';

      if (selectedFiles.length === 0) {
        previewGrid.hidden = true;
        return;
      }

      previewGrid.hidden = false;
      selectedFiles.forEach((file, idx) => {
        const err = validateSingleFile(file);
        const url = URL.createObjectURL(file);
        objectUrls.push(url);

        const card = document.createElement('div');
        card.className = `preview-tile ${err ? 'has-error' : ''}`;

        const thumb = document.createElement('img');
        thumb.src = url;
        thumb.alt = file.name;
        thumb.className = 'preview-tile-img';

        const meta = document.createElement('div');
        meta.className = 'preview-tile-meta';

        const nameEl = document.createElement('span');
        nameEl.className = 'preview-tile-name';
        nameEl.textContent = file.name;

        const sizeEl = document.createElement('span');
        sizeEl.className = 'preview-tile-size';
        sizeEl.textContent = err || `${(file.size / (1024 * 1024)).toFixed(2)} MB • Ready`;

        meta.appendChild(nameEl);
        meta.appendChild(sizeEl);

        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'preview-remove-btn';
        removeBtn.setAttribute('aria-label', `Remove ${file.name}`);
        removeBtn.textContent = '×';
        removeBtn.addEventListener('click', () => {
          selectedFiles.splice(idx, 1);
          renderPreviews();
        });

        card.appendChild(thumb);
        card.appendChild(meta);
        card.appendChild(removeBtn);
        previewGrid.appendChild(card);
      });
    }

    function addIncomingFiles(fileList) {
      clearUploadErrors();
      const incoming = Array.from(fileList || []);
      if (incoming.length === 0) return;

      const availableSlots = maxPhotos - selectedFiles.length;
      if (availableSlots <= 0) {
        setFieldError('photos', `Maximum ${maxPhotos} photos per batch reached.`);
        return;
      }

      const toAdd = incoming.slice(0, availableSlots);
      selectedFiles = selectedFiles.concat(toAdd);
      if (incoming.length > availableSlots) {
        setFieldError('photos', `Only the first ${availableSlots} photo(s) were added (max ${maxPhotos} per batch).`);
      }

      fileInput.value = '';
      renderPreviews();
    }

    fileInput.addEventListener('change', () => {
      addIncomingFiles(fileInput.files);
    });

    ['dragenter', 'dragover'].forEach((evt) => {
      dropzone.addEventListener(evt, (e) => {
        e.preventDefault();
        dropzone.classList.add('is-dragover');
      });
    });

    ['dragleave', 'drop'].forEach((evt) => {
      dropzone.addEventListener(evt, (e) => {
        e.preventDefault();
        dropzone.classList.remove('is-dragover');
      });
    });

    dropzone.addEventListener('drop', (e) => {
      addIncomingFiles(e.dataTransfer?.files);
    });

    if (captionInput && captionCounter) {
      captionInput.addEventListener('input', () => {
        captionCounter.textContent = `${captionInput.value.length} / ${maxCaption}`;
      });
    }

    if (uploadAnotherBtn) {
      uploadAnotherBtn.addEventListener('click', () => {
        selectedFiles = [];
        renderPreviews();
        form.querySelector('#upload-title').value = '';
        if (captionInput) captionInput.value = '';
        if (captionCounter) captionCounter.textContent = `0 / ${maxCaption}`;
        const consentBox = document.getElementById('upload-public-consent');
        if (consentBox) consentBox.checked = false;
        clearUploadErrors();
        if (successPanel) successPanel.hidden = true;
        form.hidden = false;
      });
    }

    form.addEventListener('submit', (e) => {
      e.preventDefault();
      clearUploadErrors();

      const displayNameInput = document.getElementById('upload-display-name');
      const titleInput = document.getElementById('upload-title');
      const consentCheckbox = document.getElementById('upload-public-consent');

      const displayName = (displayNameInput?.value || '').trim();
      const caption = (captionInput?.value || '').trim();
      const hasConsent = Boolean(consentCheckbox?.checked);

      let valid = true;

      if (nameMode === 'guest') {
        if (!isValidVisitorBase(normalizeVisitorBase(displayName))) {
          setFieldError('display_name', 'Please enter a name with at least 2 characters including a letter (a number is added for you).');
          valid = false;
        }
      } else if (displayName.length < 2 || displayName.length > 80) {
        setFieldError('display_name', 'Please enter your display name (2-80 characters).');
        valid = false;
      }

      if (selectedFiles.length < minPhotos) {
        setFieldError('photos', `Please select at least ${minPhotos} photo${minPhotos === 1 ? '' : 's'}.`);
        valid = false;
      } else if (selectedFiles.length > maxPhotos) {
        setFieldError('photos', `You may upload at most ${maxPhotos} photos per batch.`);
        valid = false;
      } else {
        const invalidMsgs = selectedFiles
          .map((f) => validateSingleFile(f))
          .filter(Boolean);
        if (invalidMsgs.length > 0) {
          setFieldError('photos', invalidMsgs[0]);
          valid = false;
        }
      }

      if (caption.length > maxCaption) {
        setFieldError('caption', `Caption must be ${maxCaption} characters or fewer.`);
        valid = false;
      }

      if (!hasConsent) {
        setFieldError('public_consent', 'You must agree to public slideshow display before uploading.');
        valid = false;
      }

      if (!valid) {
        showUploadAlert('Please fix the highlighted fields before uploading.');
        return;
      }

      const payload = new FormData();
      payload.append('csrf_token', getCsrfToken());
      payload.append('display_name', displayName);
      payload.append('title', (titleInput?.value || '').trim());
      payload.append('caption', caption);
      payload.append('public_consent', '1');
      selectedFiles.forEach((file) => {
        payload.append('photos[]', file, file.name);
      });

      const btnLabel = submitBtn?.querySelector('.btn-label');
      const origBtnText = btnLabel ? btnLabel.textContent : '';
      if (submitBtn) submitBtn.disabled = true;
      if (btnLabel) btnLabel.textContent = 'Uploading...';
      if (progressWrap) progressWrap.hidden = false;
      if (progressBar) progressBar.style.width = '0%';
      if (progressPct) progressPct.textContent = '0%';

      const xhr = new XMLHttpRequest();
      xhr.open('POST', 'api/upload.php', true);
      xhr.setRequestHeader('X-CSRF-Token', getCsrfToken());

      xhr.upload.addEventListener('progress', (evt) => {
        if (!evt.lengthComputable) return;
        const pct = Math.min(100, Math.round((evt.loaded / evt.total) * 100));
        if (progressBar) progressBar.style.width = `${pct}%`;
        if (progressPct) progressPct.textContent = `${pct}%`;
      });

      xhr.addEventListener('load', () => {
        if (submitBtn) submitBtn.disabled = false;
        if (btnLabel) btnLabel.textContent = origBtnText;
        if (progressWrap) progressWrap.hidden = true;

        let data = {};
        try {
          data = JSON.parse(xhr.responseText || '{}');
        } catch {
          showUploadAlert('Unexpected server response during upload.');
          return;
        }

        if (data.csrf_token) {
          setCsrfToken(data.csrf_token);
        }

        if (xhr.status < 200 || xhr.status >= 300 || !data.ok) {
          if (data.errors) {
            Object.entries(data.errors).forEach(([k, v]) => setFieldError(k, v));
          }
          showUploadAlert(data.message || 'Upload failed.');
          return;
        }

        showToast(data.message || 'Photos published live!', 'success');

        if (successPanel) {
          const batchTag = document.getElementById('success-batch-id');
          const heading = document.getElementById('success-heading');
          const subtext = document.getElementById('success-subtext');
          const thumbsWrap = document.getElementById('upload-result-thumbs');
          const liveLink = document.getElementById('btn-launch-live-slideshow');

          if (batchTag) batchTag.textContent = `Batch: ${data.upload_batch_id || ''}`;
          if (heading) heading.textContent = data.message || 'Photos Published Live!';
          const finalName = data.visitor?.display_name || displayName;
          if (subtext) {
            let visitorNote;
            if (data.visitor?.is_member) {
              visitorNote = `Uploaded as ${finalName}.`;
            } else if (data.visitor?.is_returning) {
              visitorNote = `Welcome back, ${finalName}! Your earlier photos are still in your slideshow.`;
            } else {
              visitorNote = `Your unique visitor name is ${finalName}. Come back from this same browser and your photos will be waiting.`;
            }
            subtext.textContent = `${visitorNote} Your photos are now live in your slideshow.`;
          }

          // A new visitor now has a cookie and a fixed name: lock the field for further uploads.
          if (nameInput && nameMode === 'guest' && data.visitor && !data.visitor.is_member) {
            nameInput.value = finalName;
            nameInput.readOnly = true;
            nameInput.dataset.nameMode = 'locked';
            nameMode = 'locked';
            if (namePreview) {
              namePreview.classList.add('is-locked');
              setNamePreview('This is your unique visitor name from your first upload. Your earlier photos stay linked to it.', null);
            }
          }
          if (liveLink && data.slideshow_url) {
            liveLink.href = data.slideshow_url;
          }
          if (thumbsWrap) {
            thumbsWrap.innerHTML = '';
            (data.photos || []).forEach((item) => {
              const fig = document.createElement('figure');
              fig.className = 'result-thumb-card';
              const img = document.createElement('img');
              img.src = item.file_path;
              img.alt = item.title || 'Uploaded photo';
              const cap = document.createElement('figcaption');
              cap.textContent = item.title || 'Uploaded photo';
              fig.appendChild(img);
              fig.appendChild(cap);
              thumbsWrap.appendChild(fig);
            });
          }

          form.hidden = true;
          successPanel.hidden = false;
        }
      });

      xhr.addEventListener('error', () => {
        if (submitBtn) submitBtn.disabled = false;
        if (btnLabel) btnLabel.textContent = origBtnText;
        if (progressWrap) progressWrap.hidden = true;
        showUploadAlert('Network error while uploading photos.');
      });

      xhr.send(payload);
    });
  }

  /* ------------------------------------------------------------------------
     Boot
     ------------------------------------------------------------------------ */
  document.addEventListener('DOMContentLoaded', () => {
    initMobileNav();
    initAuthModal();
    initLogoutButtons();
    initStatusRefresh();
    initUploadExperience();

    initSlider({
      containerId: 'hero-stage-frame',
      slideSelector: '.stage-slide',
      dotSelector: '.stage-dot',
      prevBtnId: 'stage-prev',
      nextBtnId: 'stage-next',
      toggleBtnId: 'stage-toggle',
    });

    initSlider({
      containerId: 'live-slideshow-shell',
      slideSelector: '.fs-slide',
      dotSelector: null,
      prevBtnId: 'fs-prev',
      nextBtnId: 'fs-next',
      toggleBtnId: 'fs-toggle',
      fullscreenBtnId: 'fs-fullscreen',
      enableKeyboard: true,
    });
  });
})();
