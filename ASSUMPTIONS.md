# ASSUMPTIONS.md

Every gap in the requirements that was filled with an assumption, the option chosen, and why. Everything below was checked against the actual code (`database/schema.sql`, `api/*.php`, `includes/*.php`, `assets/js/*.js`). Where an assumption has a known downside, it is stated.

Source requirements: *Assignment 1: Visitor Photo Slideshow* (ask for name and photos, play photos in a slideshow for a specific duration on a TV or computer display, replay previous photos for returning visitors) plus the project prompts in [`PROMPTS.md`](PROMPTS.md).

---

## A. Interpreting the requirements

| # | Gap / ambiguity | Decision | Why |
|---|---|---|---|
| 1 | "Smart TV or computer display" | Any device with a modern browser opens `slideshow.php` and goes fullscreen with the **F** key or the Fullscreen button. No native TV app. | A smart TV browser, a laptop on an HDMI projector and a PC monitor all work with plain web tech. Keeps the stack to HTML/CSS/JS/PHP/MySQL. |
| 2 | "For a specific duration" | `slideshow_settings.slideshow_seconds`, default **8**, admin-editable from **3 to 120** s. | One value the admin controls live. Below 3 s a photo is hard to see; the feed and the admin form both clamp to the same range. |
| 3 | "Each visitor is asked for their name and photos" | One upload form: a name field plus a multi-photo picker. The name is required (at least 2 characters, at least one letter). | Matches the requirement with the least friction. |
| 4 | "As soon as an upload completes, the photo plays" | No approval queue: valid uploads are inserted with `status = 'active'`. The player polls the feed every **4 s** (measured: a second tab showed a new photo 3.9 s after upload, no reload). On a new photo the player jumps to it. | Real-time push (WebSockets/SSE) needs extra servers; short polling is simple and reliable on XAMPP. |
| 5 | Photos per upload | Default min **1**, max **6**. Admin range: min 1–20, max up to 30. | Keeps one batch small enough for the PHP `post_max_size`. |
| 6 | Single venue | One row in `slideshow_settings` (`id = 1`); every query uses `WHERE id = 1`. | The brief describes one display. No multi-tenant need. |
| 7 | Slide order and size of the queue | Newest first (`ORDER BY created_at DESC, id DESC`), at most **120** photos per feed, looping. Slides whose file is missing on disk are skipped. | Bounded payload; the newest upload is always near the front. |
| 8 | Slide text | Each slide shows an optional title, an optional caption and "Shared by `<name>`". If no title is typed it is derived from the file name (`beach_day-1.jpg` becomes "Beach Day 1"). | Gives a readable slide without forcing extra fields. |
| 9 | Transition | `fade` (default), `slide` or `zoom`, stored in `slideshow_settings.transition_style`. | Lets the admin change the look without a code change. |

## B. Returning visitors and unique names

| # | Gap / ambiguity | Decision | Why |
|---|---|---|---|
| 10 | How a returning visitor is identified | Cookie `VSS_VISITOR_TOKEN` = 32 random bytes as 64 hex chars. The database stores only `SHA-256(token)` in `visitors.visitor_token_hash` (UNIQUE). | Guests have no login, so a cookie is the only identity. A database leak does not reveal usable tokens. |
| 11 | Cookie lifetime and flags | **180 days**, `HttpOnly`, `SameSite=Lax`, `Secure` only when the request is HTTPS, path `/`. The cookie is re-issued after every successful upload, so the 180 days roll forward. | Long enough for repeat visits; `Secure` cannot be forced on plain `http://localhost`. |
| 12 | Clearing cookies, private window, another browser or device | Counts as a **new visitor** with an empty slideshow. | There is no other identifier (no email/phone is asked). Documented as a limitation. |
| 13 | Name uniqueness | Stored as `<typed name><visitor id>` (e.g. `Maya203`). `visitors.display_name` has a UNIQUE index. `photos.uploader_name` and `upload_batches.display_name` copy the same value. | The id is unique, so the combined name is unique with no retry loop. |
| 14 | Collision such as `Maya1` + id 23 vs `Maya` + id 123 | Trailing digits and spaces are stripped from the typed name before the id is appended, so the trailing number is always exactly the visitor id. Allowed characters: letters, marks, digits, space, `.` `_` `'` `-`. Base name is cut to 70 characters (VARCHAR(80) leaves room for the id). | Without stripping, two different visitors could get the same string. |
| 15 | The id is only known after INSERT | The visitor row is inserted with a placeholder `pending-<random hex>` and renamed to `<name><id>` in the same upload transaction. If a legacy row already uses that exact text (error 1062), the name falls back to `<name>-<id>`. | Keeps the UNIQUE index satisfied without reserving ids. |
| 16 | Auto-suggest while typing | `api/check_name.php` (GET, read-only, no CSRF needed) previews `<name><MAX(id)+1>` and checks it against the database. The preview can differ from the final number if someone else registers first. The browser debounces requests (measured: typing 8 characters quickly sent 1 request). | Instant feedback without reserving numbers. |
| 17 | Returning visitor types another name | Ignored. The field is read-only and the server replaces the posted `display_name` with the stored one. | Photos, name and visitor id must stay linked. |
| 18 | Visitors created before unique names existed | `database/migration_unique_visitor_names.sql` renames them once. Any not migrated are upgraded automatically the next time they upload. | Works with or without running the migration. |
| 19 | `visitor_access` row | Created together with the visitor (`upload_enabled = 1`, `slideshow_enabled = 1`). A missing row is treated as "enabled" (`COALESCE(..., 1)`) and the admin toggle re-creates it (`ON DUPLICATE KEY UPDATE`). | Avoids NULL edge cases and silent drops. |
| 20 | Signed-in members | Keep their account username (no number appended). Their uploads are linked to `user_id`, not to a visitor row. | Usernames are already unique. |

