# Koodbook — Deployment Guide

This guide takes Koodbook from a local XAMPP copy to a live site. It is written for
**InfinityFree** (`https://www.infinityfree.com/`) as the example host, with a separate
**VPS** path for the features that shared hosting cannot run.

> **Read this first.** Koodbook is two programs, not one:
> 1. A PHP + MySQL web app (runs anywhere PHP runs).
> 2. A long-running PHP WebSocket daemon (`ws-server.php`, port 8081) that powers
>    live chat, typing indicators, and the signalling for audio/video calls.
>
> InfinityFree and most free shared hosts **cannot run a persistent process or open a
> custom port**, so on InfinityFree the app works (posting, accounts, uploads, email,
> messages saved to the database) but chat is **not** instant and audio/video calls
> do not connect. For the full feature set use the VPS path in section 7, or the
> single-container Render path in section 8, which also runs the socket server.

---

## 1. What you are deploying

| Piece | Technology | Required extensions / services |
|---|---|---|
| Web app | PHP 8.1+ | `pdo_mysql`, `mbstring`, `fileinfo`, `gd`, `openssl`, `curl` (optional) |
| Database | MySQL 5.7+ / MariaDB 10.4+ | import `database.sql`, then `php migrate.php` |
| Uploads | `uploads/`, `uploads/chat/` | writable by the PHP user |
| Mail | SMTP relay (Brevo example) | outbound 587 (STARTTLS) |
| Realtime | `php ws-server.php` on `WS_PORT` (default 8081) | persistent process + open port (VPS only) |
| Cron | `retry_email_queue.php`, `send_email_digests.php` | scheduler (InfinityFree has one) |

---

## 2. Get a domain and an InfinityFree account

1. Buy or reuse a domain (e.g. `koodbook.example`). Any registrar works.
2. Sign up at `https://www.infinityfree.com/` and create a hosting account.
3. In the client area, open **Domains → Add Domain** and point your domain at InfinityFree.
   InfinityFree will show you two nameservers, e.g. `ns1.byet.org` and `ns2.byet.org`.
4. At your registrar, set the domain's nameservers to those two. Propagation takes minutes to
   a few hours; the control panel shows "Active" when it is ready.
5. Note the FTP credentials, MySQL host/user/password, and the `htdocs` path shown in the panel.

> InfinityFree also gives you a free subdomain (`*.epizy.com` / `*.rf.gd`). It works for
> testing but is awkward for email verification and TLS, so use your own domain for anything
> you keep.

---

## 3. Upload the application (InfinityFree)

1. Connect with an FTP client (FileZilla) using the FTP host/username/password from the panel.
   The remote root is usually `htdocs/`.
2. Upload **everything in this project** except:
   - `.git/`, `.cloud-attachments/`, `.freebuff/`
   - `tests/` (optional, but keep it out of a public host)
   - `*.png` screenshots at the root (optional)
   - your local `.env` (you will create a fresh one on the server)
3. Make sure hidden files are uploaded: `.htaccess` must land in `htdocs/`. If FileZilla
   does not show dotfiles, enable "Force showing hidden files".
4. Confirm `uploads/` and `uploads/chat/` exist on the server. Set their permissions to
   `755` (InfinityFree usually allows `775`); the PHP user must be able to write there.
5. Do **not** put `database.sql` or `migrate.php` somewhere browsable if you can avoid it —
   `migrate.php` is already blocked over HTTP by its CLI guard, and `.sql` is denied by
   `.htaccess`.

---

## 4. Create the database (InfinityFree)

1. In the control panel, open **MySQL Databases → Create Database**. Note the full database
   name (it is usually prefixed, e.g. `if0_12345678_socialhub`), username and password.
2. Open **phpMyAdmin** for that database.
3. Import `database.sql` (Import tab → choose file → Go). This creates all tables.
4. `database.sql` is the complete schema for a fresh install, so the import is enough.
   `migrate.php` is **not** a follow-up step: it applies the legacy `koodbook_mvp` upgrade,
   which rebuilds `notifications` and fails on an already-current database. Run it only when
   updating a database created by an older version of this project.
