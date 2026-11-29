# ARCHITECTURE.md

Everything here describes the code as it exists in the repository (schema in `database/schema.sql`, logic in `api/`, `includes/` and `assets/js/`).

---

## 1. Stack and why

| Concern | Choice | Reason |
|---|---|---|
| Runtime / server | PHP 8.1+ on Apache (XAMPP) | The brief targets a local XAMPP machine. PHP, Apache and MySQL arrive in one installer, so there is nothing else to deploy. |
| Database access | PDO with prepared statements (`ATTR_EMULATE_PREPARES = false`, exceptions on) | Safe from SQL injection, consistent error handling, no ORM overhead. |
| Database | MySQL / MariaDB, InnoDB, utf8mb4 | Foreign keys and transactions are needed for safe concurrent uploads; managed with phpMyAdmin. |
| Frontend | HTML, CSS custom properties, vanilla JS (`fetch`) | No build step and no CDN, so it works on an offline LAN. The assignment also limits the stack to HTML/CSS/JS/PHP/MySQL. |
| Auth | PHP sessions (cookie `VSS_SESSID`) + bcrypt via `PASSWORD_DEFAULT` | Simple and well understood for a single-server app. No JWT needed. |
| Live updates | Short polling every 4 s | Works with plain Apache. WebSockets or SSE would need a long-running process and break the "XAMPP only" setup. |
| File storage | Local `uploads/` folder served by Apache | One machine, no cloud. Rows in `photos` hold the relative path. |
| Config | `.env` read by `config/env.php` | No credentials in source code. |

---

## 2. Component map

```mermaid
flowchart LR
  subgraph Browser
    H[index.php<br/>Home + auth modal]
    U[upload.php<br/>form + app.js]
    S[slideshow.php<br/>slideshow.js]
    A[admin.php<br/>admin.js]
  end
  subgraph "Apache + PHP"
    AA[api/auth.php]
    AU[api/upload.php]
    AF[api/slideshow_feed.php]
    AC[api/check_name.php]
    AS[api/status.php]
    AD[api/admin.php]
    INC[includes: auth.php · visitor.php · helpers.php]
    CFG[config: env.php · database.php]
  end
  DB[(MySQL / MariaDB<br/>7 tables)]
  FS[[uploads/ folder]]

  H -->|AJAX| AA
  H --> AS
  U -->|AJAX multipart| AU
  U -->|debounced GET| AC
  S -->|poll every 4 s| AF
  A -->|AJAX| AD
  AA & AU & AF & AC & AS & AD --> INC --> CFG --> DB
  AU -->|move_uploaded_file| FS
  S -->|img src| FS
```

Every endpoint returns JSON through `jsonResponse()` (no-store cache headers). Pages are server-rendered PHP that also embed initial values so they work before JavaScript runs.

---

## 3. Data model

### 3.1 ER diagram (matches `schema.sql`)

```mermaid
erDiagram
  users {
    int id PK
    varchar username UK
    varchar email UK
    varchar password_hash
    enum role "admin | user"
    enum status "active | inactive"
    datetime last_login_at
    datetime created_at
    datetime updated_at
  }
  password_reset_tokens {
    int id PK
    int user_id FK
    char64 token_hash UK
    datetime expires_at
    datetime used_at
    datetime created_at
  }
  visitors {
    int id PK
    char64 visitor_token_hash UK
    varchar display_name UK "name + id, e.g. Maya203"
    enum status "active | inactive"
    datetime first_seen_at
    datetime last_seen_at
  }
  visitor_access {
    int id PK
    int visitor_id FK,UK
    tinyint upload_enabled
    tinyint slideshow_enabled
    datetime updated_at
  }
  upload_batches {
    char36 id PK "UUIDv4"
    int visitor_id FK "nullable"
    int user_id FK "nullable"
    varchar display_name
    smallint photo_count
    tinyint public_consent
    datetime consented_at
    datetime created_at
  }
  photos {
    int id PK
    int user_id FK "nullable"
    int visitor_id FK "nullable"
    char36 upload_batch_id FK
    varchar uploader_name
    varchar title
    varchar caption
    varchar original_filename
    varchar stored_filename UK
    varchar file_path
    varchar mime_type
    int file_size_bytes
    tinyint public_consent
    datetime consented_at
    enum status "active | inactive"
    datetime created_at
  }
  slideshow_settings {
    tinyint id PK "always 1"
    varchar slideshow_title
    tinyint slideshow_enabled
    smallint slideshow_seconds
    enum transition_style "fade | slide | zoom"
    tinyint allow_guest_uploads
    tinyint min_photos_per_upload
    tinyint max_photos_per_upload
    decimal min_file_size_mb
    decimal max_file_size_mb
    varchar allowed_extensions
    smallint max_caption_length
  }

  users ||--o{ password_reset_tokens : "has (CASCADE)"
  visitors ||--|| visitor_access : "has (CASCADE)"
  visitors ||--o{ upload_batches : "makes (SET NULL)"
  users ||--o{ upload_batches : "makes (SET NULL)"
  upload_batches ||--o{ photos : "contains (CASCADE)"
  visitors ||--o{ photos : "owns (SET NULL)"
  users ||--o{ photos : "owns (SET NULL)"
```

