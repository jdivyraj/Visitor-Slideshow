# TEST_PLAN.md: Manual test plan with results

Covers every core flow and the main edge cases of the Visitor Photo Slideshow. Each case lists the steps, the expected result and the **actual result observed in a real run**.

## 1. How the results were produced

| Item | Value |
|---|---|
| Date of run | 2026-11-28 |
| Code under test | The delivered project, unchanged (database created from the shipped `schema.sql`, i.e. DB `slideshow`) |
| Server | PHP 8.3.6 built-in web server (`php -S`), `upload_max_filesize = 40M`, `post_max_size = 40M` (same as XAMPP defaults) |
| Database | MariaDB 10.11.14 (the engine XAMPP ships) |
| Method | The HTTP flows (auth, upload, feed, admin, concurrency, security) were driven by a script that sends the same requests the browser sends, with real cookies and CSRF tokens. The browser flows (client-side validation, auto-suggest, slideshow, fullscreen, offline retry, responsive layout) were driven in headless Chromium. State changes that an admin would do in phpMyAdmin were done with SQL. |
| Result legend | ✅ passed as expected · ❌ failed (a real defect, see `AUDIT_REPORT.md`) · ⏳ not run in this environment |

**Not covered by this run:** real XAMPP/Apache on Windows (so the effect of `.htaccess` and `php.ini` was not observed), the admin panel's visual UI in a browser (its AJAX API was tested), a physical TV/projector, the migration script, and email delivery (none exists). Please repeat the ⏳ rows on your XAMPP machine before the demo and write your own result in the last column.

Summary: **105 cases: 99 passed, 3 failed, 3 not run** (NAM-06, NAM-08, ADM-11). The 3 failures are real defects in the delivered files: ENV-05 (database name differs from the assignment), SEC-06 (`.env` readable over HTTP) and SEC-07 (reset-link log readable over HTTP). Details and exact fixes are in `AUDIT_REPORT.md`.

---

## 2. Environment and database

| ID | Test case | Steps | Expected | Actual | Result |
|---|---|---|---|---|---|
| ENV-01 | Home loads cleanly | Open `/` | HTTP 200, no PHP warnings/notices in the HTML | HTTP 200, no warnings or notices | ✅ |
| ENV-02 | Wrong DB password | Set a wrong `DB_PASS`, open `/` | Page still renders, no fatal error | HTTP 200, no PHP warnings/fatals | ✅ |
| ENV-03 | Schema missing | Point `DB_NAME` at an empty database | Setup notice, no 500 | HTTP 200 on `/`, `upload.php` and `slideshow.php`; notice mentions `schema.sql` | ✅ |
| ENV-04 | Schema imports | Import `schema.sql` | 7 tables, default settings row | Imported without errors; settings row has seconds = 8, max photos = 6, max MB = 3.00, extensions `jpg,jpeg,png,webp` | ✅ |
| ENV-05 | Database name | Import `schema.sql`, list databases | `visitor_slideshow_db` (name used in the assignment) | Database created is **`slideshow`** | ❌ → `AUDIT_REPORT.md` B-01 |

## 3. Home page

| ID | Test case | Steps | Expected | Actual | Result |
|---|---|---|---|---|---|
| HOME-01 | Live status shown | Open `/` with the slideshow enabled | "Live" status visible | Status text present | ✅ |
| HOME-04 | Admin link hidden from guests | Open `/` without a session | No `admin.php` link in the HTML | No admin link | ✅ |
| HOME-05 | Admin link for admin | Log in as admin, open `/` | Admin link visible | Link present; `admin.php` returns HTTP 200 | ✅ |
| HOME-06 | Primary buttons | Look at the hub cards | Links to `upload.php` and `slideshow.php` | Both present | ✅ |
| HOME-07 | Responsive layout | Desktop 1440 px, tablet 820 px, phone 390 px | No horizontal scrolling | None at any width | ✅ |
| HOME-08 | Auth modal | Click "Sign in" | Modal opens on the Home page | Modal opens | ✅ |
| JS-01 | Console errors | Run the full browser session | No JavaScript errors | None | ✅ |

