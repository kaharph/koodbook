<?php
declare(strict_types=1);

/**
 * Outgoing email for Koodbook.
 *
 * The transport is chosen by KOODBOOK_MAIL (see config.php and docs/email.md):
 *   smtp - send through an SMTP relay (use this outside local development)
 *   mail - hand the message to PHP's mail()
 *   log  - append to a temp file (local development, the default)
 */

/** Where development email is written. Never placed inside the web root. */
function mail_log_path(): string
{
    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'koodbook-mail.log';
}

/** Why the last send_app_mail() call failed, or null when it succeeded. */
function mail_last_failure(): ?array
{
    $failure = $GLOBALS['mail_last_failure'] ?? null;
    return is_array($failure) ? $failure : null;
}

/**
 * Record why a send failed. $permanent marks failures a retry cannot fix (5xx
 * on the recipient or the message): those suppress the address instead of
 * queueing another attempt.
 */
function mail_note_failure(string $message, bool $permanent = false): void
{
    $GLOBALS['mail_last_failure'] = ['error' => $message, 'permanent' => $permanent];
}

/** Header lines as clean single-line values, ready for SMTP or mail(). */
function mail_clean_headers(array $headers): array
{
    $clean = [];
    foreach ($headers as $header) {
        $header = trim((string)preg_replace('/[\r\n]+/', ' ', (string)$header));
        if ($header !== '' && str_contains($header, ':')) $clean[] = $header;
    }
    return $clean;
}

/**
 * Send a plain-text transactional email. Failures are logged, never thrown.
 * Suppressed addresses are skipped, permanent failures suppress the address,
 * and transient failures are queued for retry by retry_email_queue.php.
 */
function send_app_mail(string $to, string $subject, string $body, array $headers = []): bool
{
    $GLOBALS['mail_last_failure'] = null;
    $to = trim($to);
    $pdo = $GLOBALS['pdo'] ?? null;
    $database = $pdo instanceof PDO && function_exists('email_address_suppressed');

    if ($database && email_address_suppressed($pdo, $to)) {
        error_log('Koodbook mail: skipped a suppressed address.');
        return false;
    }

    $headers = mail_clean_headers($headers);
    $sent = match (MAIL_TRANSPORT) {
        'smtp' => smtp_send_mail($to, $subject, $body, $headers),
        'mail' => php_mail_send($to, $subject, $body, $headers),
        default => mail_write_log($to, $subject, $body),
    };
    if ($sent) return true;

    $failure = mail_last_failure() ?? ['error' => 'Unknown delivery failure.', 'permanent' => false];
    error_log('Koodbook mail: ' . $to . ' failed: ' . $failure['error']);
    if (!$database || !function_exists('email_queue_add') || !empty($GLOBALS['email_outbox_draining'])) return false;

    if ($failure['permanent']) {
        suppress_email_address($pdo, $to, $failure['error']);
    } else {
        email_queue_add($pdo, $to, $subject, $body, $headers, $failure['error']);
    }
    return false;
}

/** Development transport: append the message to a log file. */
function mail_write_log(string $to, string $subject, string $body): bool
{
    $entry = '[' . date('c') . "]\nTo: {$to}\nSubject: {$subject}\n\n{$body}\n\n---\n";
    $written = file_put_contents(mail_log_path(), $entry, FILE_APPEND | LOCK_EX) !== false;
    if (!$written) mail_note_failure('could not append to the development mail log');
    return $written;
}

/** Delegate to the server's sendmail binary through PHP mail(). */
function php_mail_send(string $to, string $subject, string $body, array $headers = []): bool
{
    $from = mail_from_address();
    $name = mail_header_value(MAIL_FROM_NAME);
    $lines = array_merge([
        'From: ' . ($name !== '' ? $name . ' ' : '') . '<' . $from . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
    ], mail_clean_headers($headers));
    $sent = @mail($to, mail_header_value($subject), $body, implode("\r\n", $lines));
    if (!$sent) mail_note_failure('PHP mail() rejected the message');
    return $sent;
}

/** Sender address, falling back to a local placeholder when misconfigured. */
function mail_from_address(): string
{
    // Accept "Name <address>" as well as a bare address, so a display name
    // mistakenly put in KOODBOOK_MAIL_FROM cannot silently become no-reply@localhost.
    $value = trim(MAIL_FROM);
    if (preg_match('/<([^<>\s]+)>/', $value, $match)) $value = trim($match[1]);
    return filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : 'no-reply@localhost';
}

/** Single-line header value, MIME-encoded when it contains non-ASCII text. */
function mail_header_value(string $value): string
{
    $value = trim((string)preg_replace('/[\r\n]+/', ' ', $value));
    return preg_match('/[\x80-\xFF]/', $value) ? '=?UTF-8?B?' . base64_encode($value) . '?=' : $value;
}

/**
 * Build the DATA payload for one plain-text message. The body is base64
 * encoded so UTF-8 text and long lines need no dot-stuffing. Extra headers
 * carry List-Unsubscribe for activity mail.
 */
