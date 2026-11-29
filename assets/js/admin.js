/**
 * PrismFrame Admin Console AJAX Controller
 * Restricted to active admin sessions enforced server-side in api/admin.php.
 */
(() => {
  'use strict';

  const ADMIN_API = 'api/admin.php';
  const currentAdminId = parseInt(document.body.dataset.currentAdminId || '0', 10);

  let dashboardData = {
    settings: {},
    users: [],
    visitors: [],
    photos: [],
    counts: {},
  };

  /* ------------------------------------------------------------------------
     Helpers: CSRF, Toast, Formatting & Escaping
     ------------------------------------------------------------------------ */
  function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') || '' : '';
  }

  function setCsrfToken(token) {
    if (!token) return;
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) meta.setAttribute('content', token);
  }

  function showToast(message, type = 'info') {
    const region = document.getElementById('toast-region');
    if (!region || !message) return;
    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    toast.textContent = message;
    region.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4200);
  }

  function formatDate(dateStr) {
    if (!dateStr) return 'Never';
    const d = new Date(dateStr.replace(' ', 'T'));
    if (Number.isNaN(d.getTime())) return dateStr;
    return d.toLocaleString(undefined, {
      month: 'short',
      day: 'numeric',
      hour: 'numeric',
      minute: '2-digit',
    });
  }

  function formatMb(bytes) {
    return `${(Number(bytes || 0) / (1024 * 1024)).toFixed(2)} MB`;
  }

  async function apiGetOverview() {
    const res = await fetch(`${ADMIN_API}?action=overview`, {
      method: 'GET',
      cache: 'no-store',
      credentials: 'same-origin',
    });
    const payload = await res.json();
    if (payload.csrf_token) setCsrfToken(payload.csrf_token);
    if (!res.ok || !payload.ok) {
      throw new Error(payload.message || 'Failed to load admin data.');
    }
    return payload.data;
  }

  async function apiPost(action, bodyObj) {
    const res = await fetch(`${ADMIN_API}?action=${encodeURIComponent(action)}`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': getCsrfToken(),
      },
      credentials: 'same-origin',
      body: JSON.stringify(bodyObj),
    });
    const payload = await res.json();
    if (payload.csrf_token) setCsrfToken(payload.csrf_token);
    if (!res.ok || !payload.ok) {
      const err = new Error(payload.message || 'Request failed.');
      err.errors = payload.errors || null;
      throw err;
    }
    return payload;
  }

  /* ------------------------------------------------------------------------
     Render KPI Strip & Header Pill
     ------------------------------------------------------------------------ */
  function renderSummary() {
    const counts = dashboardData.counts || {};
    const settings = dashboardData.settings || {};
    const isLive = Boolean(Number(settings.slideshow_enabled));

    const photosEl = document.getElementById('kpi-photos');
    const usersEl = document.getElementById('kpi-users');
    const visitorsEl = document.getElementById('kpi-visitors');
    const broadcastEl = document.getElementById('kpi-broadcast');
    const headerPill = document.getElementById('header-live-pill');

    if (photosEl) photosEl.textContent = `${counts.active_photos ?? 0} / ${counts.total_photos ?? 0}`;
    if (usersEl) usersEl.textContent = `${counts.active_users ?? 0} / ${counts.total_users ?? 0}`;
    if (visitorsEl) visitorsEl.textContent = `${counts.active_visitors ?? 0} / ${counts.total_visitors ?? 0}`;
    if (broadcastEl) {
      broadcastEl.textContent = isLive
        ? `Live (${settings.slideshow_seconds || 8}s)`
        : 'Disabled';
    }

    if (headerPill) {
      headerPill.classList.toggle('is-live', isLive);
      headerPill.classList.toggle('is-standby', !isLive);
      const span = headerPill.querySelector('span:last-child');
      if (span) span.textContent = isLive ? 'Slideshow Live' : 'Standby';
    }
  }

  /* ------------------------------------------------------------------------
     Render Settings Form Values
     ------------------------------------------------------------------------ */
  function syncSettingsForm() {
    const s = dashboardData.settings || {};
    const form = document.getElementById('admin-settings-form');
    if (!form || !s) return;

    const setVal = (name, val) => {
      const el = form.elements.namedItem(name);
      if (el && val !== undefined && val !== null) el.value = String(val);
    };
    const setChecked = (name, val) => {
      const el = form.elements.namedItem(name);
      if (el) el.checked = Boolean(Number(val));
    };

    setVal('slideshow_title', s.slideshow_title);
    setVal('slideshow_seconds', s.slideshow_seconds);
    setVal('transition_style', s.transition_style);
    setVal('min_photos_per_upload', s.min_photos_per_upload);
    setVal('max_photos_per_upload', s.max_photos_per_upload);
    setVal('min_file_size_mb', Number(s.min_file_size_mb ?? 0.01).toFixed(2));
    setVal('max_file_size_mb', Number(s.max_file_size_mb ?? 3.0).toFixed(2));
    setVal('allowed_extensions', s.allowed_extensions);
    setVal('max_caption_length', s.max_caption_length);
    setChecked('slideshow_enabled', s.slideshow_enabled);
    setChecked('allow_guest_uploads', s.allow_guest_uploads);
  }

  /* ------------------------------------------------------------------------
     Render Users Table
     ------------------------------------------------------------------------ */
  function renderUsers() {
    const tbody = document.getElementById('admin-users-tbody');
    if (!tbody) return;

    const query = (document.getElementById('users-search')?.value || '').trim().toLowerCase();
    const statusFilter = document.getElementById('users-status-filter')?.value || 'all';

    const filtered = (dashboardData.users || []).filter((u) => {
      if (statusFilter !== 'all' && u.status !== statusFilter) return false;
      if (query) {
        const hay = `${u.username} ${u.email}`.toLowerCase();
        if (!hay.includes(query)) return false;
      }
      return true;
    });

    tbody.innerHTML = '';
    if (filtered.length === 0) {
      const tr = document.createElement('tr');
      const td = document.createElement('td');
      td.colSpan = 5;
      td.className = 'muted-text';
      td.textContent = 'No matching user accounts.';
      tr.appendChild(td);
      tbody.appendChild(tr);
      return;
    }

    filtered.forEach((user) => {
      const tr = document.createElement('tr');

      const tdUser = document.createElement('td');
      const strong = document.createElement('strong');
      strong.textContent = user.username;
      const br = document.createElement('br');
      const small = document.createElement('small');
      small.className = 'muted-text';
      small.textContent = user.email;
      tdUser.append(strong, br, small);

      const tdRole = document.createElement('td');
      const roleSpan = document.createElement('span');
      roleSpan.className = `role-badge role-${user.role}`;
      roleSpan.textContent = user.role.toUpperCase();
      tdRole.appendChild(roleSpan);

      const tdCount = document.createElement('td');
      tdCount.textContent = String(user.photo_count ?? 0);

      const tdStatus = document.createElement('td');
      const statusSpan = document.createElement('span');
      statusSpan.className = `status-tag status-${user.status}`;
      statusSpan.textContent = user.status === 'active' ? 'Active' : 'Inactive';
      tdStatus.appendChild(statusSpan);

      const tdAction = document.createElement('td');
      if (Number(user.id) === currentAdminId) {
        const selfLabel = document.createElement('span');
        selfLabel.className = 'muted-text';
        selfLabel.textContent = 'Current Admin';
        tdAction.appendChild(selfLabel);
      } else {
        const nextStatus = user.status === 'active' ? 'inactive' : 'active';
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `btn btn-sm ${user.status === 'active' ? 'btn-ghost' : 'btn-primary'}`;
        btn.textContent = user.status === 'active' ? 'Deactivate' : 'Activate';
        btn.addEventListener('click', async () => {
          btn.disabled = true;
          try {
            const res = await apiPost('toggle_user_status', {
              user_id: Number(user.id),
              status: nextStatus,
            });
            dashboardData = res.data;
            renderAll();
            showToast(res.message, 'success');
          } catch (err) {
            showToast(err.message, 'error');
            btn.disabled = false;
          }
        });
        tdAction.appendChild(btn);
      }

      tr.append(tdUser, tdRole, tdCount, tdStatus, tdAction);
      tbody.appendChild(tr);
    });
  }

  /* ------------------------------------------------------------------------
     Render Visitors & visitor_access Table
     ------------------------------------------------------------------------ */
  function renderVisitors() {
    const tbody = document.getElementById('admin-visitors-tbody');
    if (!tbody) return;

    const query = (document.getElementById('visitors-search')?.value || '').trim().toLowerCase();
    const statusFilter = document.getElementById('visitors-status-filter')?.value || 'all';

    const filtered = (dashboardData.visitors || []).filter((v) => {
      if (statusFilter !== 'all' && v.status !== statusFilter) return false;
      if (query && !String(v.display_name || '').toLowerCase().includes(query)) return false;
      return true;
    });

    tbody.innerHTML = '';
    if (filtered.length === 0) {
      const tr = document.createElement('tr');
      const td = document.createElement('td');
      td.colSpan = 6;
      td.className = 'muted-text';
      td.textContent = 'No matching visitors recorded yet.';
      tr.appendChild(td);
      tbody.appendChild(tr);
      return;
    }

    filtered.forEach((visitor) => {
      const tr = document.createElement('tr');

      const tdName = document.createElement('td');
      const strong = document.createElement('strong');
      strong.textContent = visitor.display_name;
      tdName.appendChild(strong);

      const tdPhotos = document.createElement('td');
      tdPhotos.textContent = String(visitor.photo_count ?? 0);

      const tdSeen = document.createElement('td');
      tdSeen.textContent = formatDate(visitor.last_seen_at);

      // Visitor status toggle button
      const tdStatus = document.createElement('td');
      const statusBtn = document.createElement('button');
      statusBtn.type = 'button';
      statusBtn.className = `status-toggle-btn status-${visitor.status}`;
      statusBtn.textContent = visitor.status === 'active' ? 'Active' : 'Inactive';
      statusBtn.title = 'Click to toggle visitors.status';

      // Upload enabled checkbox
      const tdUpload = document.createElement('td');
      const uploadToggle = document.createElement('input');
      uploadToggle.type = 'checkbox';
      uploadToggle.className = 'admin-switch-input';
      uploadToggle.checked = Boolean(Number(visitor.upload_enabled));
      uploadToggle.setAttribute('aria-label', `Allow uploads for ${visitor.display_name}`);
      tdUpload.appendChild(uploadToggle);

      // Slideshow enabled checkbox
      const tdSlideshow = document.createElement('td');
      const slideshowToggle = document.createElement('input');
      slideshowToggle.type = 'checkbox';
      slideshowToggle.className = 'admin-switch-input';
      slideshowToggle.checked = Boolean(Number(visitor.slideshow_enabled));
      slideshowToggle.setAttribute('aria-label', `Show slideshow photos for ${visitor.display_name}`);
      tdSlideshow.appendChild(slideshowToggle);

      async function saveVisitorState(nextStatus, nextUpload, nextSlideshow) {
        statusBtn.disabled = true;
        uploadToggle.disabled = true;
        slideshowToggle.disabled = true;
        try {
          const res = await apiPost('update_visitor_access', {
            visitor_id: Number(visitor.id),
            status: nextStatus,
            upload_enabled: nextUpload ? 1 : 0,
            slideshow_enabled: nextSlideshow ? 1 : 0,
          });
          dashboardData = res.data;
          renderAll();
          showToast(res.message, 'success');
        } catch (err) {
          showToast(err.message, 'error');
          renderVisitors();
        }
      }

      statusBtn.addEventListener('click', () => {
        const nextStatus = visitor.status === 'active' ? 'inactive' : 'active';
        saveVisitorState(nextStatus, uploadToggle.checked, slideshowToggle.checked);
      });

      uploadToggle.addEventListener('change', () => {
        saveVisitorState(visitor.status, uploadToggle.checked, slideshowToggle.checked);
      });

      slideshowToggle.addEventListener('change', () => {
        saveVisitorState(visitor.status, uploadToggle.checked, slideshowToggle.checked);
      });

      tdStatus.appendChild(statusBtn);
      tr.append(tdName, tdPhotos, tdSeen, tdStatus, tdUpload, tdSlideshow);
      tbody.appendChild(tr);
    });
  }

  /* ------------------------------------------------------------------------
     Render Photos Grid with Uploader Details & Active/Inactive Toggle
     ------------------------------------------------------------------------ */
  function renderPhotos() {
    const grid = document.getElementById('admin-photos-grid');
    if (!grid) return;

    const uploaderFilter = document.getElementById('photos-uploader-filter')?.value || 'all';
    const statusFilter = document.getElementById('photos-status-filter')?.value || 'all';

    const filtered = (dashboardData.photos || []).filter((p) => {
      if (uploaderFilter !== 'all' && p.uploader_type !== uploaderFilter) return false;
      if (statusFilter !== 'all' && p.status !== statusFilter) return false;
      return true;
    });

    grid.innerHTML = '';
    if (filtered.length === 0) {
      const emptyMsg = document.createElement('p');
      emptyMsg.className = 'muted-text';
      emptyMsg.textContent = 'No photos match the current filters.';
      grid.appendChild(emptyMsg);
      return;
    }

    filtered.forEach((photo) => {
      const card = document.createElement('article');
      card.className = `photo-card ${photo.status === 'inactive' ? 'is-inactive-card' : ''}`;

      const thumbWrap = document.createElement('div');
      thumbWrap.className = 'photo-thumb-wrap';
      const img = document.createElement('img');
      img.src = photo.file_path;
      img.alt = photo.title;
      img.className = 'photo-thumb';
      img.loading = 'lazy';
      thumbWrap.appendChild(img);

      const body = document.createElement('div');
      body.className = 'photo-card-body';

      const topRow = document.createElement('div');
      topRow.className = 'photo-meta';

      const statusTag = document.createElement('span');
      statusTag.className = `status-tag status-${photo.status}`;
      statusTag.textContent = photo.status === 'active' ? 'Active' : 'Inactive';

      const sizeSpan = document.createElement('span');
      sizeSpan.textContent = formatMb(photo.file_size_bytes);
      topRow.append(statusTag, sizeSpan);

      const titleEl = document.createElement('h3');
      titleEl.className = 'photo-title';
      titleEl.textContent = photo.title;

      body.append(topRow, titleEl);

      if (photo.caption) {
        const capEl = document.createElement('p');
        capEl.className = 'photo-caption';
        capEl.textContent = photo.caption;
        body.appendChild(capEl);
      }

      // Uploader details (user vs visitor)
      const uploaderBox = document.createElement('div');
      uploaderBox.className = 'admin-uploader-box';

      const sourceBadge = document.createElement('span');
      sourceBadge.className = `role-badge ${photo.uploader_type === 'user' ? 'role-user' : 'role-visitor'}`;
      sourceBadge.textContent = photo.uploader_type === 'user' ? 'User' : 'Visitor';

      const uploaderText = document.createElement('span');
      uploaderText.className = 'admin-uploader-name';
      if (photo.uploader_type === 'user') {
        const handle = photo.user_username ? `@${photo.user_username}` : photo.uploader_name;
        const ownerState = photo.user_status && photo.user_status !== 'active' ? ` (${photo.user_status})` : '';
        uploaderText.textContent = `${handle}${ownerState}`;
        if (photo.user_email) uploaderText.title = photo.user_email;
      } else {
        const vName = photo.visitor_display_name || photo.uploader_name;
        const blocked =
          (photo.visitor_status && photo.visitor_status !== 'active') || !photo.visitor_slideshow_enabled;
        uploaderText.textContent = `${vName}${blocked ? ' (blocked)' : ''}`;
      }

      uploaderBox.append(sourceBadge, uploaderText);
      body.appendChild(uploaderBox);

      const timeRow = document.createElement('div');
      timeRow.className = 'photo-meta admin-photo-time';
      timeRow.textContent = formatDate(photo.created_at);
      body.appendChild(timeRow);

      const toggleBtn = document.createElement('button');
      toggleBtn.type = 'button';
      toggleBtn.className = `btn btn-sm btn-block ${photo.status === 'active' ? 'btn-ghost' : 'btn-primary'}`;
      toggleBtn.textContent = photo.status === 'active' ? 'Set Inactive' : 'Restore Active';
      toggleBtn.addEventListener('click', async () => {
        toggleBtn.disabled = true;
        const nextStatus = photo.status === 'active' ? 'inactive' : 'active';
        try {
          const res = await apiPost('toggle_photo_status', {
            photo_id: Number(photo.id),
            status: nextStatus,
          });
          dashboardData = res.data;
          renderAll();
          showToast(res.message, 'success');
        } catch (err) {
          showToast(err.message, 'error');
          toggleBtn.disabled = false;
        }
      });

      body.appendChild(toggleBtn);
      card.append(thumbWrap, body);
      grid.appendChild(card);
    });
  }

  function renderAll() {
    renderSummary();
    syncSettingsForm();
    renderUsers();
    renderVisitors();
    renderPhotos();
  }

  /* ------------------------------------------------------------------------
     Settings Form AJAX Submit
     ------------------------------------------------------------------------ */
  function initSettingsForm() {
    const form = document.getElementById('admin-settings-form');
    const alertBox = document.getElementById('admin-settings-alert');
    const saveBtn = document.getElementById('btn-save-settings');
    if (!form) return;

    function clearErrors() {
      if (alertBox) {
        alertBox.hidden = true;
        alertBox.textContent = '';
        alertBox.className = 'form-alert';
      }
      form.querySelectorAll('.field-error').forEach((el) => (el.textContent = ''));
      form.querySelectorAll('.is-invalid').forEach((el) => el.classList.remove('is-invalid'));
    }

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      clearErrors();

      const btnLabel = saveBtn?.querySelector('.btn-label');
      const origLabel = btnLabel ? btnLabel.textContent : '';
      if (saveBtn) saveBtn.disabled = true;
      if (btnLabel) btnLabel.textContent = 'Saving...';

      const payload = {
        slideshow_title: form.elements.namedItem('slideshow_title').value.trim(),
        slideshow_seconds: Number(form.elements.namedItem('slideshow_seconds').value),
        transition_style: form.elements.namedItem('transition_style').value,
        min_photos_per_upload: Number(form.elements.namedItem('min_photos_per_upload').value),
        max_photos_per_upload: Number(form.elements.namedItem('max_photos_per_upload').value),
        min_file_size_mb: Number(form.elements.namedItem('min_file_size_mb').value),
        max_file_size_mb: Number(form.elements.namedItem('max_file_size_mb').value),
        allowed_extensions: form.elements.namedItem('allowed_extensions').value.trim(),
        max_caption_length: Number(form.elements.namedItem('max_caption_length').value),
        slideshow_enabled: form.elements.namedItem('slideshow_enabled').checked ? 1 : 0,
        allow_guest_uploads: form.elements.namedItem('allow_guest_uploads').checked ? 1 : 0,
      };

      try {
        const res = await apiPost('update_settings', payload);
        dashboardData = res.data;
        renderAll();
        if (alertBox) {
          alertBox.textContent = res.message;
          alertBox.className = 'form-alert is-success';
          alertBox.hidden = false;
        }
        showToast(res.message, 'success');
      } catch (err) {
        if (err.errors) {
          Object.entries(err.errors).forEach(([field, msg]) => {
            const errEl = form.querySelector(`[data-error-for="${field}"]`);
            const inputEl = form.querySelector(`[name="${field}"]`);
            if (errEl) errEl.textContent = msg;
            if (inputEl) inputEl.classList.add('is-invalid');
          });
        }
        if (alertBox) {
          alertBox.textContent = err.message;
          alertBox.className = 'form-alert is-error';
          alertBox.hidden = false;
        }
        showToast(err.message, 'error');
      } finally {
        if (saveBtn) saveBtn.disabled = false;
        if (btnLabel) btnLabel.textContent = origLabel;
      }
    });
  }

  /* ------------------------------------------------------------------------
     Filters, Refresh & Boot
     ------------------------------------------------------------------------ */
  async function loadDashboard(showSuccessToast = false) {
    const refreshBtn = document.getElementById('btn-admin-refresh');
    if (refreshBtn) refreshBtn.disabled = true;
    try {
      dashboardData = await apiGetOverview();
      renderAll();
      if (showSuccessToast) {
        showToast('Admin dashboard refreshed.', 'success');
      }
    } catch (err) {
      showToast(err.message, 'error');
    } finally {
      if (refreshBtn) refreshBtn.disabled = false;
    }
  }

  document.addEventListener('DOMContentLoaded', () => {
    initSettingsForm();

    document.getElementById('btn-admin-refresh')?.addEventListener('click', () => loadDashboard(true));
    document.getElementById('users-search')?.addEventListener('input', renderUsers);
    document.getElementById('users-status-filter')?.addEventListener('change', renderUsers);
    document.getElementById('visitors-search')?.addEventListener('input', renderVisitors);
    document.getElementById('visitors-status-filter')?.addEventListener('change', renderVisitors);
    document.getElementById('photos-uploader-filter')?.addEventListener('change', renderPhotos);
    document.getElementById('photos-status-filter')?.addEventListener('change', renderPhotos);

    loadDashboard(false);
  });
})();