## 4. Authentication

| ID | Test case | Steps | Expected | Actual | Result |
|---|---|---|---|---|---|
| REG-01 | Register | Valid username, email, 8+ char password | Account created, signed in, role `user` | HTTP 201, `ok: true` | ✅ |
| REG-02 | Duplicate email (different case) | Register `ALICE@example.com` after `alice@example.com` | Rejected | HTTP 409, "An account with that email already exists." | ✅ |
| REG-03 | Weak password | 5-character password | Validation error | HTTP 422, "at least 8 characters" | ✅ |
| REG-04 | Missing CSRF | POST without the token | Rejected | HTTP 403 `INVALID_CSRF` | ✅ |
| LOG-01 | Login | Valid email + password | Session, role returned | HTTP 200, `role = user` | ✅ |
| LOG-02 | Wrong password | Wrong password | Generic error | HTTP 401 "Invalid username/email or password." | ✅ |
| LOG-03 | Inactive user blocked | Set `users.status = 'inactive'`, log in | Blocked | HTTP 403 `ACCOUNT_INACTIVE` | ✅ |
| LOG-04 | Unknown user | Unknown email | Same message as wrong password (no enumeration) | HTTP 401, identical text | ✅ |
| LOG-05 | Deactivated while signed in | Deactivate a signed-in user, call `auth.php?action=me` | Session ends | `authenticated = false` on the next request | ✅ |
| LOG-06 | Logout | Log out, call `me` | Signed out | `ok = true`, `authenticated = false` | ✅ |
| RST-01 | Reset request | Valid email | Generic message, token row, dev link (local mode) | Message returned, 1 row in `password_reset_tokens`, dev token present | ✅ |
| RST-02 | Unknown email | Email not registered | Same generic message, no token | HTTP 200, no token | ✅ |
| RST-03 | Redeem token | Use the token with a new password | Password changed, token consumed | `ok: true`; the row is kept with `used_at` set (not deleted) | ✅ |
| RST-04 | Expired token | Set `expires_at` in the past, redeem | Rejected | HTTP 400 `TOKEN_INVALID` | ✅ |
| RST-05 | Reuse | Redeem the same token twice | Second use rejected | HTTP 400 `TOKEN_INVALID` | ✅ |
| RST-06 | New password works | Log in with the new password | Success | `ok: true` | ✅ |

## 5. Upload: validation, consent, limits