`slideshow_settings` stands alone: it is one configuration row read by the upload endpoint, the feed and the admin panel.

### 3.2 Tables at a glance

| Table | Purpose | Key rules |
|---|---|---|
| `users` | Registered accounts | `role` admin/user, `status` active/inactive, UNIQUE username and email |
| `password_reset_tokens` | Password reset | Only the SHA-256 of the token is stored; `used_at` marks use; `expires_at` = now + 30 min |
| `visitors` | Cookie-identified guests | UNIQUE `visitor_token_hash` (SHA-256 of cookie) and UNIQUE `display_name` (`Maya203`) |
| `visitor_access` | Per-visitor switches | `upload_enabled`, `slideshow_enabled`, one row per visitor |
| `upload_batches` | One row per upload request | UUID primary key generated before any file is stored; carries the consent proof |
| `photos` | One row per image | `status` active/inactive; UNIQUE `stored_filename`; `public_consent` + `consented_at`; denormalised `uploader_name` |
| `slideshow_settings` | Rules the admin edits | Single row, `id = 1` |

Foreign keys use `ON DELETE SET NULL` for owners, so deleting a user or visitor leaves the photo row without an owner. Such orphans are never shown on the slideshow.

### 3.3 Which photos a viewer receives

```mermaid
flowchart TD
  R[Feed or Home gallery request] --> A{Admin session?}
  A -- yes --> ALL["scope = all"]
  A -- no --> B{Signed-in user<br/>or visitor cookie?}
  B -- neither --> NONE["scope = none → 0 rows (1 = 0)"]
  B -- yes --> OWN["scope = own<br/>user_id = me OR visitor_id = my cookie's visitor"]
  ALL & OWN --> F["Always also required:<br/>photo.status = active<br/>public_consent = 1<br/>user active, or visitor active with slideshow_enabled = 1<br/>slideshow_settings.slideshow_enabled = 1<br/>file exists on disk"]
  F --> OUT[ORDER BY newest first, LIMIT 120]
```

---

## 4. Key flows

### 4.1 Upload (guest)

```mermaid
sequenceDiagram
  participant V as Visitor browser
  participant API as api/upload.php
  participant DB as MySQL
  participant FS as uploads/

  V->>V: validate name, consent, count, type, MB (client side)
  V->>API: POST multipart + CSRF token (+ visitor cookie if any)
  API->>API: post_max_size check, CSRF, guest-upload switch
  API->>DB: returning visitor? status = active and upload_enabled = 1
  API->>API: validate every file: size, extension, finfo MIME, getimagesize
  Note over API: any error → HTTP 422, nothing stored
  API->>FS: move each file as vss_date_random.ext
  API->>DB: BEGIN
  API->>DB: INSERT visitors (pending-xxx) → UPDATE name to Maya203 → INSERT visitor_access (new visitor only)
  API->>DB: INSERT upload_batches (UUID, consent, consented_at)
  API->>DB: INSERT photos × N (status = active)
  API->>DB: COMMIT (on error: ROLLBACK and delete moved files)
  API->>V: 201 JSON + Set-Cookie VSS_VISITOR_TOKEN + slideshow_url
  V->>V: show "Start / View Live Slideshow"
```

