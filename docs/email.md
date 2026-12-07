# Outgoing email

Koodbook sends account verification and password-reset messages through
`send_app_mail()` in `includes/mail.php`. The transport is chosen by the
`KOODBOOK_MAIL` environment variable:

| `KOODBOOK_MAIL` | What happens |
|-----------------|--------------|
| `log` (default) | Messages are appended to `sys_get_temp_dir()/koodbook-mail.log`. Nothing leaves the machine. |
| `brevo` | Messages are POSTed to Brevo's HTTPS API on port 443. Use this where outbound SMTP is blocked (Railway Free/Trial/Hobby). |
| `smtp` | Messages are delivered through the SMTP relay configured below. Requires outbound 587/465. |
| `mail` | Messages are handed to PHP's `mail()`, which relies on the server's sendmail binary. |

## Environment variables

Environment variables are read from the process environment, from `$_SERVER`
when the web server sets them (for example Apache `SetEnv`), or from the
project `.env` file described below. Real environment variables win over
`.env`. The file is a dotfile, so `.htaccess` denies web access to it.

`.env` holds one `KEY=VALUE` per line. Copy `.env.example` to `.env` and fill
in the blanks; changes take effect on the next request.

| Variable | Required | Default | Meaning |
|----------|----------|---------|---------|
| `KOODBOOK_MAIL` | yes, in production | `log` | Transport: `smtp`, `mail` or `log`. |
| `KOODBOOK_SMTP_HOST` | for `smtp` | — | Relay hostname, e.g. `smtp.postmarkapp.com`. Without it no message is sent and the failure is written to the PHP error log. |
| `KOODBOOK_SMTP_PORT` | no | `587` | Relay port. Use `465` with `KOODBOOK_SMTP_SECURE=ssl`. |
| `KOODBOOK_SMTP_USER` | for authenticated relays | — | SMTP username (often the API key for hosted relays). Leave empty for an unauthenticated local relay. |
| `KOODBOOK_SMTP_PASS` | for authenticated relays | — | SMTP password or API key. |
| `KOODBOOK_SMTP_SECURE` | no | `tls` | `tls` = STARTTLS on the plain port, `ssl` = implicit TLS, `none` = plain text (local Mailpit/MailHog only). |
| `KOODBOOK_MAIL_FROM` | yes, in production | `no-reply@localhost` | Envelope/header sender. Must be an address the provider has verified, and normally on a domain with SPF and DKIM records. |
| `KOODBOOK_MAIL_FROM_NAME` | no | `Koodbook` | Display name used in the `From:` header. |
| `KOODBOOK_BREVO_API_KEY` | for `brevo` | — | Brevo **API key** (not the SMTP key), sent as the `api-key` header to `api.brevo.com/v3/smtp/email`. Without it no message is sent and the failure is logged. |
| `KOODBOOK_APP_URL` | for cron | — | Public origin, e.g. `https://koodbook.example.com`. Unsubscribe and notification links are absolute; a scheduled job has no request host, so set this wherever digests or retries run. |

## Enabling SMTP

1. Pick an SMTP relay and verify your sending domain with it.
2. Export the variables for the PHP process. On a VPS or container:

   ```bash
   export KOODBOOK_MAIL=smtp
   export KOODBOOK_SMTP_HOST=smtp.postmarkapp.com
   export KOODBOOK_SMTP_PORT=587
   export KOODBOOK_SMTP_USER=your-smtp-user
   export KOODBOOK_SMTP_PASS=your-smtp-password
   export KOODBOOK_SMTP_SECURE=tls
   export KOODBOOK_MAIL_FROM=no-reply@your-domain.example
   ```

   With Apache, put the same names in the VirtualHost or a `.htaccess` file
   (`SetEnv KOODBOOK_MAIL smtp`, and so on). With PHP-FPM, `env[...]` entries in
   the pool configuration work as well.
3. Register a test account and confirm the verification email arrives, then use
   `Forgot password?` on the login page.