5. Verify in phpMyAdmin that tables such as `users`, `posts`, `conversations`, `messages`,
   `schema_migrations` exist.

---

## 5. Configure the application

### 5.1 Database credentials

`config.php` reads `KOODBOOK_DB_HOST`, `KOODBOOK_DB_NAME`, `KOODBOOK_DB_USER`,
`KOODBOOK_DB_PASS` from the environment and falls back to `localhost` / `socialhub` /
`root` / empty. On InfinityFree the environment is set through `.htaccess`:

Create or edit `htdocs/.htaccess` and add at the top (before the rewrite rules):

```apache
SetEnv KOODBOOK_DB_HOST sql123.infinityfree.com
SetEnv KOODBOOK_DB_NAME if0_12345678_socialhub
SetEnv KOODBOOK_DB_USER if0_12345678_kood
SetEnv KOODBOOK_DB_PASS your-db-password
SetEnv KOODBOOK_APP_URL https://koodbook.example
```

Alternatively, edit the four `define('DB_*', …)` lines in `config.php` directly. Either way,
keep the real password out of version control.

### 5.2 Email and app URL

Copy `.env.example` to `.env` on the server and fill it in (see section 6). At minimum set:

```ini
KOODBOOK_MAIL=smtp
KOODBOOK_APP_URL=https://koodbook.example
```

`KOODBOOK_APP_URL` is required in production: verification and password-reset links are
absolute, and cron jobs have no request host.

### 5.3 PHP settings

In the control panel, set the PHP version to **8.1 or 8.2** and enable these extensions:
`pdo_mysql`, `mbstring`, `fileinfo`, `gd`, `openssl`. (`curl` is used only for optional
features.)

Make sure `display_errors` stays off. Koodbook already sets `display_errors=0` unless
`KOODBOOK_DEBUG=1`, so do not define that variable in production.

### 5.4 Upload limits

InfinityFree caps upload size (often 10–64 MB). Koodbook's own caps (5 MB per image, 6 per
post) fit, but very large video attachments may exceed the host limit. If uploads fail with
"file too large", raise `upload_max_filesize` and `post_max_size` in the panel if it allows it,
or reduce the attachment size in the form.

### 5.5 Smoke test

Open `https://koodbook.example/`. You should see the feed. Register a test account, confirm
the verification email arrives (section 6), log in, create a post with an image, and check
that the image is served from `uploads/`. Messaging stores and displays messages; live delivery
waits for the VPS step.

---

## 6. Email provider setup (example: Brevo)

Koodbook sends verification and password-reset mail through `send_app_mail()`. The transport
is selected by `KOODBOOK_MAIL` (`log` / `smtp` / `mail`). In production use `smtp`.

### 6.1 Create the account and verify the domain

1. Sign up at `https://www.brevo.com/` (free tier covers transactional mail).
2. Go to **Senders & Domains → Domains → Add a domain** and enter `koodbook.example`.
3. Brevo shows DNS records to add: an SPF `TXT` record, a DKIM `TXT` record, and a DMARC
   `TXT` record (recommended). Add them at your registrar / DNS host.
4. Click **Verify** once the records propagate (usually a few minutes). Brevo will not send
   from an unverified domain.
5. Go to **SMTP & API → SMTP** and create an SMTP key. The **username** is the email you
   log in to Brevo with; the **password** is the key.

### 6.2 Fill in `.env`

```ini
KOODBOOK_MAIL=smtp
KOODBOOK_SMTP_HOST=smtp-relay.brevo.com
KOODBOOK_SMTP_PORT=587
KOODBOOK_SMTP_SECURE=tls
KOODBOOK_SMTP_USER=you@example.com
KOODBOOK_SMTP_PASS=your-brevo-smtp-key
KOODBOOK_MAIL_FROM=no-reply@koodbook.example
KOODBOOK_MAIL_FROM_NAME=Koodbook
KOODBOOK_APP_URL=https://koodbook.example
```

`KOODBOOK_MAIL_FROM` must be an address on the verified domain, or Brevo rejects the message
with `553`.

