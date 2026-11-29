# AUDIT_REPORT.md: Code audit (bugs and exact fixes)

Scope: the whole delivered project, audited against the actual database schema, PHP/JS/CSS code and the local XAMPP setup. Nothing was added that the brief did not ask for. **No source file was changed**; every fix below is written out so that you can apply it yourself (each is small). Evidence comes from reading the code and from the test run in [`TEST_PLAN.md`](TEST_PLAN.md) (case ids in brackets).

No real passwords, keys or secrets appear in this document. (The `.env` in the delivered zip has an empty `DB_PASS`.)

---

## 1. Bugs and fixes, most important first

| ID | Severity | Area | Short description |
|---|---|---|---|
| B-01 | High | SQL / setup | `schema.sql` creates database `slideshow`, not `visitor_slideshow_db` |
| B-02 | High | Security | `.env` and `storage/logs/` are downloadable (no `.htaccess`) |
| B-03 | High | Repo | No `.gitignore`; `uploads/` holds real visitor photos; README claimed a `.gitignore` |
| B-04 | Medium | Security | Password-reset link is written to a log file even outside local mode |
| B-05 | Medium | Docs | Previous docs contradicted the code (10 points) |
| B-06 | Low | Validation | Size is checked before extension, so the message can be misleading |
| B-07 | Low | Auth | Registration race gives HTTP 500 instead of 409 |
| B-08 | Low | SQL/JSON naming | `approved_count` / `pending_count` actually mean active / inactive |
| B-09 | Low | Admin | Lists are capped without pagination |
| B-10 | Info | Uploads | Two simultaneous first uploads from one browser create two visitors |

### B-01 Database name mismatch (High)  [ENV-05]

- **Where:** `database/schema.sql` lines 4 and 8; `database/migration_unique_visitor_names.sql` (`USE`).
- **What happens:** The assignment prompts and `.env.example` use `visitor_slideshow_db`. The schema runs `CREATE DATABASE IF NOT EXISTS slideshow` and `USE slideshow`, so a correct import still creates a different database, and an `.env` copied from `.env.example` points at a database that does not exist (`#1049 Unknown database`).
- **Exact fix:** replace `slideshow` with `visitor_slideshow_db` in the three places and use `DB_NAME=visitor_slideshow_db`:

```sql
-- schema.sql
CREATE DATABASE IF NOT EXISTS `visitor_slideshow_db`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `visitor_slideshow_db`;
```
```sql
-- migration_unique_visitor_names.sql
USE `visitor_slideshow_db`;
```

Until the fix is applied the README tells you to use `DB_NAME=slideshow`.

### B-02 `.env` and logs reachable over HTTP (High)  [SEC-06, SEC-07]

- **Where:** project root (no `.htaccess`), `storage/logs/password_resets.log`.
- **What happens:** On the PHP built-in server `GET /.env` returned the file and `GET /storage/logs/password_resets.log` returned the reset links. A default XAMPP Apache serves every file under `htdocs` too, and the project contains no `.htaccess`, so the same exposure is expected there (Apache itself was **not** tested, see TEST_PLAN section 12). With a real password in `.env` this leaks database credentials.
- **Exact fix:** add `Anti/.htaccess`:

```apache
Options -Indexes

<FilesMatch "^(\.env.*|\.gitignore|\.htaccess)$">
  Require all denied
</FilesMatch>
<FilesMatch "\.(sql|log|md)$">
  Require all denied
</FilesMatch>

<IfModule mod_rewrite.c>
  RewriteEngine On
  RewriteRule ^(storage|database|config|includes)(/|$) - [F,L]
</IfModule>
```

and `Anti/uploads/.htaccess` (photos are data, never code):

```apache
Options -Indexes -ExecCGI
<FilesMatch "\.(php|phtml|phar|php[0-9])$">
  Require all denied
</FilesMatch>
```

Then check `http://localhost/Anti/.env` returns 403. Keep `.env` out of the web root in production.

### B-03 No `.gitignore`; personal photos in the folder (High)

