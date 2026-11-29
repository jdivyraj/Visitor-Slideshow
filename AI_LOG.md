# AI_LOG.md: Key AI interactions

Eight key interactions with the AI, in order. Every entry records what was asked, what came back, and what was decided. Five of them (3, 4, 6, 7 and 8) include a case where **the AI output was wrong or incomplete**, how it was noticed and how it was fixed. Full wording of the prompts is in [`PROMPTS.md`](PROMPTS.md).

> **Before you submit, read this once.** Entries are written from the prompts you supplied and from evidence in the code and in the test run (`TEST_PLAN.md`). Entries marked **"from the original log"** (3, 4 partly, 8) come from your earlier AI log and could not be re-created from the code; confirm they describe what really happened, because you may be asked to explain each one in the live demo. Entries marked **"found in this audit"** were verified directly.

---
## Prompt 1: Home page, authentication and main stylesheet

**ROLE:** Frontend and full-stack PHP developer crafting the main Home Page, the Authentication/Authorization flow and the flagship stylesheet for a local Visitor Photo Slideshow web app on XAMPP/MySQL (`visitor_slideshow_db`).

**CONSTRAINT:** Strictly HTML, CSS, JavaScript (AJAX), PHP (PDO) and MySQL; no heavy frameworks, no hardcoded DB credentials. The main CSS must look like a genuine, modern live-slideshow and photo-sharing showcase: clean typography, balanced spacing, smooth hover/focus states, responsive mobile/tablet/desktop, no clutter.

**TASK:**
1. A rich, responsive Home Page (`index.php` + shared CSS/JS) as the central hub: introduces the live visitor photo slideshow, shows the current slideshow rules/status, and gives direct access to upload photos, launch the slideshow, or open the admin panel (only when authorized as `admin`).
2. Register, Login, Logout and Password Reset (`users`, `password_reset_tokens`) reachable from the Home Page through a clean modal/drawer/tabbed UI and AJAX endpoints; block `inactive` users from logging in; manage PHP sessions and roles (`admin` vs `user` vs visitor/guest).
3. Structure the main CSS so it styles the Home Page, auth controls, upload cards and visual showcase across screen sizes.

**OUTPUT:** Clean PHP backend/auth files, Home Page HTML/PHP, JS/AJAX logic and main CSS, plus brief notes on session/role checks and home page navigation.

*Outcome:* implemented as asked; the modal has Login / Register / Reset tabs; the session is `VSS_SESSID`; `isAdmin()` and `requireAdminUser()` gate admin features.

## 1. Home page, authentication and stylesheet (Prompt 1)