### 6.3 Scheduled jobs

Add two cron jobs in the InfinityFree panel (or your host's scheduler):

```
*/5 * * * *   php /home/.../htdocs/retry_email_queue.php
0 7 * * *     php /home/.../htdocs/send_email_digests.php
```

Set `KOODBOOK_APP_URL` first so their links are absolute. `retry_email_queue.php` retries
transiently failed mail with exponential backoff (5 attempts). `send_email_digests.php`
sends the daily digest.

### 6.4 Verify it works

Register a test account and confirm the verification email arrives within a minute. Then use
**Forgot password?** on the login page. If nothing arrives, check the PHP error log (Brevo
failures are logged with the SMTP stage and response) and Brevo's **Transactional → Logs**.

Common failures: `535` wrong SMTP key/username, `553` unverified From address, connection
timeout means port 587 is blocked by a firewall.

> Other providers (Postmark, SendGrid, Mailgun, Amazon SES) work the same way: set
> `KOODBOOK_SMTP_HOST/PORT/USER/PASS/SECURE` and `KOODBOOK_MAIL_FROM` to a verified address
> on that provider. No code changes are needed.

---

## 7. Realtime features (chat, typing, audio/video) — VPS path

These need a persistent process. Use a small VPS (DigitalOcean / Hetzner / Linode, ~$4–6/mo)
or a host that allows long-running processes (Railway, Render, Fly.io).

### 7.1 Server setup (Ubuntu example)

```bash
sudo apt update && sudo apt install -y php php-cli php-mysql php-gd php-mbstring \
  php-xml php-curl nginx certbot python3-certbot-nginx git
# Upload or clone the project to /var/www/koodbook
cd /var/www/koodbook
cp .env.example .env   # fill in DB + mail values
php migrate.php        # after creating the DB and importing database.sql
```

### 7.2 Run the WebSocket daemon

```bash
cd /var/www/koodbook
php ws-server.php
```

Keep it alive with **supervisor** or **systemd**. Example systemd unit
(`/etc/systemd/system/koodbook-ws.service`):

```ini
[Unit]
Description=Koodbook WebSocket server
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/koodbook
ExecStart=/usr/bin/php /var/www/koodbook/ws-server.php
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now koodbook-ws
sudo systemctl status koodbook-ws
```

The daemon listens on `WS_HOST`:`WS_PORT` (default `127.0.0.1:8081`). With nginx in front, the
loopback default is correct and the port stays closed to the internet. For a direct (no-proxy)
deployment set `WS_HOST=0.0.0.0` and open the port in the firewall.

### 7.3 TLS for the socket (required for HTTPS sites)

Browsers block `ws://` from an `https://` page (mixed content), so a live site must use
`wss://`. Put nginx in front:

```nginx
server {
    listen 443 ssl;
    server_name koodbook.example;

    ssl_certificate     /etc/letsencrypt/live/koodbook.example/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/koodbook.example/privkey.pem;

    root /var/www/koodbook;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }
    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }

    # WebSocket upgrade
    location /ws {
        proxy_pass http://127.0.0.1:8081;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_read_timeout 86400;
    }
}
```

If you proxy under `/ws`, set `KOODBOOK_WS_PATH=ws` (and optionally `KOODBOOK_WS_URL=wss://koodbook.example/ws`)
in `.env`; `ws_url()` then builds the correct `wss://` URL automatically, and the Origin check in
`ws-server.php` allows the public host as long as `KOODBOOK_APP_URL` is set. The simpler alternative
is to terminate TLS directly on the daemon with a reverse proxy and keep `ws_url()` pointing at
port 443 (set `WS_PORT=443` and `KOODBOOK_WS_HOST=koodbook.example`).

### 7.4 Audio/video calls (WebRTC)

Calls use WebRTC with a public STUN server (`stun:stun.l.google.com:19302`) by default.
For users behind symmetric NAT you need a TURN relay. Set:

```ini
KOODBOOK_TURN_URL=turn:turn.koodbook.example:3478
KOODBOOK_TURN_USERNAME=...
KOODBOOK_TURN_CREDENTIAL=...
```

Run coturn on the VPS or use a managed TURN service. Without it, some calls will fail to
connect even though signalling works.

### 7.5 Keeping the InfinityFree + VPS split

It is possible to keep the PHP app on InfinityFree and run only `ws-server.php` on the VPS:
point `ws_url()` at the VPS host and open the WS port. This is not recommended: the DB
and file storage live on InfinityFree, the socket on the VPS, and cross-origin WebSocket
connections plus a split deployment are fragile. If you need realtime features, move the
whole app to the VPS.

---

## 8. Render deployment (Docker) — the whole app, including chat

The repository already contains a `Dockerfile` that builds **one** container running
nginx, PHP-FPM and `ws-server.php` together (supervisord keeps all three alive, and
nginx proxies `/ws` to `127.0.0.1:8081`). Render runs Docker images, so this is the
fastest way to get a public URL where live chat, typing indicators and the audio/video
call signalling actually work. Render's **free** instance is adequate for testing; its
limits are listed in 8.6.

### 8.1 What the image does

| Process | Bound to | Purpose |
|---|---|---|
| nginx | `$PORT` (Render injects it) | Serves static files, PHP, `/ws`, `/healthz` |
| PHP-FPM | `127.0.0.1:9000` | Runs the application |
| `ws-server.php` | `127.0.0.1:8081` | Chat, typing, call signalling (never exposed directly) |

`docker/start.sh` substitutes `${PORT}` into the nginx template and starts supervisord.
The code tree is root-owned and read-only to the web user; only `uploads/` is writable.
`.env`, `.git/`, `tests/` and `docker/` are excluded from the image by `.dockerignore`.

### 8.2 Create the MySQL database first

Render's free plan has **no managed MySQL**, so the app needs an external database that
Render can reach over the internet. Any MySQL 8 / MariaDB 10.4+ instance works — an
Aiven free MySQL, a free host such as db4free.net or freesqldatabase.com, or the remote
MySQL of a hosting panel. Note the host, port, database name, user and password.

> Koodbook's PDO connection is plain TCP with no TLS parameters, so pick a provider that
> allows a non-TLS connection (most free MySQL hosts do), and prefer a host with an IPv4
> address in the same region as the Render service.

Import the schema from your own machine. `database.sql` begins with
`CREATE DATABASE socialhub` / `USE socialhub`, which will fail or point at the wrong
database on a hosted server, so strip those two statements:

```bash
grep -vE '^(CREATE DATABASE|USE )' database.sql \
  | mysql -h DB_HOST -P DB_PORT -u DB_USER -p DB_NAME
```

**Do not run `migrate.php` after importing `database.sql`.** That script applies the
single legacy `koodbook_mvp` upgrade (it renames and rebuilds `notifications`), which fails
on a current schema and leaves the database without that table. `database.sql` is already
the complete schema for a fresh install; use `migrate.php` only when updating a database
created by an older version of this project.

Check that these tables exist before moving on: `users`, `posts`, `conversations`,
`messages`, `ws_tokens`, `tag_follows`, `email_outbox`, `email_suppressions`.

#### 8.2.2 Using Railway (managed MySQL, recommended over freesqldatabase.com)

Railway.com provides a managed MySQL 8 database with a built-in data viewer, which
avoids the phpMyAdmin login problems and the MySQL 5.5 version caveat of
freesqldatabase.com. It also offers a free tier ($1/month credit, no credit card).

Advantages over freesqldatabase.com:
- **MySQL 8** — meets Koodbook's 5.7+ requirement; no FULLTEXT workarounds needed.
- **Built-in data viewer** — browse tables and run queries from the Railway dashboard;
  no separate phpMyAdmin login.
- **Persistent storage** — data survives restarts (backed by a Railway volume).
- **Can host the app too** — Railway can run the Docker container, so app + DB
  live on one platform with private networking (no egress cost).

Caveats:
- **Free tier is small**: $1/month credit covers roughly 100 MB RAM around the
  clock. A sleeping database wakes on the next connection (5–10 min inactivity).
- **Egress costs** when Render connects to Railway's TCP Proxy. If you host the
  app on Railway too, use private networking (no egress).
- **One project, up to 3 services** on the free plan.

Steps:

1. Sign up at `https://railway.com/` (GitHub login works; no credit card needed
   for the free tier).
2. Create a new project → **+ New** → **Database** → **MySQL**. Railway deploys a
   MySQL 8 instance from the official image.
3. Wait for the service to show **Active**. Railway creates these variables
   automatically: `MYSQLHOST`, `MYSQLPORT`, `MYSQLUSER`, `MYSQLPASSWORD`,
   `MYSQLDATABASE`, `MYSQL_URL`.
4. To connect from Render (external), you need a public TCP Proxy:
   - Open the MySQL service → **Settings** → **Networking** → **Public Networking** →
     **Generate Domain** (or "Add Public Access").
   - Railway creates a TCP Proxy and populates `MYSQL_PUBLIC_URL`.
   - Note the public host and port (e.g. `containers-us-west-xxx.railway.app:6543`).
5. Import the schema. Use the public connection details:
   ```bash
   grep -vE '^(CREATE DATABASE|USE )' database.sql \
     | mysql -h PUBLIC_HOST -P PUBLIC_PORT -u MYSQLUSER -p MYSQLDATABASE
   ```
   Or use Railway's built-in data viewer: open the MySQL service → **Data** tab →
   run the contents of `database.sql` (minus the CREATE DATABASE/USE lines).
6. Paste the same five values into Render's env vars (8.4):
   - `KOODBOOK_DB_HOST` = public host (e.g. `containers-us-west-xxx.railway.app`)
   - `KOODBOOK_DB_PORT` = public port (e.g. `6543`)
   - `KOODBOOK_DB_NAME` = `MYSQLDATABASE` value (usually `railway`)
   - `KOODBOOK_DB_USER` = `MYSQLUSER` value (usually `root`)
   - `KOODBOOK_DB_PASS` = `MYSQLPASSWORD` value
7. Verify the eight tables exist (use the Data tab or the mysql CLI).

If you also host the app on Railway (instead of Render):
- Add a new service → **Docker Image** → point at your GitHub repo (or use the
  Dockerfile). Railway auto-detects it.
- Use **private networking** to connect app → DB: set `KOODBOOK_DB_HOST` to the
  MySQL service's internal hostname (shown in the MySQL service's Variables tab as
  `MYSQLHOST`), and `KOODBOOK_DB_PORT` to `MYSQLPORT` (usually `3306`). No TCP
  Proxy or egress cost needed.