## C. Privacy and consent

| # | Gap / ambiguity | Decision | Why |
|---|---|---|---|
| 21 | Consent | A checkbox, **required on the client and re-checked on the server** (`public_consent` accepts `1/true/on/yes`). The server demands consent on every request, and the form clears the checkbox when the visitor clicks "Upload More Photos", so each batch needs its own consent. The text says the photos are appropriate to share and will be shown immediately on the public live slideshow with the visitor's display name. | Photos of people are displayed publicly; consent must be explicit, informed and per upload. |
| 22 | Evidence of consent | `photos.public_consent = 1` and `photos.consented_at` (server time) for each photo, and the same pair on `upload_batches`. `consented_at` is the server clock at insert. | Records *when* consent was given, not only that it was. |
| 23 | Who can see a photo on the slideshow | Only its uploader and admins. A visitor's slideshow contains photos with their `visitor_id` (all visits); a member's contains their `user_id` photos plus photos uploaded earlier from the same browser as a visitor; admins see all; a browser with no cookie sees nothing. The feed and the Home gallery both apply this scope on the server. | Project prompt 1 demands strict per-visitor isolation. A missing scope defaults to "none" (`1 = 0`), so a forgotten call site cannot leak photos. |
| 24 | "Public display" vs isolation | "Public" is interpreted as *shown on the slideshow screen*; each viewer's screen is filtered by the rule above. | Resolves the tension between the assignment wording and prompt 1. |
| 25 | Event wall on a shared TV | For a screen that should show **everyone's** photos, sign in as an admin in the TV's browser. A guest browser on the TV would show nothing. | Direct consequence of #23. Stated explicitly so it is not a surprise at the demo. |
| 26 | Taking a photo down | Admin sets `photos.status = 'inactive'` (or the user/visitor to `inactive`). Nothing is deleted; files stay in `uploads/`. Visitors cannot delete their own photos in this version. | A reversible switch is what the brief asks for. Self-service deletion is out of scope (limitation). |
| 27 | Retention | Photos stay until an admin removes them by hand from the database/disk. No automatic expiry. | No retention period was specified. |

## D. File validation and concurrency

| # | Gap / ambiguity | Decision | Why |
|---|---|---|---|
| 28 | Allowed formats | `jpg, jpeg, png, webp` (editable subset of these four). Checked three ways: extension against the setting, server-side MIME sniffing with `finfo`, and `getimagesize()` must return a real image. | Extension alone is spoofable; MIME alone can lie; a PHP file renamed `.jpg` is rejected. |
| 29 | Size limits | `min_file_size_mb` default **0.01**, `max_file_size_mb` default **3.00**, where 1 MB = 1,048,576 bytes; admin range 0.01–25 MB. Same numbers are enforced in the browser (preview tile + submit block) and on the server. | The database is the single source of truth, so the admin changes the limit with no `php.ini` edit. PHP's own limits still apply on top (XAMPP default 40M). |
| 30 | Whole batch too big for PHP | If `CONTENT_LENGTH > 0` and both `$_POST` and `$_FILES` are empty, the endpoint answers HTTP 413 `POST_TOO_LARGE`. | PHP silently drops the body when `post_max_size` is exceeded. |
| 31 | All-or-nothing batches | If any file in a batch is invalid, nothing is stored and no visitor is created. | Predictable for the user; avoids half-published batches. |
| 32 | Stored file name | `vss_<YYYYMMDD>_<HHMMSS>_<24 random hex>.<jpg\|jpeg\|png\|webp>`. `photos.stored_filename` is UNIQUE. The original name is kept only in `photos.original_filename`. | Random names make overwrites and path traversal impossible, even for simultaneous uploads. |
| 33 | Simultaneous uploads | Each request gets its own UUIDv4 `upload_batch_id` (`upload_batches.id`, CHAR(36)). Files are moved first, then rows are inserted in one transaction; on any error the transaction rolls back and the moved files are deleted. | No shared counter or lock is needed. Tested with 10 parallel uploads: 10 batches, 10 unique names, 0 duplicate filenames. |
| 34 | Same new browser uploading twice at the same instant | The visitor cookie is only issued after the first response, so two truly simultaneous *first* uploads from one browser create two visitor identities. | Cookie issued after commit (so a failed upload never leaves a cookie behind). Rare and harmless; listed in the limitations. |
| 35 | Guest uploads switch | `slideshow_settings.allow_guest_uploads` (default on). When off, guests get `AUTH_REQUIRED` and must sign in. | Gives the admin a quick "members only" mode. |

