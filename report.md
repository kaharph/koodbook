# Koodbook — Security Hardening Report

**Date:** 30 November 2026
**Scope:** the PHP social/chat application in this folder (`koodbook`), served from `C:/xampp/htdocs/koodbook`.
**Source of the checklist:** the attached penetration-testing field manual (*New Text Document.txt*).

The manual mixes application defects with infrastructure concerns (TLS ciphers, DNS, WAF, CDN
DDoS). This report separates the two: everything that can be fixed in application code is
implemented and tested; the rest is documented with the operating requirement.

**Verification:** full suite `php -d extension=gd tests/run.php` → **387 passed, 0 failed**
(8 new hardening checks included). All changed PHP files pass `php -l`; both new JS files pass
`node --check`.

---

## 1. At a glance

| # | Attack class | Status | Primary control |
|---|---|---|---|
| 1 | Recon / exposed files & backups | **Fixed** | `.htaccess` deny rules + new dot-path rewrite |
| 2 | Brute force, credential stuffing | **Hardened** | Rate limits, bcrypt cost 12, generic errors |
| 3 | User enumeration | **Fixed (existing)** | Generic login/forgot responses |
| 4 | Session fixation / cookie theft | **Hardened** | Regenerate on login, HttpOnly/SameSite/Secure, 2 h idle timeout |
| 5 | SQL injection | **Safe by design** | PDO prepared statements, whitelisted identifiers |
| 6 | XSS (reflected / stored / DOM) | **Fixed** | `e()` escaping, Parsedown safe mode, strict CSP, no inline JS |
| 7 | Command injection | **N/A / safe** | No shell execution anywhere |
| 8 | IDOR | **Safe by design** | Ownership + membership checks on every object |
| 9 | Privilege escalation | **Safe by design** | Server-side role checks, role not user-assignable |
| 10 | Forced browsing / path traversal | **Fixed** | Deny rules, basename-only uploads, random filenames |
| 11 | Malicious uploads | **Hardened** | finfo + getimagesize, extension whitelist, no execution, CSP-sandboxed delivery |
| 12 | SSRF | **N/A** | No user-supplied URL is fetched |
| 13 | XXE | **N/A** | No XML parsing |
| 14 | Race conditions | **Hardened** | Unique `client_id` index, transactional message insert |
| 15 | Price / quantity manipulation | **N/A** | No commerce in the app |
| 16 | Workflow bypass | **Fixed** | Server-side state checks (accept answer, verify email, reset token) |
| 17 | API recon / mass assignment | **Fixed** | Explicit field whitelists, no generic “update all columns” |
| 18 | JWT attacks | **N/A** | Session cookies, no JWT |
| 19 | CSRF | **Fixed** | `verify_csrf()` on every state-changing POST |
| 20 | Subdomain takeover / TLS | **Infrastructure** | Documented below |
| 21 | DoS (application level) | **Hardened** | New chat-send limit, input caps, query/page bounds |
| 22 | Missing security headers | **Fixed** | CSP, XFO `DENY`, nosniff, Referrer-Policy, CORP, HSTS |
| 23 | Open redirects | **Fixed** | New `safe_return_path()` used by every `return_to` handler |

---

## 2. What changed in this pass

### 2.1 One redirect policy (`safe_return_path()`)

**Problem.** Nine handlers accepted a `return_to` field and each validated it differently
(`toggle_like.php` and `toggle_bookmark.php` did not validate it at all). Ad-hoc regexes drift,
and `redirect()` prepends the app base URL, so the practical risk was low but the policy was
inconsistent and one future raw `header('Location: …')` would reopen it.

**Fix.** `includes/functions.php`:

```php
safe_return_path(?string $path, string $fallback = 'index.php'): string
```