### 4.2 Live slideshow polling

```mermaid
flowchart TD
  A[slideshow.js starts] --> B[fetch api/slideshow_feed.php, no-store]
  B -->|HTTP error / offline| C[pill RETRYING<br/>keep playing cached slides<br/>retry 4 s → 6 → 9 → 12 s]
  C --> B
  B -->|ok| D{slideshow_enabled?}
  D -- no --> E[Overlay: Slideshow Paused]
  D -- yes --> F{photos?}
  F -- none --> G[Overlay: no photos yet]
  F -- some --> H[diff by photo id]
  H --> I[new photo → show it now + notice pill]
  H --> J[current photo removed → advance]
  H --> K[otherwise keep rotating every slideshow_seconds]
  E & G & I & J & K --> L[poll again in 4 s]
  L --> B
```

### 4.3 Login and session

```mermaid
flowchart TD
  A[Login form] --> B[POST api/auth.php action=login + CSRF]
  B --> C{user found and password_verify?}
  C -- no --> D[401 generic message]
  C -- yes --> E{status = active?}
  E -- no --> F[403 ACCOUNT_INACTIVE]
  E -- yes --> G[session_regenerate_id, store user id / role / username, new CSRF token]
  G --> H[Every later request: getCurrentUser reads DB]
  H --> I{still active?}
  I -- no --> J[session destroyed, treated as guest]
  I -- yes --> K[role: admin → admin pages; user → upload]
```

### 4.4 Access matrix

| Capability | Guest / visitor | `user` | `admin` |
|---|---|---|---|
| View Home, upload page, slideshow | yes | yes | yes |
| Upload photos | yes (if guest uploads on, visitor active, `upload_enabled = 1`) | yes (if active) | yes |
| See photos in slideshow | own only (by cookie) | own (+ same-browser visitor photos) | all |
| Register / login / reset | yes | n/a | n/a |
| `admin.php` and `api/admin.php` | no (401 / redirect) | no (403 / redirect) | yes |
| Deactivate own account | n/a | n/a | refused |

---

## 5. Concurrency and consistency

| Risk | Mechanism |
|---|---|
| Two uploads at once overwrite a file | Random 24-hex name plus timestamp, and UNIQUE `photos.stored_filename`. |
| Two batches share an id | UUIDv4 per request in `upload_batches.id`. |
| Two visitors with the same typed name | `<name><visitor id>` plus UNIQUE `display_name`. |
| Half-saved batch | Files moved first; database work in one transaction; rollback also deletes the moved files. |
| Same visitor, many parallel uploads | Cookie resolves to one `visitor_id`; `last_seen_at` update is idempotent. |
| Reset token reuse | `used_at` plus `FOR UPDATE` lock inside a transaction when redeeming. |
| Feed shows stale data | `Cache-Control: no-store` and `cache: 'no-store'` on `fetch`. |

---

## 6. Front-end design notes

- One stylesheet, `assets/css/main.css`, with CSS custom properties; Home, auth modal, upload card, admin and slideshow share the same tokens.
- Slideshow viewport: `.slideshow-shell` is `100vw × 100dvh` with `overflow: hidden` on `html`, `body` and the shell. Each slide is an absolutely positioned flex box; the photo uses `object-fit: contain` over a blurred copy of itself so there is no stretching and no empty bars. Verified at 1920×1080, 1366×768, 390×844, 844×390 and 1080×1920: document size never exceeds the viewport.
- Transitions are CSS opacity/transform (650 ms) driven by an `is-active` class.
- Accessibility: live regions for upload/slideshow messages, visible focus states, labelled buttons.

---

## 7. Known limitations

1. Identity is a cookie: other browsers, devices, private windows or cleared cookies start a new visitor.
2. Two simultaneous *first* uploads from one browser (before the cookie exists) become two visitors.
3. Visitors cannot delete their own photos; an admin can only deactivate.
4. A shared TV shows everything only when an admin is signed in on it.
5. No email delivery; reset links come from the response (local mode) or the local log.
6. Admin lists are capped (100 users, 100 visitors, 120 photos) without pagination.
7. The repository currently lacks `.htaccess` and `.gitignore`; see `AUDIT_REPORT.md`.