| ID | Test case | Steps | Expected | Actual | Result |
|---|---|---|---|---|---|
| UPL-01 | Single upload | Name `Maya`, consent, 1 JPEG | 201, photo `active`, slideshow link | HTTP 201, stored as `Maya1`, `slideshow_url` returned | ✅ |
| UPL-02 | Multi-photo | 3 photos | One batch id, 3 rows | One UUID batch, 3 photos | ✅ |
| UPL-03 | Consent required (server) | Post without `public_consent` | Rejected | HTTP 422 `public_consent` error | ✅ |
| UPL-04 | Name required (server) | Empty name | Rejected | HTTP 422 `display_name` error | ✅ |
| UPL-05 | Wrong format | `.gif` larger than 10 KB | Rejected | HTTP 422 "unsupported extension (.gif). Allowed: jpg, jpeg, png, webp." | ✅ |
| UPL-06 | Too large | 3.15 MB PNG vs 3 MB max | Rejected | HTTP 422 "exceeds the 3.00 MB maximum file size." | ✅ |
| UPL-07 | Too many files | 7 files, max 6 | Rejected | HTTP 422 "at most 6 photos per batch" | ✅ |
| UPL-08 | Whole batch over `post_max_size` | Two 5.5 MB files with `post_max_size` lowered | Clear message, not a blank 500 | HTTP 413 `POST_TOO_LARGE` | ✅ |
| UPL-09 | Inactive visitor | `visitors.status = 'inactive'` | Blocked | HTTP 403 `VISITOR_INACTIVE` | ✅ |
| UPL-10 | Uploads disabled for visitor | `visitor_access.upload_enabled = 0` | Blocked | HTTP 403 `VISITOR_UPLOAD_DISABLED` | ✅ |
| UPL-11 | Member upload | Signed-in user uploads | Linked to the user | `is_member = true`, uploader name = username | ✅ |
| UPL-12 | Minimum count | Admin sets min = 2, upload 1 file | Rejected | "Please select at least 2 photos" | ✅ |
| UPL-13 | Guest uploads off | Admin switches guest uploads off | Guest blocked | HTTP 403 `AUTH_REQUIRED` | ✅ |
| UPL-14 | Below minimum size | 633-byte JPEG | Rejected | HTTP 422 "smaller than the minimum 0.01 MB" | ✅ |
| UPL-15 | Nothing saved on failure | Count rows before/after rejected uploads | No photo rows, no visitor row | 34 → 34 rows; no `Limit*` visitor | ✅ |
| UPL-16 | Just under the limit | 2.87 MB PNG | Accepted | HTTP 201 | ✅ |
| UPL-17 | Client blocks missing consent/name | Submit empty form in the browser | Inline errors, no request | Both messages shown | ✅ |
| UPL-18 | Client size check | Pick a 3.15 MB file | Tile shows error | "Exceeds 3.00 MB limit (3.15 MB)." | ✅ |
| UPL-19 | Client format check | Pick a `.gif` | Tile shows error | "Unsupported format (.gif). Allowed: JPG, JPEG, PNG, WEBP." | ✅ |
| UPL-20 | Success state | Upload 3 photos in the browser | Success panel with slideshow link | Panel shown, link `slideshow.php?batch=<uuid>` | ✅ |
| UPL-21 | Submit blocked with invalid files | Submit with an invalid tile still selected | Blocked, remove-button available | "Please fix the highlighted fields before uploading." | ✅ |
| UPL-22 | Error order | Tiny (< 10 KB) `.gif` | "Unsupported format" | Says "smaller than the minimum 0.01 MB" (size is checked before the extension) | ✅ (cosmetic, B-06) |

## 6. Returning visitors and unique names

| ID | Test case | Steps | Expected | Actual | Result |
|---|---|---|---|---|---|
| VIS-01 | Cookie issued | First upload | `VSS_VISITOR_TOKEN` set, hash stored | 64-char cookie; DB holds a 64-char SHA-256 hash only | ✅ |
| VIS-02 | Recognised on return | Upload again with the cookie | Same visitor, `last_seen_at` updated | `is_returning = true`, same id | ✅ |
| VIS-03 | Earlier photos replay | Visitor with 1 + 3 earlier photos opens the feed | All of their photos | 4 photos, all flagged own | ✅ |
| VIS-04 | Name locked | Post a different `display_name` as a returning visitor | Ignored | Name stays `Maya1` | ✅ |
| NAM-01 | Live suggestion | Type `Priya` | Preview `Priya<number>` marked free | "Your unique name: Priya17. This name is free…" | ✅ |
| NAM-02 | Typed number stripped | Type `Priya203` | Preview still `Priya<next id>` | Preview `Priya17` | ✅ |
| NAM-03 | Unique across visitors | Two visitors both type `Maya` | Different stored names | `Maya1` and `Maya2`; `uploader_name` matches `display_name` on all rows | ✅ |
| NAM-04 | Read-only for returning visitor | Open `upload.php` with the cookie | Field read-only with stored name | `readonly`, value `Priya18` | ✅ |
| NAM-05 | Too short / no letter | `A` and `12` | Rejected | HTTP 422 for both | ✅ |
| NAM-06 | Unique index | Give two visitors the same `display_name` in phpMyAdmin | MySQL error 1062 | ⏳ not run (the index is defined in `schema.sql`) | ⏳ |
| NAM-07 | Debounce | Type 8 characters quickly | One check request, not eight | 1 request | ✅ |
| NAM-08 | Migration script | Run `migration_unique_visitor_names.sql` on old data, then again | All names `<name><id>`, idempotent | ⏳ not run | ⏳ |