- Railway injects `PORT` automatically; the Dockerfile's `start.sh` already
  reads it.
- **Attach a volume** mounted at `/var/www/html/uploads` (service → **+ Volume**,
  mount path `/var/www/html/uploads`). Container disk is thrown away on every
  deploy, so without the volume each release deletes every avatar, post image
  and chat attachment. `start.sh` re-applies `www-data` ownership at boot because
  a fresh volume is mounted root-owned and PHP could not write to it otherwise.
  The boot log line `koodbook: uploads on <device>, <n> files` shows whether the
  volume is mounted (`overlay` means it is not).

#### 8.2.3 Using Aiven free MySQL (alternative)

Aiven offers a free MySQL tier (1 GB storage, 1 vCPU, 1 GB RAM) with a 30-day
trial that can be extended. It provides a managed MySQL with TLS support.
Setup is similar to Railway: create a service, note the connection details,
enable public access, import the schema, and set the env vars.

---

freesqldatabase.com gives a free MySQL database with remote access, which is enough for
testing Koodbook on Render. Expect the following before you start:

- **Tiny storage**: the free tier is ~5 MB. The schema itself is small (under 1 MB), but
  a busy site will fill it quickly. The paid tier ($21/year) raises it to 100 MB.
- **Weekly renewal**: a free database is kept alive only if you log in to the control
  panel at least once a week. Miss a week and the database (and its data) is dropped.
  Do not put anything you cannot lose here.