- **Asked:** a Home hub, Register/Login/Logout/Password Reset via modal + AJAX, session roles, a modern responsive stylesheet.
- **AI produced:** `index.php`, `api/auth.php`, `includes/auth.php`, the auth modal, `app.js`, `main.css`.
- **Review result:** met the brief. Good choices kept: CSRF on every POST, `session_regenerate_id` at login, role and status re-read from the database on every request, generic "invalid credentials" message.
- **Decision:** reset links cannot be e-mailed on XAMPP, so with `APP_ENV=local` the link is returned in the JSON for the UI (ASSUMPTIONS #43).
---
## Prompt 2: Upload UI and AJAX endpoint

**ROLE:** Full-stack PHP and frontend developer building the client photo upload and returning-visitor experience.

**CONSTRAINT:** Same stack; clean, concise, easy to read; match the main website CSS. Valid uploads go straight to the live slideshow without a manual approval queue.

**TASK:**
1. Upload UI + AJAX endpoint with a name input, a **required public-display consent checkbox** (`public_consent`, `consented_at`) that clearly explains public slideshow display, and a multi-photo picker.
2. Validate allowed formats (`jpg,jpeg,png,webp`), min/max photo count and min/max MB (default max 3 MB) from `slideshow_settings`, on both client and server.
3. Identify or create returning visitors (`visitor_token_hash` + `display_name`, updating `last_seen_at`); enforce `visitors.status = 'active'`, `visitor_access.upload_enabled = 1`, or active user status; generate unique stored filenames + `upload_batch_id` so simultaneous uploads never overwrite files.
4. Clear AJAX feedback and an immediate button/link to start/view the live slideshow right after upload.

**OUTPUT:** PHP AJAX upload endpoint, UI/JS code, CSS additions, and brief notes on consent, file validation, returning-visitor matching and concurrent upload safety.

*Outcome:* implemented; see ARCHITECTURE section 4.1. Stored names are `vss_<date>_<24 hex>.<ext>` and batches use a UUIDv4.

## 2. Upload UI and endpoint (Prompt 2)

- **Asked:** consent checkbox, multi-photo picker, client and server validation from `slideshow_settings`, returning-visitor matching, concurrency-safe filenames and batch id.
- **AI produced:** `upload.php`, `api/upload.php`, `visitor.php`, JS preview tiles with per-file errors.
- **Review result:** all the listed rules work (TEST_PLAN UPL-01…UPL-21, CON-01, CON-02). One small flaw found in the audit: the size check runs before the extension check, so a tiny `.gif` is reported as "too small" instead of "unsupported format" (AUDIT_REPORT B-06). Cosmetic, the file is rejected either way.
---

## Prompt 3: Full-screen live slideshow and AJAX feed

**ROLE:** Full-stack PHP, JavaScript and CSS developer building the full-screen live slideshow display and AJAX feed.

**CONSTRAINT:** Same stack. Fill 100% of the viewport with zero scrollbars, crisp image scaling without stretching or awkward cropping, smooth slide transitions, and both a Fullscreen toggle button and the **F** keyboard shortcut for TV, projector or monitor display. Both visitors and logged-in users may watch.

**TASK:**
1. A PHP AJAX feed endpoint returning `slideshow_settings` (`slideshow_seconds`, `slideshow_enabled`) and **active** photos only from **active** users or **active** visitors (`visitor_access.slideshow_enabled = 1` and `slideshow_settings.slideshow_enabled = 1`), including returning visitors' previous active photos.
2. A full-screen player that polls via AJAX without page reload, plays newly uploaded photos promptly, immediately excludes any photo/user/visitor set to inactive, and shows clean fallback/retrying states when the queue is empty or the local connection briefly drops.

**OUTPUT:** PHP feed endpoint, full-screen HTML/CSS/JS player, and brief notes on viewport sizing, AJAX sync, returning-visitor playback and fallback states.

*Outcome:* implemented; verified at five viewports with no scrollbars (TEST_PLAN SLD-12).

## 3. Slideshow feed dropped photos of some visitors (Prompt 3) — **AI error** (from the original log)

- **Asked:** feed with active photos only from active users/visitors and `visitor_access.slideshow_enabled = 1`.
- **AI produced:** a query joining `visitor_access` with `INNER JOIN`.
- **What was wrong:** a visitor with no `visitor_access` row (deleted by hand or created before the table was filled) silently lost every photo.
- **How it was noticed:** code review of the SQL against how visitors are created.
- **Fix:** `LEFT JOIN visitor_access` and `COALESCE(va.slideshow_enabled, 1) = 1` (present in `api/slideshow_feed.php`, `helpers.php` and `admin.php`). A missing row now means "enabled".
- **Still true today:** the feed also requires an active photo, an active owner and the global switch (SLD-04, SLD-07 to SLD-10).
----
## Prompt 4: Admin panel

**ROLE:** Full-stack PHP developer building the Admin panel.

**CONSTRAINT:** Same stack, no hardcoded secrets, clean and readable, aligned with the main visual style. Restrict **all** admin pages and AJAX endpoints to authenticated `admin` sessions.

**TASK:**
1. Admin AJAX backend + UI to view users and toggle `users.status` between `active` and `inactive`.
2. Display photos with uploader details (`user` or `visitor`) and toggle `photos.status`.
3. Manage visitors (`visitors.status`, `visitor_access.upload_enabled`, `visitor_access.slideshow_enabled`).
4. Update `slideshow_settings`: slide duration in seconds, min/max photo count, min/max file size in MB (default max 3 MB), allowed extensions (`jpg,jpeg,png,webp`) and `slideshow_enabled`.

**OUTPUT:** PHP AJAX endpoints and Admin HTML/CSS/JS, plus brief notes on admin session protection and database updates.

*Outcome:* implemented; the settings form also edits the title, transition style, caption length and the guest-upload switch.

## 4. Admin toggle did nothing when the access row was missing (Prompt 4) — **AI error** (from the original log; fix verified)

- **Asked:** toggle `visitor_access.upload_enabled` / `slideshow_enabled`.
- **AI produced:** a plain `UPDATE ... WHERE visitor_id = ?`.
- **What was wrong:** if no row existed the `UPDATE` changed nothing but the API still answered success.
- **How it was noticed:** manual test: delete a visitor's `visitor_access` row in phpMyAdmin, then toggle it in the panel.
- **Fix:** an upsert, `INSERT ... ON DUPLICATE KEY UPDATE`, inside a transaction together with the `visitors.status` update (`handleUpdateVisitorAccess()`).
- **Re-verified in this audit:** deleting the row and toggling re-creates it (TEST_PLAN ADM-05b).

## Prompt 5: Audit and documentation

**ROLE:** Strict PHP/JS/CSS code reviewer and technical writer auditing and documenting the app.

**CONSTRAINT:** Base everything strictly on the actual database schema, code and local XAMPP setup; add no unrequested features or frameworks; never include real passwords, keys or secrets.

**TASK:**
1. Audit the codebase for bugs in auth/inactive blocking, consent, format/count/MB limits, simultaneous uploads, returning-visitor playback, active/inactive filtering, fullscreen CSS sizing and SQL/JSON mismatches, with exact fixes.
2. Generate ready-to-save files: `.env.example` (placeholders only), `README.md`, `ASSUMPTIONS.md`, `AI_LOG.md` (6 to 8 key prompts, at least 2 AI errors with how they were caught and fixed), `ARCHITECTURE.md` (stack reasons, tables/relationships, at least one flow/ER diagram) and a manual test plan with expected and actual results.

**OUTPUT:** Bugs and exact fixes first, then each documentation file.

*Outcome:* [`AUDIT_REPORT.md`](AUDIT_REPORT.md), [`README.md`](README.md), [`ASSUMPTIONS.md`](ASSUMPTIONS.md), [`AI_LOG.md`](AI_LOG.md), [`ARCHITECTURE.md`](ARCHITECTURE.md), [`TEST_PLAN.md`](TEST_PLAN.md).

---
## 5. Guest privacy isolation (Prompt 6)

- **Asked:** visitors upload without login; each visitor sees only their own photos; returning visitors get their earlier photos.
- **AI produced:** `getViewerPhotoScope()` returning `all` (admin), `own` (visitor id and/or user id) or `none`, and `viewerScopeClause()` that turns it into SQL for the feed, the Home gallery and the status API.
- **Review result:** correct and fail-safe: an unknown or missing scope becomes `1 = 0`. Verified: A sees 4 photos and B 1 with no overlap, no cookie sees 0, a forged `?batch=` id leaks nothing (PRV-01, PRV-03, PRV-07).
- **Decision:** the prompt named `visitor_token`, `visitor_photos` and `fetch_slides.php`; the existing schema made a second table redundant, so the existing `visitors` / `photos` tables and `api/slideshow_feed.php` were used (ASSUMPTIONS, "Deviations").
## Prompt 6: Guest photo isolation and returning-visitor slideshow

**ROLE:** Senior Full-Stack PHP and MySQL developer who builds secure, session-and-cookie-based guest upload workflows without breaking existing layouts.

**CONSTRAINT:**
1. **No login required** to upload.
2. **Strict privacy isolation:** a visitor must only see their own uploaded photos, never photos of other visitors.
3. **Preserve** the existing UI/CSS and the Admin dashboard logic.
4. Clean, minimal, modular code.

**TASK:** Support anonymous guest uploads with persistent visitor tracking:
1. **Unique visitor identification:** without a login, check for a persistent cookie (e.g. `visitor_token`, 30 days) or PHP session; if none exists, generate a unique token and store it in the cookie and in MySQL.
2. **Upload and tagging:** link every uploaded image in the database to that visitor token.
3. **Returning visitor slideshow:** when the same visitor returns (detected by the cookie), automatically load their previous photos alongside new uploads. Queries must filter strictly with prepared statements (`WHERE visitor_token = ?`).

**OUTPUT:** An `ALTER TABLE` / `CREATE TABLE` to store the token; updated `upload.php` and `fetch_slides.php`; minimal JS/AJAX to load the personal slideshow on page load.

*Outcome and differences:* the project already had `visitors` and `photos`, so the token hash lives in `visitors.visitor_token_hash`, photos carry `visitor_id`, and the feed is `api/slideshow_feed.php`. The filter is `photos.visitor_id = <id of the cookie's visitor>` through `viewerScopeClause()`. The cookie is `VSS_VISITOR_TOKEN` (180 days). See ASSUMPTIONS "Deviations from the written prompts".

---


## 6. Unique names such as `Maya203` (Prompt 7) — **AI design flaw caught before shipping** (from the original log; fix verified)

- **Asked:** append the visitor id to the typed name (`maya` → `maya203`) with live auto-suggest.
- **AI produced:** `check_name.php`, name normalisation, `<name><id>` in `visitor.php`, a UNIQUE index and a migration script.
- **What was wrong:** appending an id to whatever the user typed can collide: `Maya1` + id 23 and `Maya` + id 123 are both `Maya123`.
- **How it was noticed:** working through examples while reviewing the naming function.
- **Fix:** `normalizeVisitorBaseName()` removes trailing digits and spaces first, so the trailing number is always exactly the visitor id. A new visitor is inserted with a placeholder name, then renamed in the same transaction, with a `-<id>` fallback if a legacy row blocks the name.
- **Verified:** two visitors typing `Maya` became `Maya1` and `Maya2`; typing `Priya203` previews `Priya<next id>`; 10 parallel visitors got 10 unique names (NAM-02, NAM-03, CON-01).

## Prompt 7: Auto-suggest and unique name + id (`maya` → `maya203`)

**ROLE:** Full-stack PHP, MySQL and JavaScript (AJAX) developer focused on clean indexing and real-time form UX.

**CONSTRAINT:**
1. **Unique naming format:** a typed name (e.g. `maya`) gets the database id appended with no space (`maya203`), so the stored value is guaranteed unique.
2. **Zero duplicate collisions:** two users with the same first name never overwrite or conflict in the database or file storage.
3. **Preserve existing design:** keep the form styling; only attach lightweight autocomplete/auto-format behaviour.
4. **Security and performance:** prepared statements (`LIKE ?`) and debounced AJAX requests.

**TASK:**
1. **Live auto-suggest (AJAX + PHP):** while the user types, call a PHP endpoint (`suggest_visitor.php`) that queries matching records and their primary key `id`.
2. **Auto-append id:** if a returning visitor is selected, populate `<name><id>` and bind the existing visitor id; if new, insert the record first, read `LAST_INSERT_ID()`, then store `<name><new_id>`.
3. **Database storage:** save the combined string (`maya203`) in the column so every record and slideshow lookup stays unique.

**OUTPUT:** The endpoint returning JSON matches (`id`, `name`, `unique_name`), a JS snippet for the input field, and updated PHP insert/lookup logic storing `maya203`.

*Outcome and differences:* the endpoint is `api/check_name.php` and returns a **preview** of the next free `<name><id>` (it does not list other visitors, for privacy; returning visitors are identified by cookie and their name is locked). New visitors are inserted first (placeholder name), then renamed to `<name><LAST_INSERT_ID>` in the same transaction; `visitors.display_name` is UNIQUE. Trailing digits typed by the user are stripped so `Maya1` + 23 can never equal `Maya` + 123. JS debounces requests (one request for eight quick keystrokes in the test).

## 7. Audit and documentation (Prompt 5) — **found in this audit: three AI errors**

- **Asked:** audit the code against the schema and write the documentation files.
- **AI produced (earlier drafts):** README, ASSUMPTIONS, ARCHITECTURE, AI log and test plan, plus the schema.
- **What was wrong, and how each was caught:**

| Error | How it was noticed | Fix |
|---|---|---|
| The schema creates database `slideshow` while the prompts, README and `.env.example` say `visitor_slideshow_db`. | Imported `schema.sql` into a clean MariaDB and listed the databases. | Three-line change documented in AUDIT_REPORT B-01; README uses the matching name meanwhile. |
| No `.htaccess` or `.gitignore`: `.env` and the reset-link log were served over HTTP, and 5 visitor photos sat in `uploads/`. | `GET /.env` and `GET /storage/logs/password_resets.log` both returned HTTP 200 (SEC-06, SEC-07). | `.htaccess` and `.gitignore` contents in AUDIT_REPORT B-02 / B-03; reset-link log restricted to local mode (B-04). |
| Earlier documents contradicted the code: poll 10 s (really 4 s), cookie 1 year (really 180 days), reset token 1 h and deleted (really 30 min, `used_at`), "bcrypt cost 12" (really `PASSWORD_DEFAULT`), a `mail()` call that does not exist, a test plan with no results. | Compared each statement with the source line and ran the tests. | All documents rewritten from the code (AUDIT_REPORT B-05). |

- **Lesson:** AI-written documentation must be checked against the running code; a passing demo does not prove that the documents are true.

## 8. Schema import errors (from the original log) — **AI error**

- **Asked:** generate the full schema for the app.
- **AI produced (early iterations):** `photos` defined before `upload_batches`, which it references by foreign key, so the import failed in phpMyAdmin; a later draft contained a stray backtick inside an `ENUM` list, giving a `#1064` syntax error. A missing base schema had earlier produced `#1146 Table doesn't exist`.
- **How it was noticed:** importing in phpMyAdmin and reading the red error banner; the error's line number pointed at the stray character.
- **Fix:** referenced tables are created first (`users` → `password_reset_tokens` → `visitors` → `visitor_access` → `slideshow_settings` → `upload_batches` → `photos`), and the stray backtick was removed. The shipped `schema.sql` imports cleanly (TEST_PLAN ENV-04).