## 7. Privacy (per-visitor isolation)

| ID | Test case | Steps | Expected | Actual | Result |
|---|---|---|---|---|---|
| PRV-01 | Visitors see only their own | A has 4 photos, B has 1 | A sees 4, B sees 1, no overlap | 4 / 1, no shared ids | ✅ |
| PRV-03 | No cookie | Request the feed without a cookie | 0 photos, scope `none` | `photo_count = 0`, scope `none`; the browser shows "No Photos of Yours Yet" | ✅ |
| PRV-05 | Admin sees all | Admin requests the feed | Scope `all` | Scope `all`, 6 of 6 active photos | ✅ |
| PRV-06 | Member scope | Member with 1 photo | Own photos only | 1 photo, scope `own` | ✅ |
| PRV-07 | Cannot bypass with a batch id | B requests `?batch=<A's batch id>` | Still only B's photos | 1 photo (B's own) | ✅ |

## 8. Live slideshow

| ID | Test case | Steps | Expected | Actual | Result |
|---|---|---|---|---|---|
| SLD-01 | Slides rotate | Open `slideshow.php` with 3 photos | Counter shows `1 / 3`, slides change | `1 / 3` shown | ✅ |
| SLD-03 | New photo without reload | Upload in tab 1 while tab 2 plays | New photo appears in tab 2 | Counter increased 3.9 s after upload completed, no reload | ✅ |
| SLD-04 | Inactive photo disappears | Set a photo `inactive` | Gone on the next poll | Count 4 → 3 immediately in the feed | ✅ |
| SLD-05 | Fullscreen button | Click Fullscreen | Browser fullscreen, label changes | Fullscreen on; label "Exit Fullscreen F" | ✅ |
| SLD-06 | `F` key | Press `F`, press `F` again | Enter then exit fullscreen | Entered, then exited | ✅ |
| SLD-07 | Slideshow off | `slideshow_settings.slideshow_enabled = 0` | Feed returns no photos; player shows "Slideshow Paused" | `enabled = false`, 0 photos | ✅ |
| SLD-08 | Inactive user's photos | Set the uploader `inactive` | Photos removed for everyone | Removed; the member's session was also ended | ✅ |
| SLD-09 | Visitor `slideshow_enabled = 0` | Switch off for a visitor | Their photos disappear | 0 photos | ✅ |
| SLD-10 | Visitor `inactive` | Set status `inactive` | Their photos disappear | 0 photos | ✅ |
| SLD-11 | Feed contains settings | Read the JSON | `slideshow_seconds` and `slideshow_enabled` present | Keys: `slideshow_enabled, slideshow_seconds, slideshow_title, transition_style` | ✅ |
| SLD-12 | No scrollbars, no stretching | Viewports 1920×1080, 1366×768, 390×844, 844×390, 1080×1920 | Document size ≤ viewport, `object-fit: contain` | Equal to the viewport in all five; `contain` | ✅ |
| SLD-13 | Connection drops | Go offline for 6 s | RETRYING state, slides keep playing | Pill "RETRYING", notice "Connection lost — retrying in 4s...", playback continues | ✅ |
| SLD-14 | Connection returns | Go back online | Back to LIVE | Pill "LIVE" within 7 s | ✅ |
| SLD-15 | Empty queue | Browser with no photos | Friendly empty state | "No Photos of Yours Yet" with an upload button | ✅ |

## 9. Admin panel

