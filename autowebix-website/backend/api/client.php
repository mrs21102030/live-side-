<?php
require __DIR__ . '/../lib.php';

// Client area only: admin sessions are denied here (403) and sent to the
// admin dashboard; anonymous requests get 401.
$user = rs_require_client();
$uid = (int)$user['id'];
$db = rs_db();
rs_ensure_dataflow_schema($db);
$action = (string)($_GET['action'] ?? 'data');

// Chat privacy / IDOR guard: a client can only ever touch their own thread
// (threads are keyed by user id). Any attempt to name another client's
// thread or message is denied with 403 instead of being silently ignored.
function rs_assert_own_thread(array $src, int $uid, PDO $db): void {
    foreach (['user_id', 'thread_id', 'client_id'] as $k) {
        if (isset($src[$k]) && (int)$src[$k] !== $uid) {
            rs_json(['ok' => false, 'error' => 'You can only access your own conversation.'], 403);
        }
    }
    if (isset($src['message_id'])) {
        $stmt = $db->prepare('SELECT id FROM messages WHERE id = ? AND user_id = ?');
        $stmt->execute([(int)$src['message_id'], $uid]);
        if (!$stmt->fetch()) {
            rs_json(['ok' => false, 'error' => 'You can only access your own conversation.'], 403);
        }
    }
}
rs_assert_own_thread($_GET, $uid, $db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = rs_input();
    rs_csrf_check($in);
    rs_assert_own_thread($in, $uid, $db);
    rs_throttle('clientpost', 20, 600);

    if ($action === 'message') {
        $body = rs_clean((string)($in['body'] ?? ''), 5000);
        $att = rs_store_attachment();
        if ($body === '' && $att === null) rs_json(['ok' => false, 'error' => 'Please write a message first.'], 422);
        $stmt = $db->prepare('INSERT INTO messages (user_id, sender, body, attachment_name, attachment_file, attachment_size, attachment_mime) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$uid, 'client', $body, $att['name'] ?? '', $att['file'] ?? '', $att['size'] ?? 0, $att['mime'] ?? '']);
        $note = $body !== '' ? $body : '(no text)';
        if ($att !== null) $note .= "\n\nAttachment: {$att['name']} (open it in the admin dashboard chat)";
        rs_notify('New client message — ' . $user['name'], "From: {$user['name']} ({$user['email']})\n\n{$note}", $user['email']);
        rs_push_on_client_message($user, $body, $att !== null);
        rs_json(['ok' => true, 'message' => 'Message sent.']);
    }

    if ($action === 'messages-read') {
        $stmt = $db->prepare("UPDATE messages SET is_read = 1 WHERE user_id = ? AND sender = 'team' AND is_read = 0");
        $stmt->execute([$uid]);
        rs_json(['ok' => true, 'message' => 'Marked as read.']);
    }

    if ($action === 'change-request') {
        $title = rs_clean((string)($in['title'] ?? ''), 190);
        $details = rs_clean((string)($in['details'] ?? ''), 5000);
        $priority = rs_clean((string)($in['priority'] ?? 'Normal'), 20);
        if (!in_array($priority, ['Low', 'Normal', 'High', 'Urgent'], true)) $priority = 'Normal';
        if ($title === '') rs_json(['ok' => false, 'error' => 'Please add a title for your change request.'], 422);
        // Project reference: accept a numeric project id (preferred) or the
        // dashboard's "PRJ-<id>" label; ownership is always verified.
        $projectLabel = '';
        $rawProject = $in['project_id'] ?? ($in['project'] ?? '');
        $projectId = 0;
        if (is_numeric($rawProject)) $projectId = (int)$rawProject;
        elseif (is_string($rawProject) && preg_match('/^PRJ-(\d+)$/', trim($rawProject), $mm) === 1) $projectId = (int)$mm[1];
        if ($projectId > 0) {
            $pchk = $db->prepare('SELECT id, title FROM projects WHERE id = ? AND user_id = ?');
            $pchk->execute([$projectId, $uid]);
            $proj = $pchk->fetch();
            if (!$proj) rs_json(['ok' => false, 'error' => 'That project does not belong to your account.'], 403);
            $projectLabel = 'PRJ-' . $projectId . ' — ' . $proj['title'];
        } elseif (is_string($rawProject) && trim($rawProject) !== '' && trim($rawProject) !== 'PRJ-NEW') {
            rs_json(['ok' => false, 'error' => 'Please choose one of your projects for this change request.'], 422);
        }
        $body = "Change request: {$title}"
            . ($projectLabel !== '' ? "\nProject: {$projectLabel}" : '')
            . "\nPriority: {$priority}"
            . ($details !== '' ? "\n\n{$details}" : '');
        $stmt = $db->prepare('INSERT INTO messages (user_id, sender, subject, body, status) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$uid, 'client', 'Change request', $body, 'Pending Review']);
        rs_notify('New change request — ' . $user['name'], "From: {$user['name']} ({$user['email']})\n\n{$body}", $user['email']);
        rs_push_on_change_request($user, $title);
        rs_json(['ok' => true, 'message' => 'Change request submitted.']);
    }

    if ($action === 'profile') {
        $name = rs_clean((string)($in['name'] ?? $user['name']), 120);
        $phone = rs_clean((string)($in['phone'] ?? ''), 40);
        $company = rs_clean((string)($in['company'] ?? ($user['company'] ?? '')), 120);
        $city = rs_clean((string)($in['city'] ?? ($user['city'] ?? '')), 80);
        if ($name === '') rs_json(['ok' => false, 'error' => 'Name cannot be empty.'], 422);
        if (!rs_valid_phone($phone)) rs_json(['ok' => false, 'error' => 'Please enter a valid phone number.'], 422);
        $stmt = $db->prepare('UPDATE users SET name = ?, phone = ?, company = ?, city = ? WHERE id = ?');
        $stmt->execute([$name, $phone, $company, $city, $uid]);
        rs_json(['ok' => true, 'user' => rs_current_user(), 'message' => 'Profile updated.']);
    }

    if ($action === 'password') {
        $current = (string)($in['current'] ?? '');
        $next = (string)($in['next'] ?? '');
        if (strlen($next) < 8 || strlen($next) > 1024) rs_json(['ok' => false, 'error' => 'New password must be at least 8 characters.'], 422);
        $stmt = $db->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $row = $stmt->fetch();
        if (!$row || !password_verify($current, $row['password_hash'])) {
            rs_json(['ok' => false, 'error' => 'Current password is incorrect.'], 401);
        }
        // Bump session_version so other sessions are revoked; this session
        // is re-stamped with the new version and stays valid.
        $upd = $db->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?');
        $upd->execute([password_hash($next, PASSWORD_DEFAULT), $uid]);
        $sv = $db->prepare('SELECT session_version FROM users WHERE id = ?');
        $sv->execute([$uid]);
        $_SESSION['sv'] = (int)($sv->fetch()['session_version'] ?? 0);
        // Privilege change: rotate session id + CSRF token.
        rs_regenerate_session();
        rs_json(['ok' => true, 'message' => 'Password updated.', 'csrf' => rs_csrf_token()]);
    }

    rs_json(['ok' => false, 'error' => 'Unknown action.'], 400);
}

// GET: full client data bundle — only this client's rows, ever.
$stmt = $db->prepare('SELECT id, title, service, status, progress, summary, deadline, created_at, updated_at FROM projects WHERE user_id = ? ORDER BY id DESC');
$stmt->execute([$uid]);
$projects = $stmt->fetchAll();

$stmt = $db->prepare('SELECT id, project_id, title, amount, status, due_date, created_at FROM invoices WHERE user_id = ? ORDER BY id DESC');
$stmt->execute([$uid]);
$invoices = $stmt->fetchAll();

$stmt = $db->prepare('SELECT id, sender, subject, body, status, is_read, attachment_name, attachment_size, attachment_mime, created_at FROM messages WHERE user_id = ? ORDER BY id ASC');
$stmt->execute([$uid]);
$messages = $stmt->fetchAll();

// Website enquiries linked to this account by email: a visitor who later
// signs up with the same email sees their enquiry status here. Emails are
// stored normalized (lowercase) on both sides, so the match is exact.
// Privacy guard: registration does not verify mailbox ownership, so the
// message body of enquiries sent BEFORE this account existed is masked
// (status/service/date still show). Post-registration enquiries show fully.
$stmt = $db->prepare('SELECT id, service, message, source, status, created_at FROM leads WHERE email = ? ORDER BY id DESC LIMIT 50');
$stmt->execute([rs_normalize_email((string)$user['email'])]);
$enquiries = $stmt->fetchAll();
foreach ($enquiries as &$enq) {
    if (strcmp((string)$enq['created_at'], (string)$user['created_at']) < 0) $enq['message'] = '';
}
unset($enq);

$unread = 0;
foreach ($messages as $m) {
    if ($m['sender'] === 'team' && !(int)$m['is_read']) $unread++;
}

rs_json([
    'ok' => true,
    'user' => $user,
    'projects' => $projects,
    'invoices' => $invoices,
    'messages' => $messages,
    'enquiries' => $enquiries,
    'unread' => $unread,
    'csrf' => rs_csrf_token(),
]);