- **Where:** repository root, `uploads/`.
- **What happens:** The assignment says never to commit secrets, and the photos are images of real people shown with consent only for the slideshow. The delivered folder has no `.gitignore` (the old README said it did), contains a real `.env`, and `uploads/` holds 5 photos that would be published with the repository.
- **Exact fix:** create `.gitignore` **before the first commit**:

```gitignore
.env
uploads/*
!uploads/.gitkeep
storage/
.DS_Store
Thumbs.db
.vscode/
.idea/
```

Create an empty `uploads/.gitkeep`, delete the 5 photos from `uploads/`, and if anything was committed already remove it with `git rm -r --cached .env uploads` (and rewrite history if a real secret was ever pushed).

### B-04 Reset link logged outside local mode (Medium)  [SEC-07]

- **Where:** `api/auth.php`, `handleRequestReset()`: `logResetDispatch(...)` is called unconditionally, while the JSON link is correctly limited to `APP_ENV=local`.
- **What happens:** In production the one-time reset URL is still appended to `storage/logs/password_resets.log` (and that file is web-readable, see B-02), so anyone can take over any account whose reset was requested.
- **Exact fix:** log only in local mode:

```php
$resetUrl = appBaseUrl() . '/index.php?reset_token=' . urlencode($rawToken);

if (isLocalEnvironment()) {
    logResetDispatch((string) $user['email'], $resetUrl);
    $devResetUrl = $resetUrl;
    $devResetToken = $rawToken;
}
```

### B-05 Documentation did not match the code (Medium)

The earlier documents were checked line by line against the code. These statements were wrong and are corrected in the new files:

| Old statement | Actual code |
|---|---|
| Slideshow polls every 10 s | **4 s** (`BASE_POLL_MS = 4000`), backing off to 12 s when offline |
| Visitor cookie lasts 1 year, refreshed in `resolveOrCreateVisitor()` | **180 days** (`VISITOR_COOKIE_TTL_SECONDS = 15552000`); re-issued in `api/upload.php` after the commit |
| Reset token valid 1 hour and deleted when used | **30 minutes**; `used_at` is set and the row is kept |
| Passwords "bcrypt cost 12" | `password_hash(..., PASSWORD_DEFAULT)` |
| Session cookie `VSS_SESSION`, configurable by `.env` | Fixed name **`VSS_SESSID`** |
| `.env` keys `UPLOAD_DIR`, `SESSION_NAME`, `SESSION_LIFETIME` | Not read anywhere; only 8 keys are used |
| Stored name `{uuid4}_{slug}.{ext}` | `vss_<YYYYMMDD>_<HHMMSS>_<24 hex>.<ext>` |
| "Reset flow uses `mail()`" (AI log) | No `mail()` call exists; the link goes to the response (local mode) and a log file |
| ER diagram: `upload_batches.id` integer, no `used_at`, no `updated_at` | `CHAR(36)` UUID; `used_at` and `updated_at` exist |
| Test plan with every "Actual" = "—" | Filled in by `TEST_PLAN.md` |

### B-06 Misleading validation message (Low)  [UPL-22]

- **Where:** `api/upload.php`, per-file loop: the size checks run before the extension check.
- **What happens:** A tiny non-image (e.g. a 57-byte `.gif`) is reported as "smaller than the minimum 0.01 MB" instead of "unsupported extension". It is still rejected, so this is cosmetic.
- **Exact fix:** move the extension block above the size block:

```php
$origExt = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
if (!in_array($origExt, $allowedExts, true)) {
    $fileErrors[] = sprintf('%s has an unsupported extension (.%s). Allowed: %s.', $origName, $origExt ?: 'none', implode(', ', $allowedExts));
    continue;
}

$sizeBytes = (int) ($file['size'] ?? 0);
if ($sizeBytes < $minBytes) { /* existing code */ }
if ($sizeBytes > $maxBytes) { /* existing code */ }
```

### B-07 Registration race returns HTTP 500 (Low)  (by code reading, not reproduced)

- **Where:** `api/auth.php`, `handleRegister()`: a `SELECT` for an existing user is followed by an `INSERT`. Two simultaneous registrations with the same email can both pass the `SELECT`; the second `INSERT` hits the UNIQUE index and throws.
- **Exact fix:** wrap the insert:

```php
try {
    $insertStmt->execute([/* same parameters */]);
} catch (PDOException $e) {
    if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
        jsonResponse(['ok' => false, 'message' => 'Account details are already in use.'], 409);
    }
    throw $e;
}
```

### B-08 Names that say "approved/pending" but mean active/inactive (Low)

- **Where:** `includes/helpers.php` (`approved_count`, `pending_count`), `api/status.php`, `index.php` lines 30-31, `includes/partials/header.php` (admin nav badge), heading "Approved Visitor Showcase".
- **What happens:** `approved_count` is the number of **active** photos and `pending_count` the number of **inactive** photos; there is no approval step in this app. The values are correct, only the names are misleading (an earlier rename attempt broke callers, so the names were left alone).
- **Exact fix (optional, do all in one edit):** rename the two keys to `active_count` / `inactive_count` in `helpers.php`, `api/status.php`, `index.php` and `header.php`, and rename the heading to "Active Visitor Showcase". Run `php -l` on every file afterwards.

### B-09 Admin lists are capped (Low)

- **Where:** `api/admin.php`, `loadAdminDashboardData()`: `LIMIT 100` users, `LIMIT 100` visitors, `LIMIT 120` photos.
- **What happens:** On a busy event older rows cannot be reached from the panel, and the dashboard counters count only the loaded rows.
- **Fix:** add `LIMIT/OFFSET` parameters and "Load more", or compute the counters with `SELECT COUNT(*)`. Not needed for a small demo, documented as a limitation.

### B-10 Two first uploads from one browser (Info)  (by code reading)

- **Where:** `api/upload.php` issues the cookie only after the transaction commits.
- **What happens:** Two truly simultaneous first-ever uploads from the same browser (cookie not yet set) create two visitor rows. Later uploads use whichever cookie arrived last. This is a deliberate trade-off: a failed upload must not leave a cookie behind. No fix is required; it is listed in ARCHITECTURE section 7.

---

## 2. Audit checklist (what was examined)

| Area asked in the brief | Result |
|---|---|
| Auth and inactive blocking | Correct: login, reset and every later request check `status = 'active'`; deactivated users are logged out on the next request [LOG-03, LOG-05, RST]. |
| Consent | Required on client and server; saved with `consented_at` on `photos` and `upload_batches` [UPL-03, UPL-17]. |
| Format, count and MB limits | Enforced from `slideshow_settings` on both sides; limits changed in the admin panel take effect immediately [UPL-05…UPL-16, ADM-08]. Only B-06 (message order). |
| Simultaneous uploads | Safe: random filenames, UUID batch ids, transaction with file clean-up [CON-01, CON-02]. See B-10 for the cookie edge case. |
| Returning-visitor playback | Correct: all earlier photos are returned for the cookie's visitor [VIS-03, PRV-01]. |
| Active / inactive filtering | The feed requires an active photo **and** an active owner **and** `slideshow_enabled = 1` **and** the global switch [SLD-04, SLD-07…SLD-10]. Missing `visitor_access` rows are treated as enabled via `COALESCE`. |
| Fullscreen CSS sizing | `100vw × 100dvh`, `overflow: hidden`, `object-fit: contain` over a blurred backdrop; no scrollbars at 5 tested viewports [SLD-12]. |
| SQL ↔ JSON mismatches | Feed, admin and upload JSON keys match the queries. The only mismatch is naming (B-08). Named parameters are never repeated in one statement, which matters because emulated prepares are off. |
| Security | Prepared statements, escaping, CSRF and upload checks are sound. Gaps: B-02, B-03, B-04. |

---

## 3. Suggested order to apply the fixes

1. B-03 (`.gitignore`, remove photos and `.env` from the folder) before the first commit.
2. B-02 (`.htaccess` files) and B-04 (one `if`).
3. B-01 (database name) and update your local `.env`.
4. Optional: B-06, B-07, B-08, B-09.
5. Re-run the cases in `TEST_PLAN.md` that are marked ❌ and fill in section 12 there.
