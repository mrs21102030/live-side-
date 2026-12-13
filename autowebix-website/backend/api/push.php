<?php
// Web Push subscription API (dashboards only — always authenticated).
//   GET  ?action=status      → { publicKey, subscribed, prefs }
//   POST ?action=subscribe   → store this device's subscription
//   POST ?action=unsubscribe → remove this device's subscription
//   POST ?action=prefs       → save push/sound/vibrate preferences
//   POST ?action=test        → send a test notification to own devices
//   POST ?action=setup       → admin only: ensure VAPID keys exist
require __DIR__ . '/../lib.php';

$user = rs_require_user();
// App separation: a session from the other app cannot manage push here.
$appMode = rs_app_mode();
if (($appMode === 'admin' && ($user['role'] ?? '') !== 'admin') || ($appMode === 'client' && ($user['role'] ?? '') === 'admin')) {
    rs_json(['ok' => false, 'error' => 'This account cannot be used in this app.', 'code' => 'app_mode'], 403);
}
$uid = (int)$user['id'];
$db = rs_db();
rs_push_ensure_schema($db);
$action = (string)($_GET['action'] ?? 'status');

if ($action === 'status') {
    $vapid = rs_push_vapid();
    $stmt = $db->prepare('SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?');
    $stmt->execute([$uid]);
    $devices = (int)$stmt->fetchColumn();
    rs_json([
        'ok' => true,
        'publicKey' => $vapid['public'] ?? '',
        'subscribed' => $devices > 0,
        'devices' => $devices,
        'prefs' => rs_push_prefs_for($db, $uid),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') rs_json(['ok' => false, 'error' => 'Method not allowed.'], 405);
$in = rs_input();
rs_csrf_check($in);
rs_throttle('pushapi', 30, 600);

if ($action === 'subscribe') {
    $endpoint = trim((string)($in['endpoint'] ?? ''));
    $p256dh = trim((string)($in['p256dh'] ?? ''));
    $auth = trim((string)($in['auth'] ?? ''));
    if ($endpoint === '' || strlen($endpoint) > 768 || !rs_push_endpoint_allowed($endpoint)) {
        rs_json(['ok' => false, 'error' => 'Invalid push endpoint.'], 422);
    }
    $uaKey = rs_push_b64url_decode($p256dh);
    $authKey = rs_push_b64url_decode($auth);
    if ($uaKey === null || strlen($uaKey) !== 65 || $uaKey[0] !== "\x04" || $authKey === null || strlen($authKey) < 16) {
        rs_json(['ok' => false, 'error' => 'Invalid subscription keys.'], 422);
    }
    $role = (($user['role'] ?? '') === 'admin') ? 'admin' : 'client';
    // One row per endpoint: re-subscribing (or another user on the same
    // browser) moves the endpoint to the current account.
    $driver = (string)(rs_config()['db_driver'] ?? 'mysql');
    if ($driver === 'sqlite') {
        $stmt = $db->prepare('INSERT INTO push_subscriptions (user_id, role, endpoint, p256dh, auth) VALUES (?, ?, ?, ?, ?) ON CONFLICT(endpoint) DO UPDATE SET user_id = excluded.user_id, role = excluded.role, p256dh = excluded.p256dh, auth = excluded.auth');
    } else {
        $stmt = $db->prepare('INSERT INTO push_subscriptions (user_id, role, endpoint, p256dh, auth) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), role = VALUES(role), p256dh = VALUES(p256dh), auth = VALUES(auth)');
    }
    $stmt->execute([$uid, $role, $endpoint, $p256dh, $auth]);
    // Subscribing again means notifications are wanted: turn the pref on.
    $db->prepare($driver === 'sqlite'
        ? 'INSERT INTO push_prefs (user_id, push_enabled) VALUES (?, 1) ON CONFLICT(user_id) DO UPDATE SET push_enabled = 1'
        : 'INSERT INTO push_prefs (user_id, push_enabled) VALUES (?, 1) ON DUPLICATE KEY UPDATE push_enabled = 1'
    )->execute([$uid]);
    $cnt = $db->prepare('SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?');
    $cnt->execute([$uid]);
    rs_json(['ok' => true, 'message' => 'Notifications enabled on this device.', 'devices' => (int)$cnt->fetchColumn()]);
}

if ($action === 'unsubscribe') {
    $endpoint = trim((string)($in['endpoint'] ?? ''));
    if ($endpoint !== '') {
        $db->prepare('DELETE FROM push_subscriptions WHERE endpoint = ? AND user_id = ?')->execute([$endpoint, $uid]);
    } else {
        $db->prepare('DELETE FROM push_subscriptions WHERE user_id = ?')->execute([$uid]);
    }
    rs_json(['ok' => true, 'message' => 'Notifications turned off on this device.']);
}

if ($action === 'prefs') {
    $cur = rs_push_prefs_for($db, $uid);
    $push = array_key_exists('push_enabled', $in) ? (!empty($in['push_enabled']) ? 1 : 0) : ($cur['push_enabled'] ? 1 : 0);
    $sound = array_key_exists('sound', $in) ? (!empty($in['sound']) ? 1 : 0) : ($cur['sound'] ? 1 : 0);
    $vibrate = array_key_exists('vibrate', $in) ? (!empty($in['vibrate']) ? 1 : 0) : ($cur['vibrate'] ? 1 : 0);
    $driver = (string)(rs_config()['db_driver'] ?? 'mysql');
    $db->prepare($driver === 'sqlite'
        ? 'INSERT INTO push_prefs (user_id, push_enabled, sound, vibrate) VALUES (?, ?, ?, ?) ON CONFLICT(user_id) DO UPDATE SET push_enabled = excluded.push_enabled, sound = excluded.sound, vibrate = excluded.vibrate'
        : 'INSERT INTO push_prefs (user_id, push_enabled, sound, vibrate) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE push_enabled = VALUES(push_enabled), sound = VALUES(sound), vibrate = VALUES(vibrate)'
    )->execute([$uid, $push, $sound, $vibrate]);
    rs_json(['ok' => true, 'prefs' => rs_push_prefs_for($db, $uid)]);
}

if ($action === 'test') {
    $dash = (($user['role'] ?? '') === 'admin') ? '/admin-dashboard?view=overview' : '/client-dashboard?view=overview';
    $r = rs_push_to_users_report([$uid], 'AutoWebix notifications are on', 'This is a test notification. New enquiries, chat replies and project updates will arrive like this.', $dash, 'test', 'test', 300, 'high');
    if ($r['devices'] === 0) {
        rs_json(['ok' => false, 'error' => 'No active notification device found. Turn notifications on first, then try again.', 'devices' => 0, 'sent' => 0, 'failed' => 0], 422);
    }
    if ($r['sent'] === 0) {
        // Devices exist but the push service refused every send (dead
        // subscription, key mismatch, transport failure). Say so plainly
        // instead of claiming no device exists.
        rs_json(['ok' => false, 'error' => 'The test could not be delivered to your device. Please turn notifications off and on again, then retry.', 'devices' => $r['devices'], 'sent' => 0, 'failed' => $r['failed']], 502);
    }
    rs_json(['ok' => true, 'message' => 'Test notification sent to ' . $r['sent'] . ' device' . ($r['sent'] === 1 ? '' : 's') . '. If it does not appear, check the notification settings for the AutoWebix app on your phone.', 'devices' => $r['devices'], 'sent' => $r['sent'], 'failed' => $r['failed']]);
}

if ($action === 'setup') {
    if (($user['role'] ?? '') !== 'admin') rs_json(['ok' => false, 'error' => 'Admin access required.'], 403);
    $setup = rs_push_setup();
    if ($setup === null) rs_json(['ok' => false, 'error' => 'Push keys could not be created on this server (OpenSSL EC unavailable).'], 500);
    rs_json(['ok' => true, 'publicKey' => $setup['public'], 'subject' => $setup['subject'], 'message' => 'Push keys are ready.']);
}

rs_json(['ok' => false, 'error' => 'Unknown action.'], 400);
