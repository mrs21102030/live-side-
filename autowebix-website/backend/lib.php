<?php
// AutoWebix backend core library: DB (PDO), sessions, JSON, CSRF, throttle, mail.

declare(strict_types=1);

function rs_config(): array {
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/config.php';
    }
    return $cfg;
}

function rs_is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    // Behind a TLS-terminating proxy (e.g. Cloudflare) HTTPS arrives via this
    // header. It only ever makes the cookie stricter (Secure), never weaker.
    $proto = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    return $proto === 'https' || str_starts_with($proto, 'https,');
}

function rs_session_start(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => rs_is_https(),
    ]);
    session_start();
}

// Call after setting $_SESSION['uid'] (login/register) and after privilege
// changes (password change): new session id + fresh CSRF token bound to the user.
function rs_regenerate_session(): void {
    rs_session_start();
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
    $_SESSION['csrf_uid'] = $_SESSION['uid'] ?? null;
}

function rs_client_ip(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip !== '' ? substr($ip, 0, 64) : 'unknown';
}

function rs_db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $cfg = rs_config();
    if (empty($cfg['installed'])) {
        rs_json(['ok' => false, 'error' => 'Backend not installed yet. Open /backend/install.php to set up.'], 503);
    }
    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    try {
        if (($cfg['db_driver'] ?? 'mysql') === 'sqlite') {
            $pdo = new PDO('sqlite:' . $cfg['db_sqlite_path'], null, null, $opts);
            $pdo->exec('PRAGMA foreign_keys = ON');
        } else {
            $dsn = 'mysql:host=' . $cfg['db_host'] . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4';
            $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], $opts);
        }
    } catch (PDOException $e) {
        rs_json(['ok' => false, 'error' => 'Database connection failed. Check backend/config.php.'], 500);
    }
    return $pdo;
}

function rs_json(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    // API responses are per-session data: never store them in any cache
    // (browser, proxy, or service worker).
    header('Cache-Control: no-store, private');
    header('Pragma: no-cache');
    echo json_encode($data);
    exit;
}

function rs_input(): array {
    $raw = file_get_contents('php://input');
    if ($raw !== false && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) return $decoded;
    }
    return $_POST;
}

// The CSRF token is bound to the logged-in user id: whenever the session's
// uid changes (login, register, Google sign-in, logout), the token rotates
// automatically, so a pre-login token can never be replayed after sign-in.
function rs_csrf_sync(): void {
    rs_session_start();
    $uid = $_SESSION['uid'] ?? null;
    if (empty($_SESSION['csrf']) || (($_SESSION['csrf_uid'] ?? null) !== $uid)) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        $_SESSION['csrf_uid'] = $uid;
    }
}

function rs_csrf_token(): string {
    rs_csrf_sync();
    return $_SESSION['csrf'];
}

function rs_csrf_check(array $in): void {
    rs_csrf_sync();
    $token = $in['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
        rs_json(['ok' => false, 'error' => 'Security token expired. Please refresh the page and try again.'], 419);
    }
}