- **Version caveat**: the free servers have historically shipped MySQL 5.5. Koodbook's
  schema needs InnoDB `FULLTEXT` indexes, which require **MySQL 5.6+** (and the docs
  require 5.7+). Before importing, open phpMyAdmin on the freesqldatabase control
  panel and check **Server version** (it is shown on the phpMyAdmin home page).
  - If it is 5.6 or newer: import `database.sql` as shown above and you are done.
  - If it is 5.5: the import stops on the first `FULLTEXT KEY` line. Strip those two
    lines first, then import:
    ```bash
    grep -vE '^(CREATE DATABASE|USE )' database.sql \
      | sed '/FULLTEXT KEY/d' \
      | mysql -h DB_HOST -P DB_PORT -u DB_USER -p DB_NAME
    ```
    Search then degrades to `LIKE` scans (slower, but functional); everything else
    works. If search matters for your test, use a newer provider (db4free.net is
    usually MySQL 8) instead.
- **Non-default port**: freesqldatabase hands out a port number together with the host
  (e.g. `sql3.freesqldatabase.com` + `3306` or a custom port). Set `KOODBOOK_DB_PORT`
  to that number; leaving it unset defaults to 3306 and the connection will time out.
- **No TLS**: the free connection is plain TCP. Koodbook's PDO DSN has no TLS
  parameters, which matches.