| ID | Test case | Steps | Expected | Actual | Result |
|---|---|---|---|---|---|
| ADM-01 | Non-admin blocked | Signed-in `user` calls `api/admin.php`; opens `admin.php` | 403 / redirect | HTTP 403; page redirects to `index.php?error=forbidden` | ✅ |
| ADM-02 | Guest blocked | Guest calls `api/admin.php`; opens `admin.php` | 401 / redirect | HTTP 401; page redirects to `index.php?auth=login` | ✅ |
| ADM-03 | Toggle user status | Set a user `inactive` | `users.status` changes | Changed | ✅ |
| ADM-03b | Self-deactivation | Admin deactivates themselves | Refused | HTTP 400 | ✅ |
| ADM-04 | Toggle photo status | Set a photo `inactive` | Excluded in the next feed | Excluded | ✅ |
| ADM-05 | Visitor `upload_enabled` | Switch off | Column becomes 0 | 0 | ✅ |
| ADM-05b | Missing access row | Delete the `visitor_access` row, toggle | Row re-created | Row exists again (UPSERT) | ✅ |
| ADM-06 | Visitor `slideshow_enabled` | Switch off | Feed empty for that visitor | 0 photos | ✅ |
| ADM-07 | Slide duration | Save 5 s | Feed returns 5 | `slideshow_seconds = 5` | ✅ |
| ADM-07b | Duration range | Save 2 s | Rejected | HTTP 422 "between 3 and 120 seconds" | ✅ |
| ADM-08 | Max MB applied | Set max 1 MB, upload 1.44 MB | Rejected | HTTP 422 "exceeds the 1.00 MB maximum" | ✅ |
| ADM-08b | Extensions applied | Allow only `png`, upload JPG | Rejected | HTTP 422 "Allowed: png." | ✅ |
| ADM-10 | Admin CSRF | POST without token | Rejected | HTTP 403 | ✅ |
| ADM-11 | Admin page UI | Click through all four panels in a browser | Panels render, toggles work | ⏳ not run (API behind it passes) | ⏳ |

## 10. Concurrent uploads

| ID | Test case | Steps | Expected | Actual | Result |
|---|---|---|---|---|---|
| CON-01 | 10 visitors at once | 10 parallel uploads of 2 photos | 10 batches, 10 unique names, no filename clash | 10/10 HTTP 201; 10 unique names; 10 batch ids; 20 rows; 0 duplicate `stored_filename`; files on disk = rows (26 = 26) | ✅ |
| CON-02 | One visitor, 5 parallel uploads | Same cookie | All succeed, one visitor id | `[201 ×5]`, 1 distinct visitor id | ✅ |

## 11. Security

| ID | Test case | Steps | Expected | Actual | Result |
|---|---|---|---|---|---|
| SEC-01 | Stored file names | Inspect `uploads/` | Random names, original never used | `vss_20261128_094104_<24 hex>.png` pattern | ✅ |
| SEC-02 | PHP renamed to `.jpg` | Upload `<?php system(...) ?>` as `.jpg` (20 KB) | Rejected | HTTP 422 "not a valid JPG, PNG, or WebP image." | ✅ |
| SEC-03 | HTML in the name | Name `<script>alert(1)</script>Eve` | No markup stored | Stored as `scriptalert1scriptEve14` | ✅ |
| SEC-04 | SQL injection | Login with `' OR '1'='1` | Rejected | HTTP 401 | ✅ |
| SEC-05 | Filename pattern | Check all 26 files | All match `vss_YYYYMMDD_HHMMSS_<24 hex>.<ext>` | 26 of 26 | ✅ |
| SEC-06 | Secret file over HTTP | `GET /.env` | 403/404 | **HTTP 200** and the file contents were returned | ❌ → B-02 |
| SEC-07 | Log file over HTTP | `GET /storage/logs/password_resets.log` | 403/404 | **HTTP 200** (it contains reset links) | ❌ → B-02, B-04 |
| SEC-08 | Cookie flags | Inspect `Set-Cookie` | HttpOnly, SameSite | `VSS_SESSID; path=/; HttpOnly; SameSite=Lax` | ✅ |

## 12. Your XAMPP re-run (fill in before the demo)

| Check | Result on my machine |
|---|---|
| Import `schema.sql` in phpMyAdmin without errors | |
| Home, upload, slideshow, admin load | |
| Upload from a phone on the same Wi-Fi | |
| Slideshow in fullscreen on the TV/projector | |
| `http://localhost/Anti/.env` returns 403/404 after adding `.htaccess` | |
| NAM-06, NAM-08, ADM-11 | |
