<?php
// AutoWebix Web Push module (RFC 8030 / 8291 / 8292) — no Composer.
// Loaded from lib.php. Sends system notifications to installed PWA devices:
// admins hear about new enquiries, client chat and verified sign-ups;
// clients hear about team replies, project updates and invoices.
//
// VAPID keys: config.php keys (vapid_public / vapid_private / vapid_subject)
// win when present (install.php writes them). Otherwise a keypair is
// generated once and kept in the `settings` table, so live installs never
// need a config rewrite. The private key never leaves the server.

declare(strict_types=1);

/* ============================ schema ============================ */

function rs_push_ensure_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $driver = (string)(rs_config()['db_driver'] ?? 'mysql');
    try {
        if ($driver === 'sqlite') {
            $db->exec('CREATE TABLE IF NOT EXISTS push_subscriptions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, role TEXT NOT NULL DEFAULT \'client\', endpoint TEXT NOT NULL UNIQUE, p256dh TEXT NOT NULL, auth TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
            $db->exec('CREATE TABLE IF NOT EXISTS push_prefs (user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE, push_enabled INTEGER NOT NULL DEFAULT 1, sound INTEGER NOT NULL DEFAULT 1, vibrate INTEGER NOT NULL DEFAULT 1)');
            try { $db->exec('CREATE INDEX IF NOT EXISTS idx_push_subs_user ON push_subscriptions (user_id)'); } catch (Throwable $e) {}
        } else {
            $db->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, role ENUM('client','admin') NOT NULL DEFAULT 'client', endpoint VARCHAR(768) NOT NULL, p256dh VARCHAR(255) NOT NULL, auth VARCHAR(255) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY idx_push_endpoint (endpoint), INDEX idx_push_subs_user (user_id), CONSTRAINT fk_push_subs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->exec("CREATE TABLE IF NOT EXISTS push_prefs (user_id INT UNSIGNED PRIMARY KEY, push_enabled TINYINT(1) NOT NULL DEFAULT 1, sound TINYINT(1) NOT NULL DEFAULT 1, vibrate TINYINT(1) NOT NULL DEFAULT 1, CONSTRAINT fk_push_prefs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    } catch (Throwable $e) {
        error_log('AutoWebix push schema failed: ' . $e->getMessage());
    }
}

/* ============================ base64url ============================ */

function rs_push_b64url_encode(string $bin): string {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function rs_push_b64url_decode(string $s): ?string {
    $s = strtr(trim($s), '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) $s .= str_repeat('=', 4 - $pad);
    $out = base64_decode($s, true);
    return $out === false ? null : $out;
}

/* ============================ VAPID keys ============================ */

// Returns ['public' => b64url(65-byte point), 'private_pem' => string,
//          'subject' => 'mailto:...'] or null when OpenSSL EC is unavailable.
function rs_push_generate_keys(): ?array {
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'private_key_bits' => 2048]);
    if ($key === false) return null;
    $details = openssl_pkey_get_details($key);
    if (!is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y'])) return null;
    $x = str_pad((string)$details['ec']['x'], 32, "\0", STR_PAD_LEFT);
    $y = str_pad((string)$details['ec']['y'], 32, "\0", STR_PAD_LEFT);
    $pem = '';
    if (!openssl_pkey_export($key, $pem)) return null;
    return ['public' => rs_push_b64url_encode("\x04" . $x . $y), 'private_pem' => $pem];
}

function rs_push_vapid(): ?array {
    static $cache = null;
    static $resolved = false;
    if ($resolved) return $cache;
    $resolved = true;
    try {
        $cfg = rs_config();
        $subject = trim((string)($cfg['vapid_subject'] ?? ''));
        if ($subject === '') $subject = 'mailto:' . (string)($cfg['from_email'] ?? 'no-reply@autowebix.com');
        $pub = trim((string)($cfg['vapid_public'] ?? ''));
        $priv = trim((string)($cfg['vapid_private'] ?? ''));
        if ($pub !== '' && $priv !== '') {
            $cache = ['public' => $pub, 'private_pem' => $priv, 'subject' => $subject];
            return $cache;
        }
        // Fallback store: settings table (auto-generated once, idempotent).
        $db = rs_db();
        rs_push_ensure_schema($db);
        $get = $db->prepare('SELECT v FROM settings WHERE k = ?');
        $get->execute(['vapid_public']);
        $dbPub = (string)($get->fetchColumn() ?: '');
        $get->execute(['vapid_private']);
        $dbPriv = (string)($get->fetchColumn() ?: '');
        if ($dbPub === '' || $dbPriv === '') {
            $gen = rs_push_generate_keys();
            if ($gen === null) return null;
            $set = $db->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
            if ((string)($cfg['db_driver'] ?? 'mysql') === 'sqlite') {
                $set = $db->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
            }
            $set->execute(['vapid_public', $gen['public']]);
            $set->execute(['vapid_private', $gen['private_pem']]);
            $dbPub = $gen['public'];
            $dbPriv = $gen['private_pem'];
        }
        $cache = ['public' => $dbPub, 'private_pem' => $dbPriv, 'subject' => $subject];
        return $cache;
    } catch (Throwable $e) {
        error_log('AutoWebix push vapid failed: ' . $e->getMessage());
        return null;
    }
}

// Admin-only one-time setup: make sure keys exist (config or settings store)
// and report only the public key. Safe to call repeatedly.
function rs_push_setup(): ?array {
    $v = rs_push_vapid();
    if ($v === null) return null;
    return ['public' => $v['public'], 'subject' => $v['subject']];
}

/* ============================ VAPID JWT (ES256) ============================ */

// Convert an OpenSSL DER ECDSA signature to the raw R||S form JWT needs.
function rs_push_der_to_raw(string $der): ?string {
    $len = strlen($der);
    if ($len < 8 || $der[0] !== "\x30") return null;
    $pos = 2;
    if ((ord($der[1]) & 0x80) !== 0) $pos = 2 + (ord($der[1]) & 0x7f);
    $readInt = static function (string $der, int &$pos): ?string {
        if (($der[$pos] ?? '') !== "\x02") return null;
        $l = ord($der[$pos + 1] ?? "\0");
        $pos += 2;
        if ($l & 0x80) {
            $n = $l & 0x7f;
            $l = 0;
            for ($i = 0; $i < $n; $i++) $l = ($l << 8) | ord($der[$pos + $i] ?? "\0");
            $pos += $n;
        }
        $v = substr($der, $pos, $l);
        $pos += $l;
        return ltrim($v, "\0");
    };
    $r = $readInt($der, $pos);
    $s = $readInt($der, $pos);
    if ($r === null || $s === null) return null;
    return str_pad($r, 32, "\0", STR_PAD_LEFT) . str_pad($s, 32, "\0", STR_PAD_LEFT);
}

function rs_push_vapid_jwt(string $endpoint, array $vapid): ?string {
    $parts = parse_url($endpoint);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return null;
    $aud = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $header = rs_push_b64url_encode((string)json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $claims = rs_push_b64url_encode((string)json_encode([
        'aud' => $aud,
        'exp' => time() + 12 * 3600,
        'sub' => $vapid['subject'],
    ]));
    $signingInput = $header . '.' . $claims;
    $key = openssl_pkey_get_private($vapid['private_pem']);
    if ($key === false) return null;
    $der = '';
    if (!openssl_sign($signingInput, $der, $key, OPENSSL_ALGO_SHA256)) return null;
    $raw = rs_push_der_to_raw($der);
    if ($raw === null) return null;
    return $signingInput . '.' . rs_push_b64url_encode($raw);
}

/* ============================ payload encryption (RFC 8291) ============================ */

// Wrap a raw 65-byte uncompressed P-256 point as a PEM public key.
function rs_push_point_to_pem(string $point): ?string {
    if (strlen($point) !== 65 || $point[0] !== "\x04") return null;
    $spki = "\x30\x59\x30\x13\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\x03\x42\x00" . $point;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

// Encrypt $payload for one subscription (aes128gcm content encoding).
// Returns the full HTTP body, or null on any crypto failure.
function rs_push_encrypt(string $payload, string $uaPublicB64, string $authSecretB64): ?string {
    $uaPublic = rs_push_b64url_decode($uaPublicB64);
    $authSecret = rs_push_b64url_decode($authSecretB64);
    if ($uaPublic === null || $authSecret === null || strlen($uaPublic) !== 65 || strlen($authSecret) < 16) return null;

    $asKey = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'private_key_bits' => 2048]);
    if ($asKey === false) return null;
    $asDetails = openssl_pkey_get_details($asKey);
    if (!is_array($asDetails) || empty($asDetails['ec']['x']) || empty($asDetails['ec']['y'])) return null;
    $asPublic = "\x04"
        . str_pad((string)$asDetails['ec']['x'], 32, "\0", STR_PAD_LEFT)
        . str_pad((string)$asDetails['ec']['y'], 32, "\0", STR_PAD_LEFT);

    $uaPem = rs_push_point_to_pem($uaPublic);
    if ($uaPem === null) return null;
    $uaKey = openssl_pkey_get_public($uaPem);
    if ($uaKey === false) return null;
    $ecdh = openssl_pkey_derive($uaKey, $asKey, 32);
    if ($ecdh === false || strlen($ecdh) !== 32) return null;

    // RFC 8291 §3.3: IKM = HKDF(salt=auth_secret, IKM=ecdh, info="WebPush: info\0"||ua||as)
    $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
    if ($ikm === false) return null;

    $salt = random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    if ($cek === false || $nonce === false) return null;

    // Single record: payload + 0x02 final-record delimiter (no extra padding).
    $tag = '';
    $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($cipher === false) return null;

    return $salt . pack('N', 4096) . chr(65) . $asPublic . $cipher . $tag;
}

/* ============================ sending ============================ */

// Push endpoints must be real push services over HTTPS. This allowlist
// stops the server being used as an SSRF relay via a crafted endpoint.
function rs_push_endpoint_allowed(string $endpoint): bool {
    $parts = parse_url($endpoint);
    if (!$parts || empty($parts['host'])) return false;
    $host = strtolower((string)$parts['host']);
    $cfg = rs_config();
    if (!empty($cfg['push_allow_local']) && ($host === '127.0.0.1' || $host === 'localhost')) {
        return in_array($parts['scheme'] ?? '', ['http', 'https'], true);
    }
    if (($parts['scheme'] ?? '') !== 'https') return false;
    $suffixes = ['.googleapis.com', 'push.services.mozilla.com', 'web.push.apple.com', '.notify.windows.com', '.push.apple.com'];
    foreach ($suffixes as $sfx) {
        if ($host === ltrim($sfx, '.') || str_ends_with($host, $sfx)) return true;
    }
    foreach ((array)($cfg['push_endpoint_hosts'] ?? []) as $extra) {
        if ($host === strtolower((string)$extra)) return true;
    }
    return false;
}

// POST one encrypted payload. Returns HTTP status (0 = transport failure).
function rs_push_post(string $endpoint, string $body, array $headers): int {
    $headerLines = [];
    foreach ($headers as $k => $v) $headerLines[] = $k . ': ' . $v;
    if (function_exists('curl_init')) {
        $ch = curl_init($endpoint);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headerLines,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 6,
                CURLOPT_CONNECTTIMEOUT => 4,
            ]);
            curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            return $code;
        }
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", $headerLines),
        'content' => $body,
        'timeout' => 6,
        'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents($endpoint, false, $ctx);
    if ($resp === false) return 0;
    $statusLine = (string)($http_response_header[0] ?? '');
    return preg_match('/\s(\d{3})\s/', $statusLine, $m) ? (int)$m[1] : 0;
}

// Send one payload to one subscription row. Deletes dead subscriptions
// (404/410). Returns true when the push service accepted it (2xx).
function rs_push_send_one(array $sub, string $payloadJson, string $topic, int $ttl, string $urgency): bool {
    $vapid = rs_push_vapid();
    if ($vapid === null) return false;
    $endpoint = (string)$sub['endpoint'];
    if (!rs_push_endpoint_allowed($endpoint)) return false;
    $jwt = rs_push_vapid_jwt($endpoint, $vapid);
    if ($jwt === null) return false;
    $body = rs_push_encrypt($payloadJson, (string)$sub['p256dh'], (string)$sub['auth']);
    if ($body === null) return false;
    $topic = substr(preg_replace('/[^A-Za-z0-9_-]/', '-', $topic) ?? '', 0, 32);
    $code = rs_push_post($endpoint, $body, [
        'Authorization' => 'vapid t=' . $jwt . ', k=' . $vapid['public'],
        'Content-Encoding' => 'aes128gcm',
        'Content-Type' => 'application/octet-stream',
        'TTL' => (string)max(0, $ttl),
        'Urgency' => $urgency,
        'Topic' => $topic,
    ]);
    if ($code === 404 || $code === 410) {
        try {
            rs_db()->prepare('DELETE FROM push_subscriptions WHERE id = ?')->execute([(int)$sub['id']]);
        } catch (Throwable $e) { /* already gone */ }
        return false;
    }
    if ($code < 200 || $code >= 300) {
        error_log('AutoWebix push send failed: status=' . $code);
        return false;
    }
    return true;
}

function rs_push_payload(string $title, string $body, string $url, string $tag, string $kind): string {
    $body = trim(preg_replace('/\s+/', ' ', $body) ?? '');
    if (mb_strlen($body) > 180) $body = mb_substr($body, 0, 177) . '…';
    return (string)json_encode([
        'title' => $title,
        'body' => $body,
        'url' => $url,
        'tag' => $tag,
        'kind' => $kind,
        'icon' => '/assets/images/pwa/icon-192.png',
        'badge' => '/assets/images/pwa/icon-48.png',
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function rs_push_prefs_for(PDO $db, int $userId): array {
    try {
        $stmt = $db->prepare('SELECT push_enabled, sound, vibrate FROM push_prefs WHERE user_id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if ($row) {
            return [
                'push_enabled' => (int)$row['push_enabled'] === 1,
                'sound' => (int)$row['sound'] === 1,
                'vibrate' => (int)$row['vibrate'] === 1,
            ];
        }
    } catch (Throwable $e) { /* defaults below */ }
    return ['push_enabled' => true, 'sound' => true, 'vibrate' => true];
}

// Send to every subscription of the given users (respecting push_enabled).
// Returns an honest delivery report: how many devices were targeted,
// how many accepted the push, and how many failed (dead subscriptions
// are deleted along the way and count as failed).
function rs_push_to_users_report(array $userIds, string $title, string $body, string $url, string $tag, string $kind, int $ttl = 86400, string $urgency = 'high'): array {
    $report = ['devices' => 0, 'sent' => 0, 'failed' => 0];
    try {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn($i) => $i > 0)));
        if (!$userIds) return $report;
        $db = rs_db();
        rs_push_ensure_schema($db);
        $payload = rs_push_payload($title, $body, $url, $tag, $kind);
        $in = implode(',', array_fill(0, count($userIds), '?'));
        $stmt = $db->prepare("SELECT id, user_id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id IN ({$in})");
        $stmt->execute($userIds);
        foreach ($stmt->fetchAll() as $sub) {
            if (!rs_push_prefs_for($db, (int)$sub['user_id'])['push_enabled']) continue;
            $report['devices']++;
            if (rs_push_send_one($sub, $payload, $tag, $ttl, $urgency)) $report['sent']++;
            else $report['failed']++;
        }
    } catch (Throwable $e) {
        error_log('AutoWebix push dispatch failed: ' . $e->getMessage());
    }
    return $report;
}

function rs_push_to_users(array $userIds, string $title, string $body, string $url, string $tag, string $kind, int $ttl = 86400, string $urgency = 'high'): int {
    return rs_push_to_users_report($userIds, $title, $body, $url, $tag, $kind, $ttl, $urgency)['sent'];
}

function rs_push_admin_ids(PDO $db): array {
    $ids = [];
    foreach ($db->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active'")->fetchAll() as $r) {
        $ids[] = (int)$r['id'];
    }
    return $ids;
}

function rs_push_to_admins(string $title, string $body, string $url, string $tag, string $kind, int $ttl = 86400, string $urgency = 'high'): int {
    try {
        return rs_push_to_users(rs_push_admin_ids(rs_db()), $title, $body, $url, $tag, $kind, $ttl, $urgency);
    } catch (Throwable $e) {
        error_log('AutoWebix push to admins failed: ' . $e->getMessage());
        return 0;
    }
}

/* ============================ event triggers ============================ */
// Every trigger is fire-and-forget: a push failure must never break the
// form/chat/project action that caused it.

function rs_push_on_lead(string $name, string $service, int $leadId): void {
    $svc = $service !== '' ? $service : 'General enquiry';
    rs_push_to_admins('New enquiry: ' . $svc, $name . ' sent a new enquiry.', '/admin-dashboard?view=forms', 'lead-' . $leadId, 'lead');
}

function rs_push_on_client_message(array $client, string $body, bool $hasAttachment): void {
    $uid = (int)$client['id'];
    $text = trim($body) !== '' ? $body : 'Sent an attachment.';
    rs_push_to_admins('New message from ' . (string)$client['name'], $text, '/admin-dashboard?view=chat&chat=CHT-' . $uid, 'chat-' . $uid, 'chat', 3600);
}

function rs_push_on_team_message(int $clientId, string $body, bool $hasAttachment): void {
    $text = trim($body) !== '' ? $body : 'AutoWebix sent you a file.';
    rs_push_to_users([$clientId], 'New message from AutoWebix', $text, '/client-dashboard?view=messages', 'chat-team', 'chat', 3600);
}

function rs_push_on_change_request(array $client, string $title): void {
    $uid = (int)$client['id'];
    rs_push_to_admins('Change request from ' . (string)$client['name'], $title, '/admin-dashboard?view=chat&chat=CHT-' . $uid, 'change-' . $uid, 'change');
}

function rs_push_on_change_status(int $clientId, string $status): void {
    rs_push_to_users([$clientId], 'Change request updated', 'Your change request is now: ' . $status . '.', '/client-dashboard?view=messages', 'change-status', 'change', 86400, 'normal');
}

function rs_push_on_project(int $clientId, int $projectId, string $title, string $status, int $progress, bool $created): void {
    $head = $created ? 'New project started' : 'Project update';
    rs_push_to_users([$clientId], $head . ': ' . $title, $status . ' · ' . $progress . '% complete.', '/client-dashboard?view=projects', 'project-' . $projectId, 'project', 86400, 'normal');
}

function rs_push_on_invoice(int $clientId, int $invoiceId, string $title, float $amount, string $status, bool $created = true): void {
    $label = $title !== '' ? $title : 'Invoice';
    $head = $created ? 'New invoice: ' : ($status === 'paid' ? 'Invoice paid: ' : 'Invoice updated: ');
    rs_push_to_users([$clientId], $head . $label, 'Amount $' . number_format($amount, 2) . ' · ' . ucfirst($status) . '.', '/client-dashboard?view=overview', 'invoice-' . $invoiceId, 'invoice', 86400, 'normal');
}

function rs_push_on_client_verified(array $client): void {
    $uid = (int)$client['id'];
    rs_push_to_admins('New client verified', (string)$client['name'] . ' (' . (string)$client['email'] . ') verified their email and can now log in.', '/admin-dashboard?view=clients', 'client-' . $uid, 'client');
}