Steps:

1. Register at `https://www.freesqldatabase.com/register/` with a real email address.
   The password is emailed to you; log in with it.
2. In the control panel, create a database. Note the host, port, database name,
   username and password shown (the database name is often your account/username).
3. Open phpMyAdmin from the control panel and check the server version (see above).
4. Import the schema from your own machine with the command above, substituting the
   real host/port/user/database. Do **not** run `migrate.php` afterwards.
5. Verify the eight tables listed above exist.
6. Paste the same five values into Render's environment variables (8.4).

### 8.3 Create the Render web service

1. Push this repository to GitHub. If the folder has no `.git` yet, create the repository
   once (`.gitignore` already excludes `.env`, the uploaded files under `uploads/` and the
   screenshots, so a plain `git add .` is safe):
   ```bash
   git init -b main
   git add .
   git commit -m "Koodbook: container deployment"
   git remote add origin https://github.com/<you>/koodbook.git
   git push -u origin main
   ```
   Create the empty GitHub repository first (no README, so the push is not rejected).
   Never `git add -f .env`.
2. In the Render dashboard: **New + → Web Service**, connect the repository.
3. **Language: Docker**, Branch: `main`, Dockerfile path: `./Dockerfile`, Root directory: empty.
4. Region: the one closest to your database. **Instance Type: Free**.
5. **Health Check Path: `/healthz`** (see 8.5 for what it does and does not prove).
6. Create the service. The first build takes several minutes; later deploys reuse the cache.

Do not add a start command: the image's `CMD ["/start.sh"]` is the entrypoint, and Render's
`PORT` is passed straight to nginx.

### 8.4 Environment variables

Set these under **Environment → Environment Variables** (they are injected at runtime, not
baked into the image):

| Variable | Example | Notes |
|---|---|---|
| `KOODBOOK_DB_HOST` | `sql3.freesqldatabase.com` | From 8.2 (host only, no `https://`) |
| `KOODBOOK_DB_PORT` | `3306` | Only if the provider uses a non-default port (freesqldatabase.com gives a port number). Defaults to 3306 |
| `KOODBOOK_DB_NAME` | `koodbook` | The database you imported into (often the username on freesqldatabase.com) |
| `KOODBOOK_DB_USER` | `avnadmin` | |
| `KOODBOOK_DB_PASS` | *(secret)* | |
| `KOODBOOK_APP_URL` | `https://koodbook.onrender.com` | **Required.** Absolute links, cookie `Secure` flag, and the socket's allowed origin |
| `KOODBOOK_WS_URL` | `wss://koodbook.onrender.com/ws` | **Required.** Full socket URL, see the warning below |
| `KOODBOOK_WS_ALLOWED_ORIGINS` | `koodbook.onrender.com` | Optional extra origins; **bare hostnames only** |
| `KOODBOOK_MAIL` | `smtp` | `log` writes mail to the container log instead |
| `KOODBOOK_SMTP_HOST` | `smtp-relay.brevo.com` | Section 6 |
| `KOODBOOK_SMTP_PORT` | `587` | |
| `KOODBOOK_SMTP_SECURE` | `tls` | |
| `KOODBOOK_SMTP_USER` / `KOODBOOK_SMTP_PASS` | | SMTP login / key |
| `KOODBOOK_BREVO_API_KEY` | | Brevo API key for `KOODBOOK_MAIL=brevo`; needed on hosts that block outbound SMTP (Railway Free/Trial/Hobby) |
| `KOODBOOK_MAIL_FROM` | `no-reply@koodbook.example` | Must be a verified sender |
| `KOODBOOK_MAIL_FROM_NAME` | `Koodbook` | |
| `KOODBOOK_TURN_URL` / `_USERNAME` / `_CREDENTIAL` | | Optional TURN relay for calls (7.4) |

