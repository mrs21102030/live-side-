<?php
// AutoWebix one-time installer.
// 1) Create a MySQL database + user in cPanel.
// 2) Open this page, fill the form, submit.
// 3) DELETE this file (install.php) right after success.

declare(strict_types=1);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
session_start();

$lockFile = __DIR__ . '/installed.lock';
$configFile = __DIR__ . '/config.php';
$installed = false;
if (file_exists($configFile)) {
    $cfg = require $configFile;
    $installed = !empty($cfg['installed']);
}
if ($installed || file_exists($lockFile)) {
    http_response_code(403);
    exit('AutoWebix backend is already installed. Delete install.php from the server.');
}

if (empty($_SESSION['install_csrf'])) $_SESSION['install_csrf'] = bin2hex(random_bytes(24));

$error = '';
$done = false;

function rs_tables(PDO $pdo, string $driver): void {
    if ($driver === 'sqlite') {
        $sql = [
            "CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, phone TEXT DEFAULT '', company TEXT DEFAULT '', city TEXT DEFAULT '', password_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'client', google_sub TEXT DEFAULT NULL, status TEXT NOT NULL DEFAULT 'active', email_verified INTEGER NOT NULL DEFAULT 0, verify_token_hash TEXT DEFAULT NULL, verify_expires_at TEXT DEFAULT NULL, verify_sent_at TEXT DEFAULT NULL, session_version INTEGER NOT NULL DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)",
            "CREATE TABLE IF NOT EXISTS leads (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL, phone TEXT DEFAULT '', service TEXT DEFAULT '', message TEXT, source TEXT DEFAULT 'contact', status TEXT NOT NULL DEFAULT 'New', created_at TEXT DEFAULT CURRENT_TIMESTAMP)",
            "CREATE TABLE IF NOT EXISTS subscribers (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, created_at TEXT DEFAULT CURRENT_TIMESTAMP)",
            "CREATE TABLE IF NOT EXISTS projects (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, title TEXT NOT NULL, service TEXT DEFAULT '', status TEXT NOT NULL DEFAULT 'In Progress', progress INTEGER NOT NULL DEFAULT 0, summary TEXT, deadline TEXT DEFAULT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)",
            "CREATE TABLE IF NOT EXISTS invoices (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, project_id INTEGER REFERENCES projects(id) ON DELETE SET NULL, title TEXT DEFAULT '', amount REAL NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', due_date TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)",
            "CREATE TABLE IF NOT EXISTS messages (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, sender TEXT NOT NULL DEFAULT 'client', subject TEXT DEFAULT '', body TEXT NOT NULL, status TEXT NOT NULL DEFAULT '', is_read INTEGER NOT NULL DEFAULT 0, attachment_name TEXT NOT NULL DEFAULT '', attachment_file TEXT NOT NULL DEFAULT '', attachment_size INTEGER NOT NULL DEFAULT 0, attachment_mime TEXT NOT NULL DEFAULT '', created_at TEXT DEFAULT CURRENT_TIMESTAMP)",
            "CREATE TABLE IF NOT EXISTS client_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, body TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)",
            "CREATE TABLE IF NOT EXISTS lead_replies (id INTEGER PRIMARY KEY AUTOINCREMENT, lead_id INTEGER NOT NULL REFERENCES leads(id) ON DELETE CASCADE, body TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)",
            "CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT)",
            "CREATE TABLE IF NOT EXISTS password_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, code_hash TEXT NOT NULL, token_hash TEXT DEFAULT NULL, expires_at TEXT NOT NULL, used_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)",
            "CREATE TABLE IF NOT EXISTS login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, ip TEXT NOT NULL, attempted_at INTEGER NOT NULL)",
            "CREATE TABLE IF NOT EXISTS rate_limits (id INTEGER PRIMARY KEY AUTOINCREMENT, bucket_key TEXT NOT NULL, hit_at INTEGER NOT NULL)",
            "CREATE TABLE IF NOT EXISTS push_subscriptions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, role TEXT NOT NULL DEFAULT 'client', endpoint TEXT NOT NULL UNIQUE, p256dh TEXT NOT NULL, auth TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)",
            "CREATE TABLE IF NOT EXISTS push_prefs (user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE, push_enabled INTEGER NOT NULL DEFAULT 1, sound INTEGER NOT NULL DEFAULT 1, vibrate INTEGER NOT NULL DEFAULT 1)",
        ];
    } else {
        $sql = [
            "CREATE TABLE IF NOT EXISTS users (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, phone VARCHAR(40) DEFAULT '', company VARCHAR(120) DEFAULT '', city VARCHAR(80) DEFAULT '', password_hash VARCHAR(255) NOT NULL, role ENUM('client','admin') NOT NULL DEFAULT 'client', google_sub VARCHAR(255) DEFAULT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active', email_verified TINYINT(1) NOT NULL DEFAULT 0, verify_token_hash VARCHAR(64) DEFAULT NULL, verify_expires_at DATETIME DEFAULT NULL, verify_sent_at DATETIME DEFAULT NULL, session_version INT UNSIGNED NOT NULL DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY idx_users_google_sub (google_sub)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS leads (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL, phone VARCHAR(40) DEFAULT '', service VARCHAR(120) DEFAULT '', message TEXT, source VARCHAR(60) DEFAULT 'contact', status ENUM('New','Contacted','Qualified','Closed') NOT NULL DEFAULT 'New', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_leads_status (status), INDEX idx_leads_created (created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS subscribers (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL UNIQUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS projects (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, title VARCHAR(190) NOT NULL, service VARCHAR(120) DEFAULT '', status VARCHAR(40) NOT NULL DEFAULT 'In Progress', progress TINYINT UNSIGNED NOT NULL DEFAULT 0, summary TEXT, deadline DATE DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, CONSTRAINT fk_projects_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS invoices (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, project_id INT UNSIGNED DEFAULT NULL, title VARCHAR(190) DEFAULT '', amount DECIMAL(12,2) NOT NULL DEFAULT 0, status ENUM('paid','pending') NOT NULL DEFAULT 'pending', due_date DATE DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_invoices_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, CONSTRAINT fk_invoices_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS messages (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, sender ENUM('client','team') NOT NULL DEFAULT 'client', subject VARCHAR(190) DEFAULT '', body TEXT NOT NULL, status VARCHAR(20) NOT NULL DEFAULT '', is_read TINYINT(1) NOT NULL DEFAULT 0, attachment_name VARCHAR(190) NOT NULL DEFAULT '', attachment_file VARCHAR(80) NOT NULL DEFAULT '', attachment_size INT UNSIGNED NOT NULL DEFAULT 0, attachment_mime VARCHAR(80) NOT NULL DEFAULT '', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_messages_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS client_notes (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, body TEXT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_notes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS lead_replies (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, lead_id INT UNSIGNED NOT NULL, body TEXT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_replies_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS settings (k VARCHAR(80) PRIMARY KEY, v TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS password_resets (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, code_hash VARCHAR(255) NOT NULL, token_hash VARCHAR(64) DEFAULT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS login_attempts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL, ip VARCHAR(64) NOT NULL, attempted_at INT UNSIGNED NOT NULL, INDEX idx_login_attempts_email_ip (email, ip, attempted_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS rate_limits (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, bucket_key CHAR(64) NOT NULL, hit_at INT UNSIGNED NOT NULL, INDEX idx_rate_limits_key (bucket_key, hit_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS push_subscriptions (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, role ENUM('client','admin') NOT NULL DEFAULT 'client', endpoint VARCHAR(768) NOT NULL, p256dh VARCHAR(255) NOT NULL, auth VARCHAR(255) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY idx_push_endpoint (endpoint), INDEX idx_push_subs_user (user_id), CONSTRAINT fk_push_subs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS push_prefs (user_id INT UNSIGNED PRIMARY KEY, push_enabled TINYINT(1) NOT NULL DEFAULT 1, sound TINYINT(1) NOT NULL DEFAULT 1, vibrate TINYINT(1) NOT NULL DEFAULT 1, CONSTRAINT fk_push_prefs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
    }
    foreach ($sql as $q) $pdo->exec($q);
    if ($driver === 'sqlite') {
        try { $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_users_google_sub ON users (google_sub)'); } catch (Throwable $e) {}
        try { $pdo->exec('CREATE INDEX IF NOT EXISTS idx_login_attempts_email_ip ON login_attempts (email, ip, attempted_at)'); } catch (Throwable $e) {}
        try { $pdo->exec('CREATE INDEX IF NOT EXISTS idx_rate_limits_key ON rate_limits (bucket_key, hit_at)'); } catch (Throwable $e) {}
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['install_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Security token expired. Refresh and try again.';
    } else {
        $driver = ($_POST['db_driver'] ?? 'mysql') === 'sqlite' ? 'sqlite' : 'mysql';
        $host = trim((string)($_POST['db_host'] ?? 'localhost'));
        $name = trim((string)($_POST['db_name'] ?? ''));
        $user = trim((string)($_POST['db_user'] ?? ''));
        $pass = (string)($_POST['db_pass'] ?? '');
        $adminName = trim((string)($_POST['admin_name'] ?? ''));
        $adminEmail = strtolower(trim((string)($_POST['admin_email'] ?? '')));
        $adminPass = (string)($_POST['admin_pass'] ?? '');
        $googleClientId = trim((string)($_POST['google_client_id'] ?? ''));
        // Authenticated SMTP for outgoing mail (recommended: PHP mail() on
        // shared hosting fails SPF/DKIM alignment and lands in spam).
        $smtpHost = trim((string)($_POST['smtp_host'] ?? 'smtp.hostinger.com'));
        $smtpPort = (int)($_POST['smtp_port'] ?? 465);
        $smtpSecure = strtolower(trim((string)($_POST['smtp_secure'] ?? 'ssl')));
        $smtpUser = strtolower(trim((string)($_POST['smtp_user'] ?? 'no-reply@autowebix.com')));
        $smtpPass = (string)($_POST['smtp_pass'] ?? '');

        if ($adminName === '' || filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
            $error = 'Enter the admin name and a valid admin email.';
        } elseif (strlen($adminPass) < 10) {
            $error = 'Admin password must be at least 10 characters.';
        } elseif ($driver === 'mysql' && ($name === '' || $user === '')) {
            $error = 'Enter the MySQL database name and user (from cPanel).';
        } elseif ($driver === 'mysql' && (preg_match('/^[A-Za-z0-9_.\-]+$/', $host) !== 1 || preg_match('/^[A-Za-z0-9_.\-]+$/', $name) !== 1 || preg_match('/^[A-Za-z0-9_.\-]+$/', $user) !== 1)) {
            // Host/db/user go into the PDO DSN: allow only safe characters.
            $error = 'Database host, name and user may only contain letters, numbers, dots, dashes and underscores.';
        } elseif (preg_match('/^[A-Za-z0-9.\-]+$/', $smtpHost) !== 1 || $smtpPort < 1 || $smtpPort > 65535 || !in_array($smtpSecure, ['ssl', 'tls', 'none'], true) || ($smtpUser !== '' && filter_var($smtpUser, FILTER_VALIDATE_EMAIL) === false)) {
            $error = 'Check the SMTP settings: host (letters/dots/dashes), port 1–65535, security ssl/tls/none, and a valid SMTP user email. Leave the SMTP password empty to use PHP mail() instead.';
        } else {
            try {
                $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
                if ($driver === 'sqlite') {
                    $pdo = new PDO('sqlite:' . __DIR__ . '/autowebix.sqlite', null, null, $opts);
                    $pdo->exec('PRAGMA foreign_keys = ON');
                } else {
                    $pdo = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, $opts);
                }
                rs_tables($pdo, $driver);

                $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
                $stmt->execute([$adminEmail]);
                if (!$stmt->fetch()) {
                    $ins = $pdo->prepare('INSERT INTO users (name, email, password_hash, role, email_verified) VALUES (?, ?, ?, ?, 1)');
                    $ins->execute([$adminName, $adminEmail, password_hash($adminPass, PASSWORD_DEFAULT), 'admin']);
                }

                // Web Push VAPID keypair (P-256): generated once here; the
                // private key stays server-side in config.php (403-protected).
                $vapidPublic = '';
                $vapidPrivate = '';
                $ecKey = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'private_key_bits' => 2048]);
                if ($ecKey !== false) {
                    $ecDetails = openssl_pkey_get_details($ecKey);
                    $ecPem = '';
                    if (is_array($ecDetails) && !empty($ecDetails['ec']['x']) && !empty($ecDetails['ec']['y']) && openssl_pkey_export($ecKey, $ecPem)) {
                        $point = "\x04" . str_pad((string)$ecDetails['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad((string)$ecDetails['ec']['y'], 32, "\0", STR_PAD_LEFT);
                        $vapidPublic = rtrim(strtr(base64_encode($point), '+/', '-_'), '=');
                        $vapidPrivate = $ecPem;
                    }
                }

                $config = "<?php\n// Generated by install.php — do not share this file.\nreturn [\n"
                    . "    'installed' => true,\n"
                    . "    'db_driver' => " . var_export($driver, true) . ",\n"
                    . "    'db_host' => " . var_export($host, true) . ",\n"
                    . "    'db_name' => " . var_export($name, true) . ",\n"
                    . "    'db_user' => " . var_export($user, true) . ",\n"
                    . "    'db_pass' => " . var_export($pass, true) . ",\n"
                    . "    'db_sqlite_path' => __DIR__ . '/autowebix.sqlite',\n"
                    . "    'notify_email' => 'info@autowebix.com',\n"
                    . "    'from_email' => 'no-reply@autowebix.com',\n"
                    . "    'site_url' => 'https://autowebix.com',\n"
                    . "    'site_name' => 'AutoWebix',\n"
                    . "    'google_client_id' => " . var_export($googleClientId, true) . ",\n"
                    . "    // Outgoing mail: authenticated SMTP (empty smtp_pass = PHP mail() fallback).\n"
                    . "    'smtp_host' => " . var_export($smtpHost, true) . ",\n"
                    . "    'smtp_port' => " . $smtpPort . ",\n"
                    . "    'smtp_secure' => " . var_export($smtpSecure, true) . ",\n"
                    . "    'smtp_user' => " . var_export($smtpUser, true) . ",\n"
                    . "    'smtp_pass' => " . var_export($smtpPass, true) . ",\n"
                    . "    // Web Push (PWA notifications). Empty keys = auto-generated into the settings table on first use.\n"
                    . "    'vapid_public' => " . var_export($vapidPublic, true) . ",\n"
                    . "    'vapid_private' => " . var_export($vapidPrivate, true) . ",\n"
                    . "    'vapid_subject' => 'mailto:info@autowebix.com',\n"
                    . "];\n";
                if (file_put_contents($configFile, $config) === false) {
                    throw new RuntimeException('Could not write config.php. Make the backend folder writable (755/775) and retry.');
                }
                file_put_contents($lockFile, date('c'));
                $done = true;
            } catch (Throwable $e) {
                $error = 'Setup failed: ' . $e->getMessage();
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AutoWebix Backend Setup</title>
<style>
  body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#050914;color:#e2e8f0;margin:0;padding:32px 16px}
  .card{max-width:560px;margin:0 auto;background:#0b1530;border:1px solid rgba(56,189,248,.25);border-radius:16px;padding:28px}
  h1{font-size:22px;margin:0 0 6px} p{color:#94a3b8;font-size:14px;line-height:1.6}
  label{display:block;font-size:13px;margin:14px 0 6px;color:#cbd5e1}
  input,select{width:100%;box-sizing:border-box;padding:10px 12px;border-radius:10px;border:1px solid #1e293b;background:#0f1e42;color:#fff}
  button{margin-top:20px;width:100%;padding:12px;border:0;border-radius:10px;background:linear-gradient(90deg,#38bdf8,#2563eb);color:#fff;font-weight:700;cursor:pointer}
  .err{background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.4);color:#fca5a5;padding:10px 12px;border-radius:10px;font-size:14px}
  .ok{background:rgba(34,197,94,.12);border:1px solid rgba(34,197,94,.4);color:#86efac;padding:12px;border-radius:10px;font-size:14px;line-height:1.7}
  code{background:#0f1e42;padding:2px 6px;border-radius:6px}
</style>
</head>
<body>
<div class="card">
<?php if ($done): ?>
  <h1>Setup complete</h1>
  <div class="ok">
    Database tables created and your admin account is ready.<br><br>
    <strong>Next steps:</strong><br>
    1. Delete <code>backend/install.php</code> from the server now.<br>
    2. Log in at <code>/admin-dashboard.html</code> with your admin email and password.<br>
    3. Send a test message from the contact page and confirm it appears in the admin Forms view.
  </div>
<?php else: ?>
  <h1>AutoWebix Backend Setup</h1>
  <p>First create a MySQL database and user in cPanel (MySQL Databases), add the user to the database with all privileges, then fill this form.</p>
  <?php if ($error !== ''): ?><div class="err"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['install_csrf'], ENT_QUOTES, 'UTF-8') ?>">
    <label>Database type</label>
    <select name="db_driver">
      <option value="mysql" selected>MySQL (recommended for hosting)</option>
      <option value="sqlite">SQLite (local testing only)</option>
    </select>
    <label>MySQL host</label>
    <input name="db_host" value="localhost">
    <label>MySQL database name</label>
    <input name="db_name" placeholder="e.g. autowebix_db">
    <label>MySQL user</label>
    <input name="db_user" placeholder="e.g. autowebix_user">
    <label>MySQL password</label>
    <input name="db_pass" type="password">
    <label>Admin name</label>
    <input name="admin_name" placeholder="Your name" value="Rameez Sadiq" required>
    <label>Admin email</label>
    <input name="admin_email" type="email" placeholder="you@autowebix.com" required>
    <label>Admin password (min 10 characters)</label>
    <input name="admin_pass" type="password" required>
    <label>Google Client ID (optional — enables "Continue with Google")</label>
    <input name="google_client_id" value="175238480766-vqki41ta98j5rl50egu9cbk04dhoa1m7.apps.googleusercontent.com" placeholder="Leave empty to keep Google sign-in hidden">
    <p style="margin-top:6px">Create one in Google Cloud Console (OAuth consent + Web application client) with your site origin, e.g. https://autowebix.com. You can also add it later in backend/config.php.</p>
    <label>SMTP host (outgoing mail)</label>
    <input name="smtp_host" value="smtp.hostinger.com">
    <label>SMTP port</label>
    <input name="smtp_port" type="number" value="465" min="1" max="65535">
    <label>SMTP security</label>
    <select name="smtp_secure">
      <option value="ssl" selected>SSL (port 465)</option>
      <option value="tls">STARTTLS (port 587)</option>
      <option value="none">None (not recommended)</option>
    </select>
    <label>SMTP user (the mailbox emails are sent from)</label>
    <input name="smtp_user" type="email" value="no-reply@autowebix.com">
    <label>SMTP password (mailbox password — optional)</label>
    <input name="smtp_pass" type="password" placeholder="Leave empty to use PHP mail() instead">
    <p style="margin-top:6px">Recommended: create the no-reply@autowebix.com mailbox in your hosting panel first, then enter its password here. Authenticated SMTP keeps verification and notification emails out of spam. You can also add it later in backend/config.php.</p>
    <button type="submit">Install backend</button>
  </form>
<?php endif; ?>
</div>
</body>
</html>