If a message cannot be delivered, `smtp_send_mail()` logs the SMTP stage and
response to the PHP error log and returns `false`. It never throws, so account
flows still complete; a user who did not receive the message can request
another from the verification banner or the forgot-password page.

## Bounces, retries and unsubscribe

Activity email carries `List-Unsubscribe` and `List-Unsubscribe-Post` headers
(RFC 8058), so a mailbox provider can offer one-click opt-out; the same signed
URL is printed in the body. The `k=digest` variant turns off the daily digest.

A **permanent** failure (a 5xx while naming the recipient or handing over the
message) stores the address in `email_suppressions` and nothing is sent there
again. A **transient** failure (connection error, 4xx) is written to
`email_outbox` and retried by a scheduled job:

```bash
php retry_email_queue.php     # every few minutes from cron or Task Scheduler
```

Each message is attempted up to five times with exponential backoff (5m, 10m,
20m, 40m). Inspect or clear suppressions in the database:

```sql
SELECT * FROM email_suppressions;
DELETE FROM email_suppressions WHERE address = 'person@example.com';
```

Run `php send_email_digests.php` and `php retry_email_queue.php` on a schedule;
set `KOODBOOK_APP_URL` first so their links are absolute.

## Brevo

Brevo's SMTP relay works without any code changes:

```ini
KOODBOOK_MAIL=smtp
KOODBOOK_SMTP_HOST=smtp-relay.brevo.com
KOODBOOK_SMTP_PORT=587
KOODBOOK_SMTP_SECURE=tls
KOODBOOK_SMTP_USER=your-brevo-login@example.com
KOODBOOK_SMTP_PASS=your-brevo-smtp-key
KOODBOOK_MAIL_FROM=no-reply@your-verified-domain.example
```

1. In Brevo open **SMTP & API → SMTP** and create an SMTP key. The key is the
   password; the username is the email address you log in to Brevo with.
2. Add and verify the sender address (or the whole domain, with SPF and DKIM)
   under **Senders & Domains**. `KOODBOOK_MAIL_FROM` must be one of them, or
   Brevo rejects the message with `553`.
3. Put those values in `.env`, then request a password reset or register a test
   account. Brevo's **Transactional → Logs** page shows accepted and rejected
   messages.

Common failures: `535` means a wrong SMTP key or username, `553` means the From
address is not verified, and a connect timeout means port 587 is blocked by a
local firewall. The transport logs the failing SMTP stage to the PHP error log.

### Brevo over HTTPS (`KOODBOOK_MAIL=brevo`)

Railway (and some other hosts) block outbound TCP on 25/465/587 unless the
workspace is on a plan that allows SMTP. The `brevo` transport avoids the
problem entirely: it calls `https://api.brevo.com/v3/smtp/email` over 443.

```ini
KOODBOOK_MAIL=brevo
KOODBOOK_BREVO_API_KEY=xkeysib-…
KOODBOOK_MAIL_FROM=no-reply@your-verified-domain.example
KOODBOOK_MAIL_FROM_NAME=Koodbook
```

1. In Brevo open **SMTP & API → API Keys → Create a new API key**. This is a
different value from the SMTP key; the SMTP host/port/user/pass variables are
unused by this transport and can stay empty.
2. The key goes in the `api-key` header, never in the page: set it as an
environment variable (Railway → Variables, or `.env` locally).
3. `KOODBOOK_MAIL_FROM` must still be a verified sender, or Brevo answers
`400` with `sender not valid`.

The response code decides the outcome: `2xx` is a delivery hand-off, `401`/`403`
means a rejected key, and `400` usually names an invalid sender or recipient.
API failures are always treated as transient, so the message is queued in
`email_outbox` instead of the address being suppressed. The Docker image runs
`retry_email_queue.php` every five minutes, which drains that queue.

## Local development

Leave every variable unset. Messages are written to the mail log, and
`php tests/run.php` reads the verification and reset tokens from that same file.