Do **not** set `KOODBOOK_DEBUG` (it turns stack traces back on) and do **not** set `PORT`
(Render owns it). `WS_HOST` and `WS_PORT` already default to `127.0.0.1:8081` inside the
container, which is what the nginx proxy expects.

> **Set `KOODBOOK_WS_URL` explicitly.** The browser URL is built by `ws_url()`, which
> appends `WS_PORT` (8081) unless a full `KOODBOOK_WS_URL` overrides it. With only
> `KOODBOOK_WS_PATH=ws` the page would try `wss://host:8081/ws` and chat would stay
> offline. `KOODBOOK_WS_ALLOWED_ORIGINS` takes hostnames (`koodbook.onrender.com`), not
> URLs — `https://…` there never matches. `KOODBOOK_APP_URL`'s host is allowed
> automatically, and `localhost` stays allowed for local development.

Changing an environment variable redeploys the service. Values are visible to anyone who
can edit the service, so treat them as secrets.

### 8.5 Verify the deployment

Run these once the deploy says **Live**:

1. `https://<service>.onrender.com/healthz` returns `ok`. This is answered by nginx only:
   it proves the container started, **not** that PHP or MySQL work. PHP and database
   failures appear in **Logs** (look for `Database connection failed.`). PHP-FPM needs a
   few seconds longer than nginx, so the first page load after a deploy can briefly
   return a 502 — reload it before investigating.
2. The feed loads over HTTPS with no mixed-content or CSP errors in the browser console.
3. Register an account, then log in. With `KOODBOOK_MAIL=log` the verification link is
   written to the Render log, so you can verify without SMTP.
4. Open two browsers (or a normal and a private window) as two accounts, open a
   conversation and send a message: it should appear on the other side **without a
   reload**. Type in one window and watch for the typing indicator.
5. Press **Call** in that conversation — the URL is HTTPS, so `getUserMedia` is allowed.
   Calls connect directly (STUN) or fail behind symmetric NAT without TURN (7.4).
6. Upload a post image and a chat attachment; both should display. Attachments are only
   served through `chat_attachment.php`.
7. Confirm these return **403**: `/.env`, `/Dockerfile`, `/tests/run.php`,
   `/includes/functions.php`, `/database.sql`, `/uploads/chat/`.

### 8.6 Free-tier caveats

| Limit | Effect on Koodbook |
|---|---|
| Sleeps after ~15 min without traffic | First request after a sleep takes ~30–60 s; open sockets drop and chat reconnects on the next page load |
| Ephemeral filesystem | `uploads/` (avatars, post images, chat attachments) **is lost on every deploy or restart**. Attach a paid Render disk mounted at `/var/www/html/uploads` if the data must survive |
| 512 MB RAM, 0.1 CPU | The image sets `pm.max_children = 4` for this; large uploads and image resizing are slow |
| No shell on the free plan | Run `migrate.php` from your own machine (8.2); use **Logs** for diagnostics |
| One instance only | The socket server keeps its clients in memory, so do not scale the service to several instances without sticky sessions |
| Monthly build/instance minutes | Repeated redeploys burn the free allowance |
| External database required | Add its latency to every page; Render cannot reach a database on your laptop |