It strips CR/LF/NUL (header splitting), rejects strings longer than 2 000 bytes, rejects any
`scheme:`, protocol-relative `//host`, and backslashes (browsers normalise `\` to `/`, so
`\/evil.example` could otherwise become `//evil.example`). Used by: `toggle_like.php`,
`toggle_bookmark.php`, `follow.php`, `follow_tag.php`, `report.php`, `room_invite.php`,
`toggle_pin.php`, `submit_answer.php`, `vote_answer.php`.

**Effect on the app.** Normal in-app links (`post.php?id=7#comment-3`, `room.php?id=12`) behave
exactly as before. A forged or stale `return_to` silently falls back to the handler’s default page
instead of producing a broken or off-site redirect. No template or UX change.

### 2.2 Strict Content-Security-Policy + inline-script extraction

**Problem.** `.htaccess` already sent nosniff/XFO/Referrer-Policy/Permissions-Policy/COOP/HSTS but
had no CSP, so any injected `<script>` or `onerror=` payload would execute.

**Fix.** Two inline scripts were moved to files and the policy tightened:

| Was | Now |
|---|---|
| Inline theme bootstrap in `includes/header.php` | `assets/theme-init.js` (blocking `<script src>` in `<head>`, cache-busted by `filemtime`) |
| Inline post-type toggle in `edit_post.php` | `assets/edit-post.js` (`defer`) |

`.htaccess` now sends:

```
Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline';
  img-src 'self' data: blob: https:; media-src 'self' blob:; font-src 'self';
  connect-src 'self' ws: wss:; object-src 'none'; base-uri 'self'; form-action 'self';
  frame-src 'none'; frame-ancestors 'none'
X-Frame-Options: DENY
Cross-Origin-Resource-Policy: same-origin
```

**Why each exception exists.**

- `style-src 'unsafe-inline'` — the UI sets many inline `style` attributes (galleries, avatar
  sizing, progress bars). Removing it would require a CSS refactor with no security gain against
  script execution.
- `img-src … https:` — post bodies are Markdown and may embed remote images; without this they
  would break.
- `media-src blob:` — the recorder and audio/video previews play from `blob:` URLs.
- `connect-src ws: wss:` — the realtime chat socket (`127.0.0.1:8081` in development).
- No `'unsafe-inline'` in `script-src`: this is the important one. It neutralises the classic
  stored-XSS payload `<img src=x onerror=…>` and inline `<script>` injection even if an escaping
  bug slips through.

**Effect on the app.** Everything renders as before because all scripts now come from
`assets/`. Third-party or inline `<script>` code added in future will silently not run — that is
intentional; put scripts in `assets/` and reference them with `url()`.
`X-Frame-Options` moved `SAMEORIGIN → DENY` (nothing in the app frames itself).
`Cross-Origin-Resource-Policy: same-origin` stops other sites hotlinking/reading assets.

### 2.3 Dot files and dot directories

**Problem.** `<FilesMatch>` only matches basenames, so `/.git/config` or
`/.cloud-attachments/<hash>.txt` (the chat’s attachment folder, which lives in the project root)
were reachable even though `/.env` was not.

**Fix.** In `.htaccess`’s rewrite block:

```apache
RewriteRule ^\.well-known(?:/|$) - [L]      # ACME/TLS validation still allowed
RewriteRule (^|/)\. - [F,L]                 # every other dot file or dot folder → 403
```

**Effect on the app.** No legitimate URL changes. `.env`, `.git/`, `.freebuff/`,
`.cloud-attachments/` and editor swap files now return 403 at any depth.

### 2.4 No error output in responses

**Problem.** XAMPP ships `display_errors=On`. A PDO or filesystem warning would print absolute
paths, SQL fragments and sometimes credentials into the page.

**Fix.** `config.php`:

```php
ini_set('log_errors', '1');
ini_set('display_errors', getenv('KOODBOOK_DEBUG') === '1' ? '1' : '0');
```

**Effect on the app.** Users get the app’s normal error pages and flash messages. To debug
locally, set `KOODBOOK_DEBUG=1` in the environment (or `.env`); errors are always written to the
PHP error log.

### 2.5 Session idle timeout

**Fix.** `config.php` defines `SESSION_IDLE_SECONDS` (default 7 200 s = 2 h, overridable with
`KOODBOOK_SESSION_IDLE`, floor 300 s). `current_user()` destroys the session and returns `null`
when `last_seen` is older than that, and refreshes `last_seen` on each authenticated request.

**Effect on the app.** A forgotten or stolen cookie stops working after two hours of inactivity.
Active users are unaffected (the chat poll refreshes the timestamp). Turning it off is not
possible by design; raise `KOODBOOK_SESSION_IDLE` if 2 h is too short.

### 2.6 Password hashing cost

**Fix.** `hash_password()` uses bcrypt cost **12** (was `PASSWORD_DEFAULT`, i.e. 10) and all
creation/change paths use it: registration, password reset, settings, admin reset.
`rehash_password_if_needed()` upgrades an old hash transparently after the next successful login.

**Effect on the app.** Each hash/verify takes roughly 4× longer (~0.2–0.3 s on this machine).
That is the point — it makes offline cracking of a stolen `users` table far more expensive. The
suite runtime grows by a few seconds. Existing accounts keep working and upgrade on login.

### 2.7 Migrations are CLI-only

**Problem.** `migrate.php` was reachable at `http://localhost/koodbook/migrate.php` and would run
schema changes for anyone who found it.

**Fix.** `if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run migrations from the command line: php migrate.php'); }`

**Effect on the app.** `php migrate.php` from the shell is unchanged; the web URL now returns 403.

### 2.8 Chat flood control

**Fix.** A per-user budget (`chat_send`, **120 messages / 60 s**) is enforced on all three send
paths, so HTTP fallback and WebSocket share one counter:

- `messages.php` (direct + group, POST fallback)
- `room.php` (project room, POST fallback)
- `ws-server.php` (`type: "send"`)

Hitting the limit returns HTTP **429** with JSON for fetch clients (the bubble shows the error)
or a flash message for no-JS forms; the socket path replies with an `error` frame for that
`client_id`.

**Effect on the app.** Normal chatting (≤2 messages/second sustained) never notices. Automated
flooding, message-bomb scripts and runaway reconnect loops are cut off. Errors are per-user, so
one noisy account cannot lock out anyone else.

### 2.9 Input and query bounds

- `search.php`: query capped at 100 characters (`mb_substr`) and `page` clamped to 1–500. Full
  table scans with multi-kilobyte `LIKE '%…%'` strings and deep `OFFSET` scans are no longer
  possible from the URL.
- Chat attachments already had MIME/extension/pixel/size caps; unchanged.

**Effect on the app.** Very long search strings are truncated instead of rejected — the user
still gets results for the first 100 characters. Deep pagination past page 500 returns the last
page rather than scanning the table.

### 2.10 Attachment delivery is sandboxed

`chat_attachment.php` now sends, in addition to `nosniff`:

```
Content-Security-Policy: default-src 'none'; sandbox
X-Frame-Options: DENY
```

**Why.** Chat allows PDF, ZIP, Office and plain text. If a polyglot or a PDF-with-JavaScript is
served, it is inert: no subresources, no scripts, no top-level navigation.

**Effect on the app.** Images, video and audio still display/play normally (they are media, not
documents). PDFs still open in the browser’s viewer.

---

## 3. Controls that were already in place (audited, no change needed)

These are listed because the manual asks for them and because future features must preserve them.

- **SQL injection.** Every query uses PDO prepared statements with
  `ATTR_EMULATE_PREPARES = false`. The only interpolated identifiers come from constant
  whitelists (`ONE_TIME_TOKEN_TABLES`) or fixed column/table names chosen in code; `LIMIT`/`OFFSET`
  are integer-cast. No user string reaches SQL text.
- **XSS.** All output goes through `e()` (`htmlspecialchars`, `ENT_QUOTES`, UTF-8). Markdown is
  rendered by Parsedown with `setSafeMode(true)`, so raw HTML in posts is escaped. There are zero
  inline `onclick`/`onerror` handlers. JSON config blocks use `JSON_HEX_TAG|AMP|APOS|QUOT`.
  With the new CSP, script injection has two independent barriers.
- **IDOR.** Every object read is followed by an ownership/membership check:
  `can_view_post()`, `conversation_participants`, `project_room` membership, comment-owner checks
  on edit/delete, admin-only branches. IDs from the client are never trusted as authorization.
- **Privilege escalation.** `role` is read from the database on every request; no form writes it.
  Admin pages call `require_admin()`; admin-only actions re-check the role server-side.
- **CSRF.** Every state-changing POST calls `verify_csrf()` (per-session token). The single
  exception is `unsubscribe.php`, which is a signed per-user link (`unsubscribe_signature_valid`)
  — the URL itself is the capability, and the action only affects that recipient’s preference.
- **Session security.** `session_regenerate_id(true)` on login; `HttpOnly`, `SameSite=Lax`,
  `Secure` when HTTPS; `session_version` invalidates all sessions on password/email change;
  suspended accounts are logged out.
- **Brute force / enumeration.** Login, registration, password reset, resend-verification, posts,
  answers, comments and reports are rate-limited. Login failures are counted (successes clear the
  bucket). Login, forgot-password and registration return generic messages, so accounts cannot be
  probed.
- **Uploads.** MIME sniffed with `finfo`, images verified with `getimagesize`, dimension and byte
  caps, extension chosen server-side, random hex filenames, user filename never reused.
  `uploads/.htaccess` disables the PHP engine and removes executable handlers; `uploads/chat/`
  is `Require all denied` and files are streamed only through the membership-checked
  `chat_attachment.php`.
- **Command injection / SSRF / XXE.** No `exec`/`shell_exec`/`system`/`proc_open`/backticks, no
  `curl` or remote `file_get_contents` on user input, no XML parsing. These classes have no
  surface to attack.
- **Race conditions (chat).** `messages` has `UNIQUE (sender_id, client_id)` and sends run inside
  a transaction, so a retried/duplicated send stores one row and the stored message is returned
  for confirmation.
- **Secrets & config.** `.env` is denied by both `<FilesMatch>` and the new rewrite; `config.php`
  is PHP (never served as text); `database.sql`, `*.md`, `*.log`, `*.ini`, `*.sh`, `*.bak` are
  denied.
- **Recon.** `Options -Indexes` stops directory listings; `tests/`, `includes/`, `migrations/`
  return 403.

---

## 4. Not applicable in this application

| Attack | Why there is nothing to fix |
|---|---|
| XXE | No XML/SOAP/RSS/SVG parsing; no `libxml` use. |
| SSRF | No feature fetches a URL supplied by a user (link previews are not implemented). |
| JWT attacks | Authentication is PHP sessions; no JWTs, no `alg:none`, no key confusion. |
| Price/quantity manipulation | No cart, checkout or payment flow. |
| Subdomain takeover | No DNS records or third-party CNAMEs are managed by this code. |
| TLS/cipher configuration | Terminated by Apache/XAMPP; HSTS is already sent when HTTPS is on. |

---

## 5. Operating requirements (outside the code)

1. **HTTPS in production.** Session cookies are only marked `Secure` when the request is HTTPS;
   HSTS only fires on HTTPS. Serve the app over TLS and redirect HTTP → HTTPS at the vhost.
2. **Keep `.env` out of the web root** on real deployments (the rewrite blocks it, but the
   defence-in-depth answer is to move it above `DocumentRoot`).
3. **Set `KOODBOOK_DEBUG` unset/0 in production** so errors are logged rather than displayed.
4. **WAF / DDoS.** Layer-7 floods and bot traffic are a reverse-proxy/CDN concern
   (Cloudflare, nginx `limit_req`). The app-level limits above are the last line, not the first.
5. **Rotate the DB password and mail credentials** if the current `.env` was ever exposed by the
   dot-path hole this report fixes.
6. **Restart the socket server after editing `ws-server.php`** (it is a long-running CLI process).

---

## 6. Rules for future features

- New scripts go in `assets/` and are referenced with `url('assets/…')` — never inline, or the
  CSP will block them.
- New POST handlers start with `verify_csrf()`; new redirects use `safe_return_path()`.
- New queries use prepared statements; identifiers must come from a constant whitelist.
- New output uses `e()`; new Markdown stays behind `render_markdown()` (safe mode).
- New file uploads reuse `store_chat_attachment()`/`image_upload_extension()` validation, never a
  raw `move_uploaded_file()` on a user filename.
- New user-supplied URLs are not fetched server-side without an allowlist (SSRF).
- New chat/notification actions get a `rate_limit_attempt()` budget.
- Never re-introduce `display_errors` in production, and keep `.env` denied.

---

## 7. Verification detail

```
php -l   → all changed PHP files OK
node --check assets/theme-init.js assets/edit-post.js → OK
php -d extension=gd tests/run.php → 387 passed, 0 failed
```

New checks added to `tests/run.php`:

1. pages send a CSP that allows no inline scripts
2. pages refuse to be framed (`X-Frame-Options: DENY`)
3. dot folders such as `.git` are blocked (403)
4. environment files are never served (403/404)
5. migrations are refused over HTTP (403, “command line”)
6. new passwords use the hardened bcrypt cost (≥ 12)
7. `return_to` keeps local page paths and rejects external ones
8. a forged `return_to` cannot redirect off this site

Not covered by automated tests: the two-hour idle timeout (needs a wall-clock wait), the socket
flood limit under a real flood, and CSP behaviour in a browser (verified by inspection: no inline
`<script>` remains, `php -l`/`node --check` clean).

### 2.11 Session fixation and Apache hardening (follow-up)

- `config.php` now calls `ini_set('session.use_strict_mode', '1')` before `session_start()`,
  so a session id supplied by a client that the server never issued is rejected.
- `.htaccess` sets `Options -Indexes -Includes -ExecCGI`, disabling server-side includes
  and CGI execution in addition to directory listings.

Both are defence-in-depth; neither changes application behaviour.
