# Visitor Photo Slideshow (PrismFrame)

A local-first web app for events, showrooms and waiting rooms. A visitor types a name, agrees to public display, picks photos, and the photos start playing in a full-screen slideshow on a TV, projector or computer connected to the same XAMPP server. When the same person comes back, their earlier photos play again.

**Deployed link:** none. The app runs locally on XAMPP (Apache + PHP + MySQL/MariaDB). Add a link here if you deploy it later.

> Documentation set: [`ASSUMPTIONS.md`](ASSUMPTIONS.md) · [`AI_LOG.md`](AI_LOG.md) · [`PROMPTS.md`](PROMPTS.md) · [`ARCHITECTURE.md`](ARCHITECTURE.md) · [`TEST_PLAN.md`](TEST_PLAN.md) · [`AUDIT_REPORT.md`](AUDIT_REPORT.md) · [`GIT_WORKFLOW.md`](GIT_WORKFLOW.md)

---

## 1. What the app does

| Area | Behaviour (as implemented) |
|---|---|
| **Visitor upload** | No login needed. The visitor enters a name, ticks the required public-display consent box and picks 1–6 photos (limits come from the database). Valid photos go live immediately; there is no approval queue. |
| **Unique visitor name** | The typed name gets the visitor id appended: `Maya` becomes `Maya203`. While typing, `api/check_name.php` previews the name and checks it against the database (debounced AJAX). The final number is fixed at upload time. |
| **Returning visitor** | A browser cookie `VSS_VISITOR_TOKEN` (64 hex chars, 180 days) identifies the visitor. Only its SHA-256 hash is stored in `visitors.visitor_token_hash`. A returning visitor keeps the same name and id, and `last_seen_at` is updated on each upload. |
| **Private slideshow** | A visitor sees only their own photos, including photos from earlier visits. Other visitors' photos are never sent to the browser. Admins see everything. A browser with no cookie sees an empty "No Photos of Yours Yet" screen. |
| **Live slideshow** | `slideshow.php` fills 100% of the viewport with no scrollbars. Images use `object-fit: contain` over a blurred backdrop, so nothing is stretched or awkwardly cropped. It polls `api/slideshow_feed.php` every 4 s without reloading, plays a newly uploaded photo promptly and drops deactivated photos on the next poll. |
| **Fullscreen** | A **Fullscreen** button and the **F** key. Also: `←` `→` for previous/next, `Space` for pause/play. The top bar hides itself after 3.5 s. |
| **Fallback states** | Empty queue, slideshow paused by an admin, and "Connection Interrupted" with automatic retry (4 s, growing to 12 s). During a short outage the slides already loaded keep playing. |
| **Accounts** | Register, Login, Logout and Password Reset from the Home page modal, using AJAX endpoints with CSRF protection. `inactive` users cannot log in, and an active session is ended on the next request once an admin deactivates the user. Roles: guest/visitor, `user`, `admin`. |
| **Admin panel** | Admin-only page and API. Toggle `users.status`, `photos.status`, `visitors.status`, `visitor_access.upload_enabled` and `visitor_access.slideshow_enabled`. Edit slideshow settings: title, on/off, seconds per slide, transition, guest uploads on/off, min/max photos, min/max MB (default max 3 MB), allowed extensions and caption length. |
| **Home page** | Hero with live preview, the active rules and status, and direct buttons to upload, launch the slideshow and (admins only) open the admin panel. |

---

## 2. Tech stack

| Layer | Choice |
|---|---|
| Server | Apache 2.4 from XAMPP |
| Backend | PHP 8.1+ (PDO, prepared statements, sessions). No framework, no Composer. |
| Database | MySQL / MariaDB through phpMyAdmin (tested on MariaDB 10.11) |
| Frontend | HTML5, CSS3 (custom properties, responsive), vanilla JavaScript with `fetch` (AJAX). No npm, no CDN, so it also works offline on a LAN. |
| Required PHP extensions | `pdo_mysql`, `fileinfo`, `mbstring` (all on by default in XAMPP) |

