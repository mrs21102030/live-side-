<?php
require __DIR__ . '/../lib.php';

// Chat attachment download (Workstream E2). A file is served only to a
// signed-in user who owns the conversation it belongs to (admins may
// open any client's attachment). Direct access to backend/uploads is
// denied by .htaccess; this endpoint is the only way in.
$user = rs_current_user();
if (!$user) {
    rs_json(['ok' => false, 'error' => 'Please sign in first.'], 401);
}
if (rs_user_is_disabled($user)) {
    rs_json(['ok' => false, 'error' => 'This account is disabled. Please contact AutoWebix support.'], 403);
}
// App separation: a session from the other app cannot use this endpoint.
$appMode = rs_app_mode();
if (($appMode === 'admin' && ($user['role'] ?? '') !== 'admin') || ($appMode === 'client' && ($user['role'] ?? '') === 'admin')) {
    rs_json(['ok' => false, 'error' => 'This account cannot be used in this app.', 'code' => 'app_mode'], 403);
}

$db = rs_db();
rs_ensure_dataflow_schema($db);

$messageId = (int)($_GET['message_id'] ?? 0);
if ($messageId <= 0) {
    rs_json(['ok' => false, 'error' => 'Attachment not found.'], 404);
}

$stmt = $db->prepare('SELECT user_id, attachment_name, attachment_file, attachment_size, attachment_mime FROM messages WHERE id = ?');
$stmt->execute([$messageId]);
$msg = $stmt->fetch();
if (!$msg || (string)$msg['attachment_file'] === '') {
    rs_json(['ok' => false, 'error' => 'Attachment not found.'], 404);
}
if (($user['role'] ?? '') !== 'admin' && (int)$msg['user_id'] !== (int)$user['id']) {
    rs_json(['ok' => false, 'error' => 'You can only open attachments from your own conversation.'], 403);
}

$file = basename((string)$msg['attachment_file']);
$path = rs_attachment_dir() . '/' . $file;
if (!is_file($path)) {
    rs_json(['ok' => false, 'error' => 'Attachment not found.'], 404);
}

$mimes = rs_attachment_mimes();
$mime = (string)$msg['attachment_mime'];
if (!in_array($mime, $mimes, true)) $mime = 'application/octet-stream';
$name = (string)$msg['attachment_name'];
if ($name === '') $name = $file;
$inline = strpos($mime, 'image/') === 0;

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
    . '; filename="' . str_replace('"', '', $name) . '"'
    . "; filename*=UTF-8''" . rawurlencode($name));
readfile($path);
exit;