function smtp_build_message(string $to, string $subject, string $body, array $headers = []): string
{
    $host = MAIL_HOST !== '' ? MAIL_HOST : 'localhost';
    $fromName = mail_header_value(MAIL_FROM_NAME);
    $lines = [
        'Date: ' . date('r'),
        'From: ' . ($fromName !== '' ? $fromName . ' ' : '') . '<' . mail_from_address() . '>',
        'To: <' . trim((string)preg_replace('/[\r\n]+/', '', $to)) . '>',
        'Subject: ' . mail_header_value($subject),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $host . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
    ];
    return implode("\r\n", array_merge($lines, mail_clean_headers($headers))) . "\r\n\r\n"
        . rtrim(chunk_split(base64_encode($body), 76, "\r\n"), "\r\n");
}

/** Connect to the configured relay and deliver one message. */
function smtp_send_mail(string $to, string $subject, string $body, array $headers = []): bool
{
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        mail_note_failure('refusing to send to an invalid address', true);
        return false;
    }
    if (MAIL_HOST === '') {
        mail_note_failure('KOODBOOK_SMTP_HOST is not set, so no message was sent');
        return false;
    }

    $secure = in_array(MAIL_SECURE, ['tls', 'ssl', 'none'], true) ? MAIL_SECURE : 'tls';
    $port = MAIL_PORT > 0 ? MAIL_PORT : ($secure === 'ssl' ? 465 : 587);
    $endpoint = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . MAIL_HOST . ':' . $port;
    $context = stream_context_create(['ssl' => ['SNI_enabled' => true, 'peer_name' => MAIL_HOST]]);
    $socket = @stream_socket_client($endpoint, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) {
        mail_note_failure('could not connect to ' . $endpoint . ' (' . $errstr . ')');
        return false;
    }
    stream_set_timeout($socket, 15);

    try {
        smtp_expect_response($socket, [220], 'greeting');
        try {
            smtp_command($socket, 'EHLO ' . smtp_client_name(), [250], 'EHLO');
        } catch (RuntimeException $e) {
            smtp_command($socket, 'HELO ' . smtp_client_name(), [250], 'HELO');
        }
        if ($secure === 'tls') {
            smtp_command($socket, 'STARTTLS', [220], 'STARTTLS');
            if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('STARTTLS negotiation failed.');
            }
            smtp_command($socket, 'EHLO ' . smtp_client_name(), [250], 'EHLO after STARTTLS');
        }
        if (MAIL_USER !== '') {
            smtp_command($socket, 'AUTH LOGIN', [334], 'AUTH LOGIN');
            smtp_command($socket, base64_encode(MAIL_USER), [334], 'AUTH username');
            smtp_command($socket, base64_encode(MAIL_PASS), [235], 'AUTH password');
        }
        smtp_command($socket, 'MAIL FROM:<' . mail_from_address() . '>', [250], 'MAIL FROM');
        smtp_command($socket, 'RCPT TO:<' . $to . '>', [250, 251], 'RCPT TO');
        smtp_command($socket, 'DATA', [354], 'DATA');
        if (@fwrite($socket, smtp_build_message($to, $subject, $body, $headers) . "\r\n.\r\n") === false) {
            throw new RuntimeException('SMTP write failed while sending the message body.');
        }
        smtp_expect_response($socket, [250], 'message body');
        @fwrite($socket, "QUIT\r\n");
        return true;
    } catch (Throwable $e) {
        if (mail_last_failure() === null) mail_note_failure($e->getMessage());
        return false;
    } finally {
        @fclose($socket);
    }
}

/** Name announced in EHLO/HELO. */
function smtp_client_name(): string
{
    $name = (string)preg_replace('/[^A-Za-z0-9.-]/', '', (string)(gethostname() ?: ''));
    return $name !== '' ? $name : 'localhost';
}

/** Read one (possibly multi-line) SMTP reply; returns [code, text]. */
function smtp_read_response($socket): array
{
    $text = [];
    $code = 0;
    while (true) {
        $line = fgets($socket, 1024);
        if ($line === false) throw new RuntimeException('SMTP connection closed unexpectedly.');
        $line = rtrim($line, "\r\n");
        if (strlen($line) < 3) continue;
        $code = (int)substr($line, 0, 3);
        $text[] = (string)substr($line, 4);
        if (strlen($line) < 4 || $line[3] !== '-') break;
    }
    return [$code, implode(' ', $text)];
}

/** Read a reply and fail unless its code is one of the expected ones. */
function smtp_expect_response($socket, array $expected, string $stage): string
{
    [$code, $text] = smtp_read_response($socket);
    if (!in_array($code, $expected, true)) {
        // A 5xx while naming the recipient or handing over the message means the
        // address or the content itself was refused; other 5xx are relay-level.
        $permanent = $code >= 500 && $code < 600 && in_array($stage, ['RCPT TO', 'message body'], true);
        mail_note_failure('SMTP ' . $stage . ' failed: ' . $code . ' ' . $text, $permanent);
        throw new RuntimeException('SMTP ' . $stage . ' failed: ' . $code . ' ' . $text);
    }
    return $text;
}

/** Send one command and read its reply. */
function smtp_command($socket, string $command, array $expected, string $stage): string
{
    if (@fwrite($socket, $command . "\r\n") === false) {
        throw new RuntimeException('SMTP write failed during ' . $stage . '.');
    }
    return smtp_expect_response($socket, $expected, $stage);
}