For anything you keep, move to the VPS path in section 7 or a paid Render instance with a
disk.

### 8.7 Render troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| Build fails at `docker-php-ext-install` | Out of build memory | Retry the build; Render's builder is not configurable on free |
| Deploy stuck / health check fails | nginx never bound `$PORT` | Check the deploy log for `nginx: [emerg]`; `start.sh` runs `nginx -t` and fails loudly |
| `Database connection failed.` | Wrong `KOODBOOK_DB_*`, or the DB host blocks Render's IPs | Test the credentials from your machine with `mysql -h …`; check the provider's allowlist |
| Login works locally but not on Render | The database you imported into is not the one `KOODBOOK_DB_NAME` points at | Re-check 8.2 |
| Chat stays offline, `/ws` 502 | `KOODBOOK_WS_URL` missing or pointing at port 8081 | Set `wss://<service>.onrender.com/ws` (8.4) |
| Socket rejects the origin (403 on handshake) | `KOODBOOK_WS_ALLOWED_ORIGINS` contains a URL instead of a hostname | Use `koodbook.onrender.com` |
| Uploaded images disappear | Ephemeral disk after a restart | 8.6 |

---

## 9. Cron jobs (production)

| Job | Schedule | Purpose |
|---|---|---|
| `php retry_email_queue.php` | every 5 min | Retry transiently failed mail |
| `php send_email_digests.php` | daily 07:00 | Daily activity digest |
| `php cleanup_uploads.php --apply` | weekly | Remove orphaned uploads |

Always set `KOODBOOK_APP_URL` before running these, or their links will be wrong.

---

## 10. Post-deploy checklist

- [ ] `https://koodbook.example/` loads with no mixed-content warnings
- [ ] Register a test account; verification email arrives and the link verifies it
- [ ] Password reset email arrives and the reset flow works
- [ ] Upload a post image; it is served from `uploads/` with correct content type
- [ ] Create a question, post an answer, accept it
- [ ] Chat: send a direct message and a group message (VPS only for instant delivery)
- [ ] Audio/video call connects between two accounts (VPS + TURN)
- [ ] `KOODBOOK_DEBUG` is unset; `display_errors` is off; errors appear only in the log
- [ ] `.env`, `.git/`, `database.sql` are not reachable over HTTP (403)
- [ ] `migrate.php` returns 403 over HTTP
- [ ] HTTPS redirect is enabled at the host / vhost

---

## 11. Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| "Database connection failed" | Wrong `KOODBOOK_DB_*` values | Check `.htaccess` SetEnv / `config.php` edits and DB host prefix |
| Verification email never arrives | SMTP not configured or From unverified | Check error log for `535`/`553`; verify domain in Brevo |
| Images 403 after upload | `uploads/` not writable or `.htaccess` missing | chmod 755/775; re-upload `.htaccess` |
| Theme flashes light on load | `assets/theme-init.js` not uploaded | Re-upload `assets/`; check CSP in browser console |
| Chat never updates live | No WebSocket daemon (InfinityFree) | Use VPS path, or accept HTTP-only messaging |
| Mixed-content blocked on socket | `ws://` from an `https://` page | Terminate TLS on the socket (section 7.3) |
| Call fails to connect | Symmetric NAT, no TURN | Configure `KOODBOOK_TURN_*` |
| 500 on every page | PHP version too old or missing extension | Set PHP 8.1+ and enable `pdo_mysql`, `gd`, `mbstring` |

---

## 12. Security notes for the live site

- Keep `.env` in `htdocs/` only because `.htaccess` denies it; never link to it.
- Set `KOODBOOK_DEBUG` unset (or `0`) so stack traces are not shown.
- Serve over HTTPS only; the `Secure` cookie flag and HSTS follow automatically.
- Rotate the database password and SMTP key if they were ever committed or shared.
- Run `php migrate.php` only from the shell or a one-time cron job, never from a browser.
- Keep `uploads/` non-executable (the bundled `uploads/.htaccess` already does this).

EOF
echo "written"; wc -l Deploy.md