function rs_ensure_rate_limits_table(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $driver = (string)(rs_config()['db_driver'] ?? 'mysql');
    try {
        if ($driver === 'sqlite') {
            $db->exec('CREATE TABLE IF NOT EXISTS rate_limits (id INTEGER PRIMARY KEY AUTOINCREMENT, bucket_key TEXT NOT NULL, hit_at INTEGER NOT NULL)');
            $db->exec('CREATE INDEX IF NOT EXISTS idx_rate_limits_key ON rate_limits (bucket_key, hit_at)');
        } else {
            $db->exec('CREATE TABLE IF NOT EXISTS rate_limits (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, bucket_key CHAR(64) NOT NULL, hit_at INT UNSIGNED NOT NULL, INDEX idx_rate_limits_key (bucket_key, hit_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
    } catch (Throwable $e) { /* schema.sql/install.php also create it; throttle falls back to session counting */ }
}

function rs_throttle(string $bucket, int $maxHits, int $windowSec): void {
    $now = time();
    // DB-backed per-IP limit: survives cookie/session rotation, unlike a
    // purely session-based counter. Falls back to session counting when the
    // backend is not installed or the table cannot be created.
    try {
        $cfg = rs_config();
        if (!empty($cfg['installed'])) {
            $db = rs_db();
            rs_ensure_rate_limits_table($db);
            $key = hash('sha256', $bucket . '|' . rs_client_ip());
            $stmt = $db->prepare('SELECT COUNT(*) FROM rate_limits WHERE bucket_key = ? AND hit_at > ?');
            $stmt->execute([$key, $now - $windowSec]);
            if ((int)$stmt->fetchColumn() >= $maxHits) {
                rs_json(['ok' => false, 'error' => 'Too many attempts. Please wait a little and try again.'], 429);
            }
            $ins = $db->prepare('INSERT INTO rate_limits (bucket_key, hit_at) VALUES (?, ?)');
            $ins->execute([$key, $now]);
            if (random_int(1, 50) === 1) {
                $del = $db->prepare('DELETE FROM rate_limits WHERE hit_at < ?');
                $del->execute([$now - 86400]);
            }
            return;
        }
    } catch (Throwable $e) { /* fall through to session throttle */ }
    rs_session_start();
    $key = 'thr_' . $bucket;
    $hits = $_SESSION[$key] ?? [];
    $hits = array_values(array_filter($hits, fn($t) => $t > $now - $windowSec));
    if (count($hits) >= $maxHits) {
        rs_json(['ok' => false, 'error' => 'Too many attempts. Please wait a little and try again.'], 429);
    }
    $hits[] = $now;
    $_SESSION[$key] = $hits;
}

/* ---------------- Login brute-force protection (per email + IP) ----------------
   5 failed attempts within 10 minutes locks that email+IP pair until
   5 minutes after the last failure. Blocked attempts are not recorded, so
   the lock always expires on its own; a successful sign-in clears the
   counter for the email. Timestamps are unix epochs: portable MySQL/SQLite. */

function rs_ensure_login_attempts_table(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $driver = (string)(rs_config()['db_driver'] ?? 'mysql');
    try {
        if ($driver === 'sqlite') {
            $db->exec('CREATE TABLE IF NOT EXISTS login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, ip TEXT NOT NULL, attempted_at INTEGER NOT NULL)');
            $db->exec('CREATE INDEX IF NOT EXISTS idx_login_attempts_email_ip ON login_attempts (email, ip, attempted_at)');
        } else {
            $db->exec('CREATE TABLE IF NOT EXISTS login_attempts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL, ip VARCHAR(64) NOT NULL, attempted_at INT UNSIGNED NOT NULL, INDEX idx_login_attempts_email_ip (email, ip, attempted_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
    } catch (Throwable $e) { /* schema.sql/install.php also create it */ }
}

function rs_login_throttle_check(string $email): void {
    try {
        $db = rs_db();
        rs_ensure_login_attempts_table($db);
        $now = time();
        $stmt = $db->prepare('SELECT COUNT(*) AS c, MAX(attempted_at) AS last_at FROM login_attempts WHERE email = ? AND ip = ? AND attempted_at > ?');
        $stmt->execute([$email, rs_client_ip(), $now - 600]);
        $row = $stmt->fetch();
        $count = (int)($row['c'] ?? 0);
        $last = (int)($row['last_at'] ?? 0);
        if ($count >= 5 && $last > $now - 300) {
            $wait = max(1, $last + 300 - $now);
            $mins = (int)ceil($wait / 60);
            rs_json(['ok' => false, 'error' => "Too many failed sign-in attempts. Please wait {$mins} minute(s) and try again.", 'code' => 'login_locked', 'retry_after' => $wait], 429);
        }
    } catch (Throwable $e) { /* never lock everyone out because of a throttle-table hiccup */ }
}

function rs_login_record_failure(string $email): void {
    try {
        $db = rs_db();
        rs_ensure_login_attempts_table($db);
        $stmt = $db->prepare('INSERT INTO login_attempts (email, ip, attempted_at) VALUES (?, ?, ?)');
        $stmt->execute([$email, rs_client_ip(), time()]);
        $del = $db->prepare('DELETE FROM login_attempts WHERE attempted_at < ?');
        $del->execute([time() - 86400]);
    } catch (Throwable $e) { /* best effort */ }
}

function rs_login_clear_failures(string $email): void {
    try {
        $db = rs_db();
        rs_ensure_login_attempts_table($db);
        $stmt = $db->prepare('DELETE FROM login_attempts WHERE email = ?');
        $stmt->execute([$email]);
    } catch (Throwable $e) { /* best effort */ }
}

function rs_clean(string $v, int $maxLen): string {
    $v = trim($v);
    if (function_exists('mb_strlen')) {
        if (mb_strlen($v) > $maxLen) $v = mb_substr($v, 0, $maxLen);
    } elseif (strlen($v) > $maxLen) {
        $v = substr($v, 0, $maxLen);
    }
    return $v;
}

function rs_valid_email(string $email): bool {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strlen($email) <= 190;
}

// Emails are stored and compared lowercased everywhere (accounts, leads,
// Google linking), so "A@x.com" and "a@x.com" are always the same identity
// even on case-sensitive stores (SQLite UNIQUE is case-sensitive).
function rs_normalize_email(string $v): string {
    return strtolower(rs_clean($v, 190));
}

function rs_valid_phone(string $phone): bool {
    return $phone === '' || preg_match('/^[+0-9][0-9\s()\-]{4,39}$/', $phone) === 1;
}

function rs_current_user(): ?array {
    rs_session_start();
    if (empty($_SESSION['uid'])) return null;
    $db = rs_db();
    rs_ensure_auth_columns($db);
    rs_ensure_dataflow_schema($db);
    $stmt = $db->prepare('SELECT id, name, email, phone, company, city, role, status, session_version, created_at FROM users WHERE id = ?');
    $stmt->execute([(int)$_SESSION['uid']]);
    $user = $stmt->fetch();
    if (!$user || rs_user_is_disabled($user)) {
        // Deleted or disabled account: end the session identity immediately.
        unset($_SESSION['uid']);
        return null;
    }
    // Password reset bumps session_version: older sessions stop working.
    if ((int)($_SESSION['sv'] ?? 0) !== (int)($user['session_version'] ?? 0)) {
        unset($_SESSION['uid'], $_SESSION['sv']);
        return null;
    }
    unset($user['status'], $user['session_version']);
    return $user;
}

// Start an authenticated session for a user row (sets uid + session version).
function rs_login_session(array $user): void {
    rs_session_start();
    $_SESSION['uid'] = (int)$user['id'];
    $_SESSION['sv'] = (int)($user['session_version'] ?? 0);
    rs_regenerate_session();
}

// Issue a fresh email-verification token (invalidates any previous one)
// and send the verification email. Returns true when the mail was accepted
// by the local mailer.
function rs_send_verification_email(PDO $db, array $user): bool {
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $expires = date('Y-m-d H:i:s', time() + 86400);
    $stmt = $db->prepare('UPDATE users SET verify_token_hash = ?, verify_expires_at = ?, verify_sent_at = CURRENT_TIMESTAMP WHERE id = ?');
    $stmt->execute([$hash, $expires, (int)$user['id']]);
    $link = rs_site_url() . '/verify-email?token=' . $token;
    $name = htmlspecialchars((string)$user['name'], ENT_QUOTES, 'UTF-8');
    $text = "Hello {$user['name']},\n\nWelcome to AutoWebix! Please verify your email address to activate your account and open your client dashboard:\n\n{$link}\n\nThis link works once and expires in 24 hours. If you did not create an AutoWebix account, please ignore this email.\n\n— AutoWebix Team\nWebsites, Business Software & AI Automation\nMultan, Pakistan · info@autowebix.com · WhatsApp +92 307 7445897";
    $html = rs_mail_template(
        'Verify your email address',
        "Hello {$name},<br><br>Welcome to AutoWebix. Please confirm this email address to activate your account and open your client dashboard.",
        'Verify My Email',
        $link,
        'This link works once and expires in 24 hours. If you did not create an AutoWebix account, please ignore this email.'
    );
    return rs_send_mail((string)$user['email'], 'Verify your AutoWebix account', $text, $html);
}

// Android app separation: the Admin/Client TWA apps set a first-party
// aw_app_mode cookie (see assets/js/app-mode.js). Normal browser tabs
// never carry it — the guard clears it outside app contexts — so an
// empty return means ordinary browser use with no app restrictions.
function rs_app_mode(): string {
    $m = strtolower(trim((string)($_COOKIE['aw_app_mode'] ?? '')));
    return ($m === 'admin' || $m === 'client') ? $m : '';
}

function rs_require_user(): array {
    $user = rs_current_user();
    if (!$user) rs_json(['ok' => false, 'error' => 'Please log in first.'], 401);
    return $user;
}

// Client-area guard: an admin session must never use the client API or
// dashboard; it is sent to the admin dashboard instead. In the Admin app
// (aw_app_mode=admin) the client area is closed entirely, even to a
// client session carried over from the browser.
function rs_require_client(): array {
    $user = rs_require_user();
    if (($user['role'] ?? '') === 'admin') {
        rs_json(['ok' => false, 'error' => 'Admin accounts use the admin dashboard.', 'code' => 'admin_session', 'redirect' => 'admin-dashboard.html'], 403);
    }
    if (rs_app_mode() === 'admin') {
        rs_json(['ok' => false, 'error' => 'This account cannot be used in this app.', 'code' => 'app_mode', 'redirect' => '/admin'], 403);
    }
    return $user;
}

function rs_require_admin(): array {
    $user = rs_require_user();
    if (($user['role'] ?? '') !== 'admin') rs_json(['ok' => false, 'error' => 'Admin access required.'], 403);
    // Client app: the admin area is closed entirely, even to an admin
    // session carried over from the browser.
    if (rs_app_mode() === 'client') {
        rs_json(['ok' => false, 'error' => 'This account cannot be used in this app.', 'code' => 'app_mode', 'redirect' => '/login'], 403);
    }
    return $user;
}

function rs_site_url(): string {
    $cfg = rs_config();
    $u = trim((string)($cfg['site_url'] ?? ''));
    if ($u !== '' && preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?$#', $u) === 1) return rtrim($u, '/');
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (preg_match('/^[a-z0-9.\-]+(:\d+)?$/', $host) !== 1) $host = 'autowebix.com';
    return (rs_is_https() ? 'https://' : 'http://') . $host;
}

// Central mail sender: From no-reply@autowebix.com, Reply-To info@autowebix.com
// (or the visitor's address for notifications). Sends multipart HTML+text when
// an HTML body is given. Never throws — callers must not lose data on mail
// failure; failures are logged for the owner.
//
// Delivery path (2026-12-08): authenticated SMTP first. PHP mail() on shared
// hosting sends with the server's envelope domain (e.g. *.main-hosting.eu),
// which fails SPF/DKIM alignment for autowebix.com and lands in Gmail spam.
// Sending through smtp.hostinger.com as no-reply@autowebix.com aligns the
// envelope, From header and DKIM signature on autowebix.com. When SMTP is
// not configured (no smtp_pass) or fails, mail() is tried as a fallback so
// leads and account emails still attempt delivery.
function rs_send_mail(string $to, string $subject, string $textBody, string $htmlBody = '', string $replyTo = ''): bool {
    $recipients = rs_mail_recipients($to);
    if ($recipients === []) return false;
    $cfg = rs_config();
    $from = (string)($cfg['from_email'] ?? 'no-reply@autowebix.com');
    if (!rs_valid_email($from)) $from = 'no-reply@autowebix.com';
    $reply = ($replyTo !== '' && rs_valid_email($replyTo)) ? $replyTo : 'info@autowebix.com';
    // Header values must never carry line breaks (header-injection guard).
    $subject = trim(str_replace(["\r", "\n"], ' ', $subject));
    $encodedSubject = preg_match('/[^\x20-\x7E]/', $subject) === 1 && function_exists('mb_encode_mimeheader')
        ? mb_encode_mimeheader($subject, 'UTF-8')
        : $subject;
    $date = date('r');
    $domain = strtolower((string)(parse_url(rs_site_url(), PHP_URL_HOST) ?: 'autowebix.com'));
    if (preg_match('/^[a-z0-9.\-]+$/', $domain) !== 1) $domain = 'autowebix.com';
    $messageId = '<aw-' . bin2hex(random_bytes(12)) . '@' . $domain . '>';

    $contentHeaders = '';
    if ($htmlBody !== '') {
        $boundary = 'aw-' . bin2hex(random_bytes(12));
        $contentHeaders = "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";
        $body = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n{$textBody}\r\n\r\n"
            . "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n{$htmlBody}\r\n\r\n"
            . "--{$boundary}--\r\n";
    } else {
        $contentHeaders = "Content-Type: text/plain; charset=UTF-8\r\n";
        $body = $textBody;
    }
    // Headers shared by both transports (mail() adds To/Subject itself).
    $baseHeaders = "From: AutoWebix <{$from}>\r\nReply-To: {$reply}\r\n"
        . "Date: {$date}\r\nMessage-ID: {$messageId}\r\nMIME-Version: 1.0\r\n" . $contentHeaders;

    $smtp = rs_smtp_settings($cfg, $from);
    $allOk = true;
    foreach ($recipients as $rcpt) {
        $ok = false;
        if ($smtp !== null) {
            $message = "To: <{$rcpt}>\r\nSubject: {$encodedSubject}\r\n" . $baseHeaders . "\r\n" . $body;
            try {
                $ok = rs_smtp_send($smtp, $from, $rcpt, $message, $domain);
            } catch (Throwable $e) {
                $ok = false;
            }
            if (!$ok) error_log('AutoWebix SMTP failed, falling back to mail(): to=' . $rcpt . ' subject=' . $subject);
        }
        if (!$ok) {
            try {
                $ok = @mail($rcpt, $encodedSubject, $body, $baseHeaders, '-f' . $from);
            } catch (Throwable $e) {
                $ok = false;
            }
        }
        if (!$ok) {
            $allOk = false;
            error_log('AutoWebix mail failed: to=' . $rcpt . ' subject=' . $subject);
        }
    }
    return $allOk;
}

// Split a recipient string into validated addresses (single address is the
// normal case; comma/semicolon lists are sent one message per recipient).
function rs_mail_recipients(string $to): array {
    $out = [];
    foreach (preg_split('/[,;]/', $to) ?: [] as $part) {
        $addr = trim($part);
        if ($addr !== '' && rs_valid_email($addr)) $out[] = $addr;
    }
    return array_values(array_unique($out));
}

// SMTP settings from config, or null when SMTP is not configured (missing
// smtp_pass) so the caller uses the mail() fallback. Live configs created
// before these keys existed keep working: defaults fill host/port/secure/
// user, and only smtp_pass needs adding to enable SMTP.
function rs_smtp_settings(array $cfg, string $from): ?array {
    $host = trim((string)($cfg['smtp_host'] ?? 'smtp.hostinger.com'));
    $port = (int)($cfg['smtp_port'] ?? 465);
    $secure = strtolower(trim((string)($cfg['smtp_secure'] ?? 'ssl')));
    $user = trim((string)($cfg['smtp_user'] ?? $from));
    $pass = (string)($cfg['smtp_pass'] ?? '');
    if ($host === '' || $user === '' || $pass === '' || $port < 1 || $port > 65535) return null;
    if (preg_match('/^[A-Za-z0-9.\-]+$/', $host) !== 1) return null;
    if (!in_array($secure, ['ssl', 'tls', 'starttls', 'none', 'plain', ''], true)) $secure = 'ssl';
    return [
        'host' => $host,
        'port' => $port,
        'secure' => $secure,
        'user' => $user,
        'pass' => $pass,
        'cafile' => trim((string)($cfg['smtp_cafile'] ?? '')),
        'timeout' => max(3, min(30, (int)($cfg['smtp_timeout'] ?? 15))),
    ];
}

// Read one (possibly multiline) SMTP reply. Returns [code, text].
function rs_smtp_read($fp): array {
    $code = 0;
    $text = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $text .= $line;
        if (preg_match('/^(\d{3})([ \-])/', $line, $m) === 1) {
            $code = (int)$m[1];
            if ($m[2] === ' ') break; // final line of the reply
        } else {
            break;
        }
    }
    return [$code, trim($text)];
}

// Send one SMTP command and require one of the expected reply codes.
// $logLabel names the step in error logs; credential steps pass a label so
// the base64 username/password never reach the log.
function rs_smtp_cmd($fp, string $cmd, array $expect, string $logLabel = ''): bool {
    if (@fwrite($fp, $cmd . "\r\n") === false) return false;
    [$code, $text] = rs_smtp_read($fp);
    if (!in_array($code, $expect, true)) {
        $label = $logLabel !== '' ? $logLabel : strtok($cmd, " \r\n");
        error_log('AutoWebix SMTP: expected ' . implode('/', $expect) . ' got ' . $code . ' (' . $text . ') at step: ' . $label);
        return false;
    }
    return true;
}

// Minimal authenticated SMTP client (no Composer dependencies):
// ssl:// for implicit TLS (port 465), STARTTLS for 'tls' (port 587),
// AUTH LOGIN, envelope MAIL FROM = the From address so SPF/DKIM align.
function rs_smtp_send(array $smtp, string $from, string $rcpt, string $message, string $ehloDomain): bool {
    $secure = $smtp['secure'];
    $transport = $secure === 'ssl' ? 'ssl' : 'tcp';
    $sslOpts = ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false, 'SNI_enabled' => true, 'peer_name' => $smtp['host']];
    if ($smtp['cafile'] !== '' && is_file($smtp['cafile'])) $sslOpts['cafile'] = $smtp['cafile'];
    $ctx = stream_context_create(['ssl' => $sslOpts]);
    $fp = @stream_socket_client($transport . '://' . $smtp['host'] . ':' . $smtp['port'], $errno, $errstr, (float)$smtp['timeout'], STREAM_CLIENT_CONNECT, $ctx);
    if ($fp === false) {
        error_log('AutoWebix SMTP connect failed: ' . $errstr . ' (' . $errno . ')');
        return false;
    }
    stream_set_timeout($fp, (int)$smtp['timeout']);
    $done = false;
    try {
        [$code] = rs_smtp_read($fp);
        if ($code !== 220) return false;
        if (!rs_smtp_cmd($fp, 'EHLO ' . $ehloDomain, [250])) return false;
        if ($secure === 'tls' || $secure === 'starttls') {
            if (!rs_smtp_cmd($fp, 'STARTTLS', [220])) return false;
            $crypto = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) $crypto |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            if (@stream_socket_enable_crypto($fp, true, $crypto) !== true) {
                error_log('AutoWebix SMTP: STARTTLS negotiation failed');
                return false;
            }
            if (!rs_smtp_cmd($fp, 'EHLO ' . $ehloDomain, [250])) return false;
        }
        if (!rs_smtp_cmd($fp, 'AUTH LOGIN', [334])) return false;
        if (!rs_smtp_cmd($fp, base64_encode($smtp['user']), [334], 'AUTH username')) return false;
        if (!rs_smtp_cmd($fp, base64_encode($smtp['pass']), [235], 'AUTH password')) return false;
        if (!rs_smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', [250])) return false;
        if (!rs_smtp_cmd($fp, 'RCPT TO:<' . $rcpt . '>', [250, 251])) return false;
        if (!rs_smtp_cmd($fp, 'DATA', [354])) return false;
        // Normalize to CRLF and dot-stuff lines starting with '.' (RFC 5321).
        $data = str_replace(["\r\n", "\r"], "\n", $message);
        $data = preg_replace('/^\./m', '..', $data);
        $data = str_replace("\n", "\r\n", (string)$data);
        if (!str_ends_with($data, "\r\n")) $data .= "\r\n";
        if (@fwrite($fp, $data . ".\r\n") === false) return false;
        [$code] = rs_smtp_read($fp);
        if ($code !== 250) {
            error_log('AutoWebix SMTP: message rejected with code ' . $code);
            return false;
        }
        $done = true;
        return true;
    } finally {
        if ($done) @fwrite($fp, "QUIT\r\n");
        fclose($fp);
    }
}

// Branded HTML shell for AutoWebix emails (verify / reset / welcome /
// notifications). Table layout + inline CSS, max-width 600px, renders in
// Gmail and mobile clients. Pass $code to show the big 6-digit code box;
// pass an empty $buttonText for notification emails without a CTA.
function rs_mail_template(string $heading, string $introHtml, string $buttonText, string $buttonUrl, string $noteHtml, string $code = ''): string {
    $h = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
    $bt = htmlspecialchars($buttonText, ENT_QUOTES, 'UTF-8');
    $bu = htmlspecialchars($buttonUrl, ENT_QUOTES, 'UTF-8');
    $site = rs_site_url();
    $logoIcon = $site . '/assets/images/resources/autowebix-icon-dark.png';
    $logoWord = $site . '/assets/images/resources/autowebix-wordmark-dark.png';
    $codeHtml = '';
    if ($code !== '') {
        $cd = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
        $codeHtml = '<tr><td style="padding:4px 0 22px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="background:#050914;border:1px solid #1D4ED8;border-radius:14px;padding:20px 12px;">'
            . '<div style="font-size:11px;letter-spacing:2px;text-transform:uppercase;color:#7DD3FC;font-weight:bold;padding-bottom:8px;">Your 6-digit code</div>'
            . '<div style="font-size:36px;font-weight:bold;letter-spacing:10px;color:#FFFFFF;font-family:Courier New,Courier,monospace;">' . $cd . '</div>'
            . '</td></tr></table></td></tr>';
    }
    $buttonHtml = '';
    if ($buttonText !== '' && $buttonUrl !== '') {
        $buttonHtml = '<tr><td align="center" style="padding:2px 0 18px;"><table role="presentation" cellpadding="0" cellspacing="0"><tr><td align="center" style="border-radius:999px;background:#0450F5;">'
            . '<a href="' . $bu . '" target="_blank" style="display:inline-block;padding:15px 34px;font-size:16px;font-weight:bold;color:#FFFFFF;text-decoration:none;border-radius:999px;background:#0450F5;">' . $bt . ' &rarr;</a>'
            . '</td></tr></table></td></tr>'
            . '<tr><td style="font-size:13px;line-height:1.6;color:#8FA3BF;padding-bottom:16px;">Button not working? Open this link in your browser:<br><a href="' . $bu . '" style="color:#38BDF8;word-break:break-all;">' . $bu . '</a></td></tr>';
    }
    return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<style>@media only screen and (max-width:620px){.aw-card{width:100%!important;max-width:100%!important}.aw-pad{padding:26px 20px!important}.aw-h{font-size:23px!important}}</style></head>'
        . '<body style="margin:0;padding:0;background:#050914;font-family:Arial,Helvetica,sans-serif;">'
        . '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;">' . $h . ' — AutoWebix</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#050914;"><tr><td align="center" style="padding:34px 12px;">'
        . '<table role="presentation" class="aw-card" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#0B1428;border:1px solid #1E3A5F;border-radius:18px;overflow:hidden;">'
        . '<tr><td style="height:6px;background:#0EBEF6;font-size:0;line-height:0;">&nbsp;</td></tr>'
        . '<tr><td class="aw-pad" style="padding:30px 36px 8px;"><table role="presentation" cellpadding="0" cellspacing="0"><tr>'
        . '<td style="vertical-align:middle;padding-right:10px;"><img src="' . $logoIcon . '" width="36" height="36" alt="" style="display:block;"></td>'
        . '<td style="vertical-align:middle;"><img src="' . $logoWord . '" height="28" alt="AutoWebix" style="display:block;"></td>'
        . '</tr></table></td></tr>'
        . '<tr><td class="aw-pad" style="padding:10px 36px 0;"><h1 class="aw-h" style="margin:0;font-size:26px;line-height:1.25;color:#FFFFFF;">' . $h . '</h1></td></tr>'
        . '<tr><td class="aw-pad" style="padding:14px 36px 0;font-size:15.5px;line-height:1.7;color:#C7D5E8;">' . $introHtml . '</td></tr>'
        . '<tr><td class="aw-pad" style="padding:18px 36px 0;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $codeHtml . $buttonHtml . '</table></td></tr>'
        . '<tr><td class="aw-pad" style="padding:4px 36px 0;font-size:13.5px;line-height:1.65;color:#94A3B8;">' . $noteHtml . '</td></tr>'
        . '<tr><td class="aw-pad" style="padding:22px 36px 28px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #1E3A5F;"><tr><td style="padding-top:16px;font-size:13px;line-height:1.7;color:#8FA3BF;">'
        . '— <strong style="color:#C7D5E8;">AutoWebix Team</strong><br>Websites, Business Software &amp; AI Automation<br>Multan, Pakistan<br>'
        . 'Questions? Reply to this email, write to <a href="mailto:info@autowebix.com" style="color:#38BDF8;">info@autowebix.com</a> or WhatsApp <a href="https://wa.me/923077445897" style="color:#38BDF8;">+92 307 7445897</a>'
        . '</td></tr></table></td></tr>'
        . '</table>'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;"><tr><td align="center" style="padding:16px 10px 0;font-size:12px;color:#5B6B84;">AutoWebix · <a href="' . $site . '" style="color:#7DD3FC;">autowebix.com</a></td></tr></table>'
        . '</td></tr></table></body></html>';
}

function rs_notify(string $subject, string $body, string $replyTo = ''): void {
    $cfg = rs_config();
    $to = (string)($cfg['notify_email'] ?? 'info@autowebix.com');
    $html = rs_mail_template($subject, nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')), '', '', 'This is an automated notification from your AutoWebix website. Reply to this email to respond to the sender.');
    rs_send_mail($to, $subject, $body, $html, $replyTo);
}

function rs_mail_to(string $to, string $subject, string $body): void {
    rs_send_mail($to, $subject, $body);
}

/* ============ GOOGLE SIGN-IN (Workstream A — D: preserve) ============ */
/* Google Identity Services: JWKS verification + find-or-create linking. */

function rs_google_client_id(): string {
    $cfg = rs_config();
    return trim((string)($cfg['google_client_id'] ?? ''));
}

function rs_b64url_decode(string $s): ?string {
    $s = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) $s .= str_repeat('=', 4 - $pad);
    $out = base64_decode($s, true);
    return $out === false ? null : $out;
}

// Migration-safe: add google_sub / status columns to an existing live users
// table the first time Google auth (or a status check) runs. Fresh installs
// already create them via install.php / schema.sql.
function rs_ensure_auth_columns(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $driver = (string)(rs_config()['db_driver'] ?? 'mysql');
    $cols = [];
    try {
        if ($driver === 'sqlite') {
            foreach ($db->query('PRAGMA table_info(users)') as $r) $cols[(string)$r['name']] = true;
        } else {
            $stmt = $db->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'");
            foreach ($stmt as $r) $cols[(string)$r['COLUMN_NAME']] = true;
        }
    } catch (Throwable $e) {
        return; // introspection failed; later queries surface the real error
    }
    if (empty($cols['google_sub'])) {
        $db->exec($driver === 'sqlite'
            ? 'ALTER TABLE users ADD COLUMN google_sub TEXT DEFAULT NULL'
            : 'ALTER TABLE users ADD COLUMN google_sub VARCHAR(255) DEFAULT NULL');
    }
    if (empty($cols['status'])) {
        $db->exec($driver === 'sqlite'
            ? "ALTER TABLE users ADD COLUMN status TEXT NOT NULL DEFAULT 'active'"
            : "ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active'");
    }
    // Email verification + session revocation (2026-12-08). When the
    // email_verified column is first added to an existing database, every
    // pre-existing account counts as verified so nobody is locked out.
    if (empty($cols['email_verified'])) {
        $db->exec($driver === 'sqlite'
            ? 'ALTER TABLE users ADD COLUMN email_verified INTEGER NOT NULL DEFAULT 0'
            : 'ALTER TABLE users ADD COLUMN email_verified TINYINT(1) NOT NULL DEFAULT 0');
        $db->exec('UPDATE users SET email_verified = 1');
    }
    if (empty($cols['verify_token_hash'])) {
        $db->exec($driver === 'sqlite'
            ? 'ALTER TABLE users ADD COLUMN verify_token_hash TEXT DEFAULT NULL'
            : 'ALTER TABLE users ADD COLUMN verify_token_hash VARCHAR(64) DEFAULT NULL');
    }
    if (empty($cols['verify_expires_at'])) {
        $db->exec($driver === 'sqlite'
            ? 'ALTER TABLE users ADD COLUMN verify_expires_at TEXT DEFAULT NULL'
            : 'ALTER TABLE users ADD COLUMN verify_expires_at DATETIME DEFAULT NULL');
    }
    if (empty($cols['verify_sent_at'])) {
        $db->exec($driver === 'sqlite'
            ? 'ALTER TABLE users ADD COLUMN verify_sent_at TEXT DEFAULT NULL'
            : 'ALTER TABLE users ADD COLUMN verify_sent_at DATETIME DEFAULT NULL');
    }
    if (empty($cols['session_version'])) {
        $db->exec($driver === 'sqlite'
            ? 'ALTER TABLE users ADD COLUMN session_version INTEGER NOT NULL DEFAULT 0'
            : 'ALTER TABLE users ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 0');
    }
    // Password-reset token links live beside the 6-digit codes.
    try {
        $rcols = rs_table_columns($db, $driver, 'password_resets');
        if (!empty($rcols) && empty($rcols['token_hash'])) {
            $db->exec($driver === 'sqlite'
                ? 'ALTER TABLE password_resets ADD COLUMN token_hash TEXT DEFAULT NULL'
                : 'ALTER TABLE password_resets ADD COLUMN token_hash VARCHAR(64) DEFAULT NULL');
        }
    } catch (Throwable $e) { /* table created by installer on fresh installs */ }
    try {
        $db->exec($driver === 'sqlite'
            ? 'CREATE UNIQUE INDEX IF NOT EXISTS idx_users_google_sub ON users (google_sub)'
            : 'CREATE UNIQUE INDEX idx_users_google_sub ON users (google_sub)');
    } catch (Throwable $e) { /* index already exists (MySQL) — fine */ }
}

/* ============ DATA-FLOW SCHEMA (Workstream E) ============
   Fresh installs create these via install.php / schema.sql. This ensure
   step adds the same columns/tables to an existing database the first
   time any data-flow endpoint runs, so updates never need a manual
   migration: projects.deadline/updated_at, users.company/city,
   messages.status (change-request tracking), client_notes, lead_replies. */

function rs_table_columns(PDO $db, string $driver, string $table): array {
    // The SQLite branch interpolates the table name into PRAGMA: only allow
    // plain identifiers (all callers pass internal literals).
    if (preg_match('/^[a-z_][a-z0-9_]*$/', $table) !== 1) return [];
    $cols = [];
    try {
        if ($driver === 'sqlite') {
            foreach ($db->query('PRAGMA table_info(' . $table . ')') as $r) $cols[(string)$r['name']] = true;
        } else {
            $stmt = $db->prepare('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $stmt->execute([$table]);
            foreach ($stmt as $r) $cols[(string)$r['COLUMN_NAME']] = true;
        }
    } catch (Throwable $e) { /* introspection failed; later queries surface the real error */ }
    return $cols;
}

function rs_ensure_dataflow_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $driver = (string)(rs_config()['db_driver'] ?? 'mysql');
    $sqlite = $driver === 'sqlite';
    try {
        $ucols = rs_table_columns($db, $driver, 'users');
        if (!empty($ucols) && empty($ucols['company'])) {
            $db->exec($sqlite ? "ALTER TABLE users ADD COLUMN company TEXT DEFAULT ''" : "ALTER TABLE users ADD COLUMN company VARCHAR(120) DEFAULT ''");
        }
        if (!empty($ucols) && empty($ucols['city'])) {
            $db->exec($sqlite ? "ALTER TABLE users ADD COLUMN city TEXT DEFAULT ''" : "ALTER TABLE users ADD COLUMN city VARCHAR(80) DEFAULT ''");
        }
        $pcols = rs_table_columns($db, $driver, 'projects');
        if (!empty($pcols) && empty($pcols['deadline'])) {
            $db->exec($sqlite ? 'ALTER TABLE projects ADD COLUMN deadline TEXT DEFAULT NULL' : 'ALTER TABLE projects ADD COLUMN deadline DATE DEFAULT NULL');
        }
        if (!empty($pcols) && empty($pcols['updated_at'])) {
            $db->exec($sqlite ? 'ALTER TABLE projects ADD COLUMN updated_at TEXT DEFAULT CURRENT_TIMESTAMP' : 'ALTER TABLE projects ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
        }
        $mcols = rs_table_columns($db, $driver, 'messages');
        if (!empty($mcols) && empty($mcols['status'])) {
            $db->exec($sqlite ? "ALTER TABLE messages ADD COLUMN status TEXT NOT NULL DEFAULT ''" : "ALTER TABLE messages ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT ''");
        }
        // Chat attachments (E2): original display name + random stored file.
        if (!empty($mcols) && empty($mcols['attachment_name'])) {
            $db->exec($sqlite ? "ALTER TABLE messages ADD COLUMN attachment_name TEXT NOT NULL DEFAULT ''" : "ALTER TABLE messages ADD COLUMN attachment_name VARCHAR(190) NOT NULL DEFAULT ''");
            $db->exec($sqlite ? "ALTER TABLE messages ADD COLUMN attachment_file TEXT NOT NULL DEFAULT ''" : "ALTER TABLE messages ADD COLUMN attachment_file VARCHAR(80) NOT NULL DEFAULT ''");
            $db->exec($sqlite ? 'ALTER TABLE messages ADD COLUMN attachment_size INTEGER NOT NULL DEFAULT 0' : 'ALTER TABLE messages ADD COLUMN attachment_size INT UNSIGNED NOT NULL DEFAULT 0');
            $db->exec($sqlite ? "ALTER TABLE messages ADD COLUMN attachment_mime TEXT NOT NULL DEFAULT ''" : "ALTER TABLE messages ADD COLUMN attachment_mime VARCHAR(80) NOT NULL DEFAULT ''");
        }
        $db->exec($sqlite
            ? 'CREATE TABLE IF NOT EXISTS client_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, body TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)'
            : 'CREATE TABLE IF NOT EXISTS client_notes (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, body TEXT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_notes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $db->exec($sqlite
            ? 'CREATE TABLE IF NOT EXISTS lead_replies (id INTEGER PRIMARY KEY AUTOINCREMENT, lead_id INTEGER NOT NULL REFERENCES leads(id) ON DELETE CASCADE, body TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)'
            : 'CREATE TABLE IF NOT EXISTS lead_replies (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, lead_id INT UNSIGNED NOT NULL, body TEXT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_replies_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (Throwable $e) { /* fresh-install DDL also creates these */ }
}

/* ============ CHAT ATTACHMENTS (Workstream E2) ============
   Files live in backend/uploads under random names and are only ever
   served through api/attachment.php after a session + ownership check.
   The directory denies direct web access, so an uploaded file can
   never be executed or hot-linked. */
function rs_attachment_dir(): string {
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $guard = $dir . '/.htaccess';
    if (!is_file($guard)) {
        @file_put_contents($guard, "<FilesMatch \".*\">\n  Require all denied\n</FilesMatch>\nOptions -ExecCGI -Indexes\n");
    }
    if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
    return $dir;
}

function rs_attachment_mimes(): array {
    return [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'gif' => 'image/gif', 'webp' => 'image/webp',
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime',
        'pdf' => 'application/pdf', 'txt' => 'text/plain', 'csv' => 'text/csv',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'zip' => 'application/zip',
    ];
}

// Validates + stores one uploaded chat attachment. Returns null when no
// file was sent; on any invalid file it ends the request with a 422.
function rs_store_attachment(): ?array {
    if (empty($_FILES['attachment']) || !is_array($_FILES['attachment'])) return null;
    $f = $_FILES['attachment'];
    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) return null;
    if ($err !== UPLOAD_ERR_OK || empty($f['tmp_name']) || !is_uploaded_file($f['tmp_name'])) {
        rs_json(['ok' => false, 'error' => 'The file could not be uploaded. Please try again.'], 422);
    }
    $size = (int)($f['size'] ?? 0);
    if ($size <= 0 || $size > 10 * 1024 * 1024) {
        rs_json(['ok' => false, 'error' => 'Attachments must be 10 MB or smaller.'], 422);
    }
    $orig = basename(str_replace('\\', '/', (string)($f['name'] ?? 'file')));
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $mimes = rs_attachment_mimes();
    if (!isset($mimes[$ext])) {
        rs_json(['ok' => false, 'error' => 'This file type is not supported. Send an image, video, PDF, document or zip file.'], 422);
    }
    // Second layer: the real content type must not be a script type.
    if (function_exists('finfo_open')) {
        $fi = @finfo_open(FILEINFO_MIME_TYPE);
        $detected = $fi ? (string)@finfo_file($fi, $f['tmp_name']) : '';
        if ($detected !== '' && preg_match('/php|html|x-executable|shellscript/i', $detected) === 1) {
            rs_json(['ok' => false, 'error' => 'This file type is not supported.'], 422);
        }
    }
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest = rs_attachment_dir() . '/' . $stored;
    if (!move_uploaded_file($f['tmp_name'], $dest)) {
        rs_json(['ok' => false, 'error' => 'The file could not be saved. Please try again.'], 500);
    }
    @chmod($dest, 0644);
    return [
        'name' => rs_clean($orig, 190),
        'file' => $stored,
        'size' => $size,
        'mime' => $mimes[$ext],
    ];
}

function rs_project_statuses(): array {
    return ['Not Started', 'In Progress', 'On Hold', 'Pending Review', 'Completed', 'Delivered'];
}

function rs_valid_date_or_empty(string $v): bool {
    if ($v === '') return true;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) return false;
    $d = DateTimeImmutable::createFromFormat('Y-m-d', $v);
    return $d !== false && $d->format('Y-m-d') === $v;
}

function rs_user_is_disabled(array $user): bool {
    $status = strtolower(trim((string)($user['status'] ?? 'active')));
    return $status !== '' && $status !== 'active';
}

// Fetch Google's JWKS (cached on disk, keyed by URL hash so a test JWKS can
// never be mixed with production keys). Returns decoded JWKS or null.
function rs_google_jwks(): ?array {
    $cfg = rs_config();
    $url = trim((string)($cfg['google_jwks_url'] ?? ''));
    if ($url === '') $url = 'https://www.googleapis.com/oauth2/v3/certs';
    $cacheFile = sys_get_temp_dir() . '/autowebix-jwks-' . hash('sha256', $url) . '.json';
    $cached = null;
    if (is_file($cacheFile)) {
        $raw = @file_get_contents($cacheFile);
        $decoded = $raw !== false ? json_decode($raw, true) : null;
        if (is_array($decoded) && !empty($decoded['keys'])) {
            $cached = $decoded;
            if (filemtime($cacheFile) > time() - 3600) return $cached;
        }
    }
    $ctx = stream_context_create(['http' => ['timeout' => 6, 'ignore_errors' => true], 'ssl' => ['verify_peer' => true]]);
    $raw = @file_get_contents($url, false, $ctx);
    if (($raw === false || $raw === '') && function_exists('curl_init')) {
        // Some shared hosts disable allow_url_fopen; cURL is the fallback.
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_SSL_VERIFYPEER => true]);
        $curlRaw = curl_exec($ch);
        curl_close($ch);
        if (is_string($curlRaw) && $curlRaw !== '') $raw = $curlRaw;
    }
    if ($raw !== false && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && !empty($decoded['keys'])) {
            @file_put_contents($cacheFile, $raw, LOCK_EX);
            return $decoded;
        }
    }
    return $cached; // stale cache beats a hard failure
}

function rs_der_len(int $len): string {
    if ($len < 128) return chr($len);
    $bytes = '';
    while ($len > 0) { $bytes = chr($len & 0xFF) . $bytes; $len >>= 8; }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function rs_der_tlv(string $tag, string $value): string {
    return $tag . rs_der_len(strlen($value)) . $value;
}

// Build an RSA SubjectPublicKeyInfo PEM from a JWK (n, e) for openssl_verify.
function rs_jwk_rsa_pem(string $nB64, string $eB64): ?string {
    $n = rs_b64url_decode($nB64);
    $e = rs_b64url_decode($eB64);
    if ($n === null || $e === null || $n === '' || $e === '') return null;
    $int = static function (string $v): string {
        if ((ord($v[0]) & 0x80) !== 0) $v = "\x00" . $v;
        return rs_der_tlv("\x02", $v);
    };
    $rsaKey = rs_der_tlv("\x30", $int($n) . $int($e));
    $algId = rs_der_tlv("\x30", rs_der_tlv("\x06", "\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01") . rs_der_tlv("\x05", ''));
    $spki = rs_der_tlv("\x30", $algId . rs_der_tlv("\x03", "\x00" . $rsaKey));
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

// Verify a Google ID token server-side: RS256 signature against Google JWKS,
// issuer, audience (our client_id) and expiry. Returns claims or null.
function verify_google_id_token(string $jwt): ?array {
    $clientId = rs_google_client_id();
    if ($clientId === '' || $jwt === '') return null;
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) return null;
    $headerRaw = rs_b64url_decode($parts[0]);
    $payloadRaw = rs_b64url_decode($parts[1]);
    $signature = rs_b64url_decode($parts[2]);
    if ($headerRaw === null || $payloadRaw === null || $signature === null) return null;
    $header = json_decode($headerRaw, true);
    $claims = json_decode($payloadRaw, true);
    if (!is_array($header) || !is_array($claims)) return null;
    if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) return null;

    $jwks = rs_google_jwks();
    if ($jwks === null) return null;
    $pem = null;
    foreach ((array)$jwks['keys'] as $key) {
        if (($key['kid'] ?? '') === $header['kid'] && ($key['kty'] ?? '') === 'RSA') {
            $pem = rs_jwk_rsa_pem((string)($key['n'] ?? ''), (string)($key['e'] ?? ''));
            break;
        }
    }
    if ($pem === null) return null;
    $verified = openssl_verify($parts[0] . '.' . $parts[1], $signature, $pem, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) return null;

    $iss = (string)($claims['iss'] ?? '');
    if ($iss !== 'accounts.google.com' && $iss !== 'https://accounts.google.com') return null;
    $aud = $claims['aud'] ?? '';
    $audOk = is_array($aud) ? in_array($clientId, $aud, true) : ((string)$aud === $clientId);
    if (!$audOk) return null;
    $now = time();
    if (!isset($claims['exp']) || (int)$claims['exp'] < $now - 60) return null;
    if (isset($claims['iat']) && (int)$claims['iat'] > $now + 300) return null;
    if (empty($claims['sub']) || empty($claims['email'])) return null;
    if (!rs_valid_email((string)$claims['email'])) return null;
    return $claims;
}

// Find-or-create the local account for verified Google claims.
// Returns ['user' => row, 'created' => bool] or ['error' => code].
function find_or_create_google_user(array $claims): array {
    $email = rs_clean(strtolower((string)($claims['email'] ?? '')), 190);
    $sub = rs_clean((string)($claims['sub'] ?? ''), 255);
    $verified = ($claims['email_verified'] ?? false) === true || ($claims['email_verified'] ?? '') === 'true';
    if (!$verified) return ['error' => 'unverified_email'];
    if ($email === '' || $sub === '') return ['error' => 'invalid_claims'];

    $db = rs_db();
    rs_ensure_auth_columns($db);

    $stmt = $db->prepare('SELECT id, name, email, phone, role, status, google_sub, session_version FROM users WHERE google_sub = ?');
    $stmt->execute([$sub]);
    $user = $stmt->fetch();
    if ($user) {
        if (rs_user_is_disabled($user)) return ['error' => 'disabled'];
        // Google sign-in is client-only; admin accounts use the Admin Login.
        if (($user['role'] ?? '') === 'admin') return ['error' => 'admin_account'];
        return ['user' => $user, 'created' => false];
    }

    $stmt = $db->prepare('SELECT id, name, email, phone, role, status, google_sub, session_version FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if ($user) {
        if (rs_user_is_disabled($user)) return ['error' => 'disabled'];
        // Never link Google to (or verify) the admin account from this flow.
        if (($user['role'] ?? '') === 'admin') return ['error' => 'admin_account'];
        $existingSub = trim((string)($user['google_sub'] ?? ''));
        if ($existingSub !== '' && $existingSub !== $sub) return ['error' => 'google_mismatch'];
        if ($existingSub === '') {
            $upd = $db->prepare("UPDATE users SET google_sub = ? WHERE id = ? AND (google_sub IS NULL OR google_sub = '')");
            $upd->execute([$sub, (int)$user['id']]);
            $user['google_sub'] = $sub;
        }
        // Google verified this email: the account counts as email-verified.
        $db->prepare('UPDATE users SET email_verified = 1, verify_token_hash = NULL, verify_expires_at = NULL WHERE id = ?')->execute([(int)$user['id']]);
        return ['user' => $user, 'created' => false];
    }

    $name = rs_clean((string)($claims['name'] ?? ''), 120);
    if ($name === '') $name = rs_clean(strstr($email, '@', true) ?: 'Client', 120);
    // Random unusable password: Google accounts sign in with Google; the
    // password-reset flow can still set a real password later if wanted.
    $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
    try {
        $ins = $db->prepare('INSERT INTO users (name, email, phone, password_hash, role, google_sub, email_verified) VALUES (?, ?, ?, ?, ?, ?, 1)');
        $ins->execute([$name, $email, '', $hash, 'client', $sub]);
        $id = (int)$db->lastInsertId();
    } catch (PDOException $e) {
        // Duplicate race: another request created/linked the account first.
        $stmt = $db->prepare('SELECT id, name, email, phone, role, status, google_sub, session_version FROM users WHERE google_sub = ? OR email = ?');
        $stmt->execute([$sub, $email]);
        $user = $stmt->fetch();
        if (!$user) throw $e;
        if (rs_user_is_disabled($user)) return ['error' => 'disabled'];
        if (($user['role'] ?? '') === 'admin') return ['error' => 'admin_account'];
        return ['user' => $user, 'created' => false];
    }
    rs_notify('New client account (Google) — ' . $name, "Name: {$name}\nEmail: {$email}\nSign-in: Google", $email);
    $stmt = $db->prepare('SELECT id, name, email, phone, role, status, google_sub, session_version FROM users WHERE id = ?');
    $stmt->execute([$id]);
    return ['user' => $stmt->fetch(), 'created' => true];
}
/* ============ END GOOGLE SIGN-IN (Workstream A) ============ */

/* Web Push notifications (PWA): VAPID + encrypted payloads + triggers. */
require_once __DIR__ . '/push.php';
