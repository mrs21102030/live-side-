<?php
require __DIR__ . '/../lib.php';

$action = (string)($_GET['action'] ?? '');

if ($action === 'me') {
    $user = rs_current_user();
    if (!$user) rs_json(['ok' => false, 'error' => 'Not logged in.'], 401);
    rs_json(['ok' => true, 'user' => $user, 'csrf' => rs_csrf_token(), 'app_mode' => rs_app_mode()]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') rs_json(['ok' => false, 'error' => 'Method not allowed.'], 405);
$in = rs_input();
rs_csrf_check($in);

if ($action === 'register') {
    rs_throttle('register', 5, 900);
    // Admin app: client sign-up does not exist here (app separation).
    if (rs_app_mode() === 'admin') {
        rs_json(['ok' => false, 'error' => 'Sign-up is not available in this app.'], 403);
    }
    $name = rs_clean((string)($in['name'] ?? ''), 120);
    $email = rs_normalize_email((string)($in['email'] ?? ''));
    $phone = rs_clean((string)($in['phone'] ?? ''), 40);
    $pass = (string)($in['password'] ?? '');
    if ($name === '' || !rs_valid_email($email)) rs_json(['ok' => false, 'error' => 'Please enter your name and a valid email.'], 422);
    if (!rs_valid_phone($phone)) rs_json(['ok' => false, 'error' => 'Please enter a valid phone number.'], 422);
    if (strlen($pass) < 8 || strlen($pass) > 1024) rs_json(['ok' => false, 'error' => 'Password must be at least 8 characters.'], 422);

    $company = rs_clean((string)($in['company'] ?? ''), 120);
    $city = rs_clean((string)($in['city'] ?? ''), 80);

    $db = rs_db();
    rs_ensure_auth_columns($db);
    rs_ensure_dataflow_schema($db);
    $stmt = $db->prepare('SELECT id, name, email, email_verified FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $existing = $stmt->fetch();
    if ($existing) {
        if ((int)($existing['email_verified'] ?? 0) === 1) {
            rs_json(['ok' => false, 'error' => 'An account with this email already exists. Please log in.'], 409);
        }
        // Account exists but was never verified: send a fresh verification
        // email instead of creating a duplicate.
        rs_send_verification_email($db, $existing);
        rs_json(['ok' => true, 'code' => 'verification_sent', 'message' => 'This email already has an unverified account. We have sent a new verification link — please check your inbox (and spam folder).']);
    }

    $hash = password_hash($pass, PASSWORD_DEFAULT);
    try {
        $stmt = $db->prepare('INSERT INTO users (name, email, phone, company, city, password_hash, role, email_verified) VALUES (?, ?, ?, ?, ?, ?, ?, 0)');
        $stmt->execute([$name, $email, $phone, $company, $city, $hash, 'client']);
    } catch (PDOException $e) {
        // UNIQUE(email) race: a parallel sign-up won. Same friendly answer.
        if ((string)$e->getCode() === '23000') rs_json(['ok' => false, 'error' => 'An account with this email already exists. Please log in.'], 409);
        throw $e;
    }
    $newId = (int)$db->lastInsertId();
    rs_send_verification_email($db, ['id' => $newId, 'name' => $name, 'email' => $email]);
    rs_notify('New client account (unverified) — ' . $name, "Name: {$name}\nEmail: {$email}\nPhone: {$phone}\nStatus: awaiting email verification", $email);
    rs_json(['ok' => true, 'code' => 'verification_sent', 'message' => 'Account created! We have sent a verification link to your email. Please click it to activate your account, then log in.']);
}

if ($action === 'login') {
    rs_throttle('login', 30, 900); // coarse per-IP backstop; precise lock below
    $email = rs_normalize_email((string)($in['email'] ?? ''));
    $pass = (string)($in['password'] ?? '');
    // Separate portals: the admin login and the client login never mix.
    // Anything other than an explicit 'admin' is treated as the client portal.
    $portal = ((string)($in['portal'] ?? 'client') === 'admin') ? 'admin' : 'client';
    if (!rs_valid_email($email) || $pass === '' || strlen($pass) > 1024) rs_json(['ok' => false, 'error' => 'Please enter your email and password.'], 422);

    // 5 failures per email+IP in 10 min -> locked until 5 min after last failure.
    rs_login_throttle_check($email);

    $db = rs_db();
    rs_ensure_auth_columns($db);
    $stmt = $db->prepare('SELECT id, password_hash, role, status, email_verified, session_version FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $row = $stmt->fetch();
    // Verify against a dummy hash for unknown emails so response timing does
    // not reveal whether the account exists.
    $hashToCheck = $row ? (string)$row['password_hash'] : '$2y$10$/G3pnMO6BVGCdzrXDji3duF9C24N3vSqMSc9EmrPTWr4os2SyHzq.';
    if (!password_verify($pass, $hashToCheck) || !$row) {
        rs_login_record_failure($email);
        rs_json(['ok' => false, 'error' => 'Incorrect email or password.'], 401);
    }
    if (rs_user_is_disabled($row)) {
        rs_json(['ok' => false, 'error' => 'This account has been disabled. Please contact AutoWebix support.'], 403);
    }
    // Portal/role separation without enumeration: correct password at the
    // wrong door returns the exact same generic 401 as a wrong password,
    // so responses never reveal whether an email is an admin or a client.
    // App separation adds the same treatment per app: the Admin app
    // refuses client-portal logins and the Client app refuses
    // admin-portal logins, with the identical generic error.
    $isAdmin = (($row['role'] ?? '') === 'admin');
    $appMode = rs_app_mode();
    if (($portal === 'admin' && !$isAdmin) || ($portal === 'client' && $isAdmin)
        || ($appMode === 'admin' && $portal === 'client')
        || ($appMode === 'client' && $portal === 'admin')) {
        rs_login_record_failure($email);
        rs_json(['ok' => false, 'error' => 'Incorrect email or password.'], 401);
    }
    if (!$isAdmin && (int)($row['email_verified'] ?? 0) !== 1) {
        rs_json(['ok' => false, 'code' => 'email_unverified', 'error' => 'Please verify your email first. We sent a verification link when you signed up — check your inbox and spam folder, or resend it below.'], 403);
    }
    rs_login_clear_failures($email);
    rs_login_session($row);
    $redirect = ($row['role'] === 'admin') ? 'admin-dashboard.html' : 'client-dashboard.html';
    rs_json(['ok' => true, 'user' => rs_current_user(), 'redirect' => $redirect]);
}

/* ===== GOOGLE AUTH ACTION (Workstream A — D: preserve) ===== */
if ($action === 'google') {
    rs_throttle('google', 10, 900);
    if (rs_google_client_id() === '') {
        rs_json(['ok' => false, 'error' => 'Google sign-in is not configured yet. Please use email and password.', 'code' => 'google_not_configured'], 503);
    }
    // Admin app: Google sign-in is a client door and stays closed here.
    // Same generic failure as an admin-linked Google account, so the
    // response reveals nothing about any account.
    if (rs_app_mode() === 'admin') {
        rs_json(['ok' => false, 'code' => 'google_failed', 'error' => 'Google sign-in could not be completed. Please use email and password.'], 401);
    }
    $credential = (string)($in['credential'] ?? ($in['id_token'] ?? ''));
    if ($credential === '') rs_json(['ok' => false, 'error' => 'Google sign-in could not be verified. Please try again.'], 422);
    $claims = verify_google_id_token($credential);
    if ($claims === null) rs_json(['ok' => false, 'error' => 'Google sign-in could not be verified. Please try again.'], 401);
    $result = find_or_create_google_user($claims);
    if (!empty($result['error'])) {
        $map = [
            'unverified_email' => ['Your Google email is not verified. Please verify it with Google, or sign up with email and password.', 403],
            'disabled' => ['This account has been disabled. Please contact AutoWebix support.', 403],
            'google_mismatch' => ['This email is already linked to a different Google account. Please log in with your password.', 409],
            'admin_account' => ['Google sign-in could not be completed. Please use email and password.', 401],
            'invalid_claims' => ['Google sign-in could not be verified. Please try again.', 401],
        ];
        [$msg, $code] = $map[$result['error']] ?? ['Google sign-in failed. Please try again.', 400];
        // Never leak account type: admin-linked Google failures use a
        // generic code/message identical in spirit to other failures.
        $outCode = ($result['error'] === 'admin_account') ? 'google_failed' : $result['error'];
        rs_json(['ok' => false, 'error' => $msg, 'code' => $outCode], $code);
    }
    $user = $result['user'];
    // Google sign-in is client-only: never start an admin session from it,
    // and never reveal that the account is an administrator account.
    if (($user['role'] ?? '') === 'admin') {
        rs_json(['ok' => false, 'code' => 'google_failed', 'error' => 'Google sign-in could not be completed. Please use email and password.'], 401);
    }
    if (!empty($result['created'])) rs_push_on_client_verified($user);
    rs_login_session($user);
    $redirect = 'client-dashboard.html';
    rs_json(['ok' => true, 'user' => rs_current_user(), 'redirect' => $redirect, 'created' => (bool)($result['created'] ?? false)]);
}
/* ===== END GOOGLE AUTH ACTION ===== */

if ($action === 'verify_email') {
    rs_throttle('verify-email', 10, 900);
    $token = rs_clean((string)($in['token'] ?? ''), 128);
    if ($token === '' || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        rs_json(['ok' => false, 'error' => 'This verification link is invalid. Please request a new one.'], 422);
    }
    $db = rs_db();
    rs_ensure_auth_columns($db);
    $stmt = $db->prepare('SELECT id, name, email, verify_expires_at FROM users WHERE verify_token_hash = ?');
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch();
    if (!$row) rs_json(['ok' => false, 'error' => 'This verification link is invalid or has already been used. Please request a new one.'], 401);
    if (strtotime((string)$row['verify_expires_at']) < time()) {
        rs_json(['ok' => false, 'code' => 'token_expired', 'error' => 'This verification link has expired. Please request a new one below.'], 401);
    }
    $upd = $db->prepare('UPDATE users SET email_verified = 1, verify_token_hash = NULL, verify_expires_at = NULL WHERE id = ?');
    $upd->execute([(int)$row['id']]);
    rs_notify('Client email verified — ' . $row['name'], "Name: {$row['name']}\nEmail: {$row['email']}\nStatus: verified, account active", (string)$row['email']);
    rs_push_on_client_verified($row);
    rs_json(['ok' => true, 'message' => 'Your email is verified. You can now log in to your AutoWebix dashboard.']);
}

if ($action === 'resend_verification') {
    rs_throttle('resend-verify', 6, 900);
    $email = rs_normalize_email((string)($in['email'] ?? ''));
    // Always the same answer (do not reveal whether the account exists).
    if (rs_valid_email($email)) {
        $db = rs_db();
        rs_ensure_auth_columns($db);
        $stmt = $db->prepare('SELECT id, name, email, email_verified, verify_sent_at FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        if ($row && (int)($row['email_verified'] ?? 0) !== 1) {
            $last = $row['verify_sent_at'] ? strtotime((string)$row['verify_sent_at']) : 0;
            if (time() - $last >= 60) {
                rs_send_verification_email($db, $row);
            }
        }
    }
    rs_json(['ok' => true, 'message' => 'If that email has an unverified account, a new verification link has been sent. Please check your inbox and spam folder.']);
}

if ($action === 'logout') {
    rs_session_start();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', (bool)$p['secure'], (bool)$p['httponly']);
    }
    session_destroy();
    rs_json(['ok' => true, 'message' => 'Logged out.']);
}

if ($action === 'forgot') {
    rs_throttle('forgot', 4, 900);
    $email = rs_normalize_email((string)($in['email'] ?? ''));
    // Always respond the same way (do not reveal whether the account exists).
    if (rs_valid_email($email)) {
        $db = rs_db();
        $stmt = $db->prepare('SELECT id, name, role FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        if ($row) {
            rs_ensure_auth_columns($db);
            // Only the newest reset stays valid.
            $kill = $db->prepare('UPDATE password_resets SET used_at = CURRENT_TIMESTAMP WHERE user_id = ? AND used_at IS NULL');
            $kill->execute([(int)$row['id']]);
            $code = (string)random_int(100000, 999999);
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', time() + 3600);
            $ins = $db->prepare('INSERT INTO password_resets (user_id, code_hash, token_hash, expires_at) VALUES (?, ?, ?, ?)');
            $ins->execute([(int)$row['id'], password_hash($code, PASSWORD_DEFAULT), hash('sha256', $token), $expires]);
            // Admin resets land back on the Admin Login after the reset.
            $link = rs_site_url() . '/reset-password?token=' . $token . ((($row['role'] ?? '') === 'admin') ? '&portal=admin' : '');
            $name = htmlspecialchars((string)$row['name'], ENT_QUOTES, 'UTF-8');
            $text = "Hello {$row['name']},\n\nWe received a request to reset your AutoWebix password.\n\nReset your password here:\n{$link}\n\nOr enter this 6-digit code on the website:\n\n    {$code}\n\nThe link and code work once and expire in 1 hour. If you did not request this, please ignore this email — your password will not change.\n\n— AutoWebix Team\nWebsites, Business Software & AI Automation\nMultan, Pakistan · info@autowebix.com · WhatsApp +92 307 7445897";
            $html = rs_mail_template(
                'Reset your password',
                "Hello {$name},<br><br>We received a request to reset your AutoWebix password. Click the button below to choose a new password — or enter the 6-digit code on the website.",
                'Reset My Password',
                $link,
                'The link and code work once and expire in 1 hour. If you did not request this, please ignore this email — your password will not change.',
                $code
            );
            rs_send_mail($email, 'Reset your AutoWebix password', $text, $html);
        }
    }
    rs_json(['ok' => true, 'message' => 'If that email has an account, a password reset link and code have been sent.']);
}

if ($action === 'verify') {
    rs_throttle('verify', 8, 900);
    $email = rs_normalize_email((string)($in['email'] ?? ''));
    $code = rs_clean((string)($in['code'] ?? ''), 10);
    if (!rs_valid_email($email) || $code === '') rs_json(['ok' => false, 'error' => 'Please enter the reset code.'], 422);
    $db = rs_db();
    $stmt = $db->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if (!$user) rs_json(['ok' => false, 'error' => 'Invalid reset code.'], 401);
    $sql = ((rs_config()['db_driver'] ?? 'mysql') === 'sqlite')
        ? "SELECT code_hash FROM password_resets WHERE user_id = ? AND used_at IS NULL AND expires_at > datetime('now') ORDER BY id DESC LIMIT 1"
        : 'SELECT code_hash FROM password_resets WHERE user_id = ? AND used_at IS NULL AND expires_at > NOW() ORDER BY id DESC LIMIT 1';
    $stmt = $db->prepare($sql);
    $stmt->execute([(int)$user['id']]);
    $reset = $stmt->fetch();
    if (!$reset || !password_verify($code, $reset['code_hash'])) {
        rs_json(['ok' => false, 'error' => 'Invalid or expired reset code.'], 401);
    }
    rs_json(['ok' => true, 'message' => 'Code verified.']);
}

if ($action === 'reset') {
    rs_throttle('reset', 6, 900);
    $email = rs_normalize_email((string)($in['email'] ?? ''));
    $code = rs_clean((string)($in['code'] ?? ''), 10);
    $token = rs_clean((string)($in['token'] ?? ''), 128);
    $pass = (string)($in['password'] ?? '');
    if (strlen($pass) < 8 || strlen($pass) > 1024) rs_json(['ok' => false, 'error' => 'New password must be at least 8 characters.'], 422);

    $db = rs_db();
    rs_ensure_auth_columns($db);
    $nowSql = ((rs_config()['db_driver'] ?? 'mysql') === 'sqlite') ? "datetime('now')" : 'NOW()';
    $userId = 0;
    $userEmail = $email;
    if ($token !== '' && preg_match('/^[a-f0-9]{64}$/', $token) === 1) {
        // Token-link path: the token alone identifies the reset.
        $stmt = $db->prepare("SELECT pr.id, pr.user_id, u.email FROM password_resets pr JOIN users u ON u.id = pr.user_id WHERE pr.token_hash = ? AND pr.used_at IS NULL AND pr.expires_at > {$nowSql} ORDER BY pr.id DESC LIMIT 1");
        $stmt->execute([hash('sha256', $token)]);
        $reset = $stmt->fetch();
        if (!$reset) rs_json(['ok' => false, 'error' => 'This reset link is invalid or has expired. Please request a new one.'], 401);
        $userId = (int)$reset['user_id'];
        $userEmail = (string)$reset['email'];
    } else {
        if (!rs_valid_email($email) || $code === '') rs_json(['ok' => false, 'error' => 'Please enter your email and the reset code.'], 422);
        $stmt = $db->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if (!$user) rs_json(['ok' => false, 'error' => 'Invalid reset code.'], 401);
        $stmt = $db->prepare("SELECT id, code_hash FROM password_resets WHERE user_id = ? AND used_at IS NULL AND expires_at > {$nowSql} ORDER BY id DESC LIMIT 1");
        $stmt->execute([(int)$user['id']]);
        $reset = $stmt->fetch();
        if (!$reset || !password_verify($code, $reset['code_hash'])) {
            rs_json(['ok' => false, 'error' => 'Invalid or expired reset code.'], 401);
        }
        $userId = (int)$user['id'];
    }
    // New password + revoke every existing session (session_version bump).
    $upd = $db->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?');
    $upd->execute([password_hash($pass, PASSWORD_DEFAULT), $userId]);
    // Consume this reset and invalidate any other outstanding ones.
    $used = $db->prepare('UPDATE password_resets SET used_at = CURRENT_TIMESTAMP WHERE user_id = ? AND used_at IS NULL');
    $used->execute([$userId]);
    rs_login_clear_failures($userEmail);
    rs_json(['ok' => true, 'message' => 'Password updated. Please log in with your new password.']);
}

rs_json(['ok' => false, 'error' => 'Unknown action.'], 400);