## E. Authentication, roles and admin

| # | Gap / ambiguity | Decision | Why |
|---|---|---|---|
| 36 | Roles | Visitor/guest (no session), `user`, `admin` (`users.role`). Admin pages and every admin API call require an active admin session (HTTP 401 for guests, 403 for users; the page redirects). | Matches the three roles in the brief. |
| 37 | First admin | Registered accounts are always `user`. Promote the first admin with `UPDATE users SET role = 'admin' …` in phpMyAdmin. | No seeding script, no default password to leak. |
| 38 | Login identifier | Username **or** email plus password. Wrong user and wrong password give the same message. The inactive check runs after the password check. | No account enumeration. |
| 39 | Blocking inactive users | Blocked at login (HTTP 403 `ACCOUNT_INACTIVE`), at password reset, and on every later request: `getCurrentUser()` ends the session if the user is inactive or deleted. Their photos disappear from every feed. | An admin switch must take effect immediately. |
| 40 | Admin deactivating themselves | Refused (HTTP 400). | Prevents locking the last admin out. |
| 41 | Password rules | At least 8 characters; hashed with `PASSWORD_DEFAULT`. | Reasonable minimum without composition rules. |
| 42 | Password reset | Random 32-byte token, only its SHA-256 is stored; valid **30 minutes**; single use (`used_at` set, row kept); older unused tokens are invalidated when a new one is requested. The same generic message is returned whether or not the email exists. | Standard safe flow. |
| 43 | No email server | There is no SMTP on XAMPP. With `APP_ENV=local` the reset link is returned in the JSON response (and shown in the UI); the link is also appended to `storage/logs/password_resets.log`. | The only way to demo reset locally. The log file is a security gap, see `AUDIT_REPORT.md` B-02/B-04. |
| 44 | CSRF | Session token required on every POST in `api/auth.php`, `api/upload.php` and `api/admin.php`. `check_name.php`, the feed and `status.php` are read-only and need none. | Protects every state change. |
| 45 | Admin list sizes | Users and visitors are limited to 100 rows, photos to 120, newest first, no pagination. | Enough for one venue; keeps the page light. |
| 46 | Photo state vocabulary | `photos.status` is `active` / `inactive` (not approved/rejected). Some internal names still say "approved" (`approved_count`, "Approved Visitor Showcase"); they mean *active*. | Matches the schema; renaming is cosmetic (`AUDIT_REPORT.md` B-08). |

## F. Platform

| # | Gap / ambiguity | Decision | Why |
|---|---|---|---|
| 47 | Environment | XAMPP on one machine, PHP 8.1+, MySQL/MariaDB, plain `.php` URLs, no `mod_rewrite`. | Zero-config for the brief. |
| 48 | Secrets | Connection settings live only in `.env` (loaded by `config/env.php`); `.env.example` has placeholders. Eight keys are read: `APP_ENV`, `APP_URL`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_CHARSET`. | No hardcoded credentials. |
| 49 | Database name | The assignment prompts say `visitor_slideshow_db`; the shipped `schema.sql` creates `slideshow`. Documented as a bug; until fixed, `DB_NAME` must match what the schema created. | See `AUDIT_REPORT.md` B-01. |
| 50 | Browser support | Current Chrome, Edge, Firefox and Safari. Fullscreen needs a user gesture. | Uses `fetch`, CSS custom properties, `100dvh`, Fullscreen API. |

---

## Deviations from the written prompts

The prompts in the Word file named some files and tables that differ from what was built. These were conscious choices:

| Prompt said | Built instead | Reason |
|---|---|---|
| `visitor_token` + `visitor_photos` table, `fetch_slides.php` | `visitors.visitor_token_hash`, `photos.visitor_id`, `api/slideshow_feed.php` | The base schema already had `visitors` and `photos`; a second table would duplicate data. |
| Cookie `visitor_token` valid 30 days | `VSS_VISITOR_TOKEN`, 180 days | Longer memory for repeat events. |
| `suggest_visitor.php` listing existing matching names with ids (`LIKE ?`) | `api/check_name.php` previewing the next free `<name><id>`; returning visitors are recognised by cookie and locked to their name | Listing other visitors' names would expose them; identity comes from the cookie, not from picking a name. |
| Select a returning visitor from suggestions | Not offered | Same privacy reason. |