---

## 3. Setup on XAMPP + phpMyAdmin

### Step 1: Put the project in `htdocs`
Copy the `Anti` folder to `C:\xampp\htdocs\Anti\` (Windows) or `/opt/lampp/htdocs/Anti/` (Linux).

### Step 2: Start services
Open the XAMPP Control Panel and start **Apache** and **MySQL**.

### Step 3: Import the database
1. Open <http://localhost/phpmyadmin>.
2. Go to the **Import** tab at server level (do **not** select a database first).
3. Choose `database/schema.sql` and click **Go**.

`schema.sql` runs `CREATE DATABASE IF NOT EXISTS slideshow …` and `USE slideshow`, creates the 7 tables and inserts the default settings row (`id = 1`).

> **Database name.** The shipped `schema.sql` creates a database called **`slideshow`**, while the assignment prompts and `.env.example` say `visitor_slideshow_db`. Until that is fixed (3-line fix in [`AUDIT_REPORT.md` → B-01](AUDIT_REPORT.md)), use `DB_NAME=slideshow` in `.env`. After applying the fix, use `DB_NAME=visitor_slideshow_db`.

Already have an older database with visitors? Back it up, then run `database/migration_unique_visitor_names.sql` once in the SQL tab. It needs MariaDB 10.0.5+ or MySQL 8+ because it uses `REGEXP_REPLACE`. A fresh import does not need it.

### Step 4: Create `.env`
Copy `.env.example` to `.env` and fill in your local values. Placeholders only in the example; never commit `.env`.

```ini
APP_ENV=local
APP_URL=http://localhost/Anti

DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=slideshow
DB_USER=root
DB_PASS=
DB_CHARSET=utf8mb4
```

These eight keys are the only ones the code reads. `DB_PASS` must be present (it may be empty for a default XAMPP root user), otherwise the app shows "Database environment variables … are not configured".

| Key | Meaning |
|---|---|
| `APP_ENV` | `local` shows detailed errors and returns the password-reset link in the JSON response, because XAMPP has no mail server. Any other value hides details. |
| `APP_URL` | Base URL used to build the password-reset link. |
| `DB_*` | PDO connection settings. No credentials are hardcoded in PHP. |

### Step 5: Check the `uploads/` folder
Photos are written to `Anti/uploads/`. The folder must exist and be writable by Apache. On a default XAMPP install this works as it is. The app tries to create it if missing.

### Step 6: Open the app

| Page | URL | Who |
|---|---|---|
| Home | `http://localhost/Anti/` | everyone |
| Upload | `http://localhost/Anti/upload.php` | visitors and users (guest uploads can be switched off by an admin) |
| Slideshow | `http://localhost/Anti/slideshow.php` | everyone (shows only the viewer's own photos; admin sees all) |
| Admin | `http://localhost/Anti/admin.php` | `admin` only |

To show the slideshow on a TV or projector, open `http://<server-LAN-IP>/Anti/slideshow.php` in the TV's browser and press **F**. Visitors upload from their phones on the same Wi-Fi. Note that every viewer only sees their own photos, so a shared "event wall" needs an admin session on the display (see ASSUMPTIONS #25).

### Step 7: Create the first admin
Register a normal account from the Home page, then run in phpMyAdmin (SQL tab):

```sql
UPDATE users SET role = 'admin' WHERE email = 'you@example.com';
```

---

## 4. Quick demo script (about 2 minutes)

1. Open Home → show the status/rules card and the hero preview.
2. Go to **Upload** → type `Maya`, notice the live preview `Maya<number>`, try submitting without consent (blocked), then tick consent and upload 2 photos.
3. Click **Start / View Live Slideshow** → photos play full screen; press **F**.
4. In a second tab upload one more photo → it appears within about 4 s without reloading.
5. Close the browser (keep cookies), reopen `upload.php` → "Welcome Back", name locked; the slideshow still plays the earlier photos.
6. Open a private window → slideshow shows "No Photos of Yours Yet" (privacy).
7. Log in as admin → toggle a photo to `inactive` → it vanishes from the slideshow on the next poll.

---

## 5. Project structure

```
Anti/
├── index.php            Home hub + auth modal
├── upload.php           Upload form (name, consent, multi-photo picker)
├── slideshow.php        Full-screen player shell
├── admin.php            Admin console (users, visitors, photos, settings)
├── api/
│   ├── auth.php             me · register · login · logout · request_reset · confirm_reset
│   ├── upload.php           Multi-photo upload endpoint
│   ├── slideshow_feed.php   Live feed (settings + scoped active photos)
│   ├── check_name.php       Unique-name preview / lock
│   ├── status.php           Public status + counts for the Home page
│   └── admin.php            overview · toggle_user_status · toggle_photo_status ·
│                            update_visitor_access · update_settings
├── config/              env.php (.env loader), database.php (PDO factory)
├── includes/            auth.php, helpers.php, visitor.php, partials/{header,auth-modal}.php
├── assets/              css/main.css, js/{app,slideshow,admin}.js
├── database/            schema.sql, migration_unique_visitor_names.sql
├── uploads/             Runtime photo storage
└── *.md                 Documentation
```

---

## 6. Security summary

- **Passwords:** `password_hash()` with `PASSWORD_DEFAULT` (bcrypt) and `password_verify()`; hashes are upgraded automatically if the default changes.
- **Sessions:** cookie `VSS_SESSID`, `HttpOnly`, `SameSite=Lax`, strict mode, id regenerated at login; role and status are re-read from the database on every request.
- **CSRF:** every state-changing request needs the session token in the `X-CSRF-Token` header or `csrf_token` field.
- **SQL:** PDO prepared statements everywhere (`ATTR_EMULATE_PREPARES = false`).
- **Output:** HTML-escaped with `e()`; slides are built with `textContent` in JavaScript.
- **Uploads:** extension allow-list, server-side MIME sniffing (`finfo`), `getimagesize()` check, size limits from the database, random stored filenames. The original filename is never used on disk.
- **Reset tokens:** random 32 bytes, stored as SHA-256 hash, single use (`used_at`), valid for 30 minutes.
- **Privacy:** photo queries are scoped on the server by the viewer's visitor id / user id.

**Open security items** (details and exact fixes in [`AUDIT_REPORT.md`](AUDIT_REPORT.md)): the project ships without `.htaccess` and `.gitignore`, so `.env` and `storage/logs/` are web-reachable and `uploads/` would be committed. Fix these before publishing the repository.

---

## 7. Troubleshooting

| Symptom | Cause / fix |
|---|---|
| `#1146 Table … doesn't exist` | The schema was not imported, or the import ran into another database. Import `schema.sql` at **server level** and check `DB_NAME`. |
| Home shows "Setup Required" | Wrong `.env` values or schema not imported. Home still renders (HTTP 200). |
| `File exceeds server upload size limit` for a file under 3 MB | PHP's own limit is lower than the app's. Raise `upload_max_filesize` and `post_max_size` in `php.ini` (XAMPP default is 40M/40M) and restart Apache. |
| `Total upload batch exceeds PHP post_max_size` | Select fewer or smaller photos or raise `post_max_size`. |
| Reset email never arrives | By design there is no SMTP. With `APP_ENV=local` the link is shown in the response; it is also appended to `storage/logs/password_resets.log`. |
| Slideshow shows "No Photos of Yours Yet" | This browser has no visitor cookie or no active photos. Upload from this browser, or sign in as admin. |
| Fullscreen does nothing | Browsers allow fullscreen only after a user gesture. Click the button once, or press **F** after clicking the page. |
