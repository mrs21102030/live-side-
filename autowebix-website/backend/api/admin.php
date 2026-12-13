<?php
require __DIR__ . '/../lib.php';

$admin = rs_require_admin();
rs_ensure_auth_columns(rs_db());
$db = rs_db();
rs_ensure_dataflow_schema($db);
$action = (string)($_GET['action'] ?? 'data');

// Shared guard: the target row must be a real client account (never an
// admin, never a made-up id) before any client-scoped write runs.
function rs_admin_require_client(PDO $db, int $userId): array {
    $u = $db->prepare("SELECT id, name, email FROM users WHERE id = ? AND role = 'client'");
    $u->execute([$userId]);
    $client = $u->fetch();
    if (!$client) rs_json(['ok' => false, 'error' => 'Client not found.'], 404);
    return $client;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = rs_input();
    rs_csrf_check($in);
    rs_throttle('adminpost', 60, 600);

    if ($action === 'lead-status') {
        $id = (int)($in['id'] ?? 0);
        $status = (string)($in['status'] ?? '');
        if (!in_array($status, ['New', 'Contacted', 'Qualified', 'Closed'], true)) {
            rs_json(['ok' => false, 'error' => 'Invalid status.'], 422);
        }
        $chk = $db->prepare('SELECT id FROM leads WHERE id = ?');
        $chk->execute([$id]);
        if (!$chk->fetch()) rs_json(['ok' => false, 'error' => 'Lead not found.'], 404);
        $stmt = $db->prepare('UPDATE leads SET status = ? WHERE id = ?');
        $stmt->execute([$status, $id]);
        rs_json(['ok' => true, 'message' => 'Lead updated.']);
    }

    if ($action === 'lead-reply') {
        $id = (int)($in['id'] ?? 0);
        $body = rs_clean((string)($in['body'] ?? ''), 5000);
        if ($body === '') rs_json(['ok' => false, 'error' => 'Reply cannot be empty.'], 422);
        $stmt = $db->prepare('SELECT name, email FROM leads WHERE id = ?');
        $stmt->execute([$id]);
        $lead = $stmt->fetch();
        if (!$lead) rs_json(['ok' => false, 'error' => 'Lead not found.'], 404);
        rs_send_mail($lead['email'], 'Re: Your enquiry to AutoWebix',
            "Hello {$lead['name']},\n\n{$body}\n\n— AutoWebix Team\ninfo@autowebix.com · WhatsApp +92 307 7445897",
            rs_mail_template('Reply from AutoWebix', 'Hello ' . htmlspecialchars((string)$lead['name'], ENT_QUOTES, 'UTF-8') . ',<br><br>' . nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')), 'Discuss Your Project', rs_site_url() . '/contact', 'You are receiving this reply because you sent an enquiry to AutoWebix.'));
        // Persist the reply so the admin thread survives reloads/polling.
        $ins = $db->prepare('INSERT INTO lead_replies (lead_id, body) VALUES (?, ?)');
        $ins->execute([$id, $body]);
        $upd = $db->prepare("UPDATE leads SET status = 'Contacted' WHERE id = ? AND status = 'New'");
        $upd->execute([$id]);
        rs_json(['ok' => true, 'message' => 'Reply sent.']);
    }

    if ($action === 'lead-delete') {
        $id = (int)($in['id'] ?? 0);
        $chk = $db->prepare('SELECT id FROM leads WHERE id = ?');
        $chk->execute([$id]);
        if (!$chk->fetch()) rs_json(['ok' => false, 'error' => 'Lead not found.'], 404);
        $stmt = $db->prepare('DELETE FROM leads WHERE id = ?');
        $stmt->execute([$id]);
        rs_json(['ok' => true, 'message' => 'Lead deleted.']);
    }

    if ($action === 'lead-convert') {
        $id = (int)($in['id'] ?? 0);
        $stmt = $db->prepare('SELECT name, email, phone, service, message FROM leads WHERE id = ?');
        $stmt->execute([$id]);
        $lead = $stmt->fetch();
        if (!$lead) rs_json(['ok' => false, 'error' => 'Lead not found.'], 404);
        $lead['email'] = rs_normalize_email((string)$lead['email']);
        $check = $db->prepare('SELECT id FROM users WHERE email = ?');
        $check->execute([$lead['email']]);
        $existing = $check->fetch();
        if ($existing) {
            $userId = (int)$existing['id'];
        } else {
            $temp = bin2hex(random_bytes(16));
            try {
                $ins = $db->prepare('INSERT INTO users (name, email, phone, password_hash, role, email_verified) VALUES (?, ?, ?, ?, ?, 1)');
                $ins->execute([$lead['name'], $lead['email'], $lead['phone'], password_hash($temp, PASSWORD_DEFAULT), 'client']);
                $userId = (int)$db->lastInsertId();
            } catch (PDOException $e) {
                // UNIQUE(email) race: account appeared in parallel; reuse it.
                if ((string)$e->getCode() !== '23000') throw $e;
                $check->execute([$lead['email']]);
                $existing = $check->fetch();
                if (!$existing) throw $e;
                $userId = (int)$existing['id'];
                $upd = $db->prepare("UPDATE leads SET status = 'Qualified' WHERE id = ?");
                $upd->execute([$id]);
                rs_json(['ok' => true, 'user_id' => $userId, 'message' => 'Client account already existed for this email.']);
            }
            $code = (string)random_int(100000, 999999);
            $token = bin2hex(random_bytes(32));
            $exp = date('Y-m-d H:i:s', time() + 86400);
            $r = $db->prepare('INSERT INTO password_resets (user_id, code_hash, token_hash, expires_at) VALUES (?, ?, ?, ?)');
            $r->execute([$userId, password_hash($code, PASSWORD_DEFAULT), hash('sha256', $token), $exp]);
            $link = rs_site_url() . '/reset-password?token=' . $token;
            rs_send_mail($lead['email'], 'Welcome to AutoWebix — set your portal password',
                "Hello {$lead['name']},\n\nWelcome to AutoWebix! Your client portal account is ready.\n\nSet your password here:\n{$link}\n\nOr use this 6-digit code on the Forgot Password page:\n\n    {$code}\n\nThe link and code expire in 24 hours.\n\n— AutoWebix Team\nMultan, Pakistan · info@autowebix.com · WhatsApp +92 307 7445897",
                rs_mail_template('Welcome to AutoWebix', 'Hello ' . htmlspecialchars((string)$lead['name'], ENT_QUOTES, 'UTF-8') . ',<br><br>Your AutoWebix client portal account is ready. Set your password with the button below — or enter the 6-digit code on the Forgot Password page — to open your dashboard.', 'Set My Password', $link, 'The link and code expire in 24 hours. If you were not expecting this email, please contact us at info@autowebix.com.', $code));
        }
        $upd = $db->prepare("UPDATE leads SET status = 'Qualified' WHERE id = ?");
        $upd->execute([$id]);
        rs_json(['ok' => true, 'user_id' => $userId, 'message' => 'Client account created and welcome email sent.']);
    }

    if ($action === 'client-create') {
        $name = rs_clean((string)($in['name'] ?? ''), 120);
        $email = rs_normalize_email((string)($in['email'] ?? ''));
        $phone = rs_clean((string)($in['phone'] ?? ''), 40);
        $company = rs_clean((string)($in['company'] ?? ''), 120);
        $city = rs_clean((string)($in['city'] ?? ''), 80);
        if ($name === '' || !rs_valid_email($email)) rs_json(['ok' => false, 'error' => 'Client name and a valid email are required.'], 422);
        if (!rs_valid_phone($phone)) rs_json(['ok' => false, 'error' => 'Please enter a valid phone number.'], 422);
        // Validate the optional first project up front so a bad deadline
        // cannot leave a half-created client behind.
        $projectTitle = rs_clean((string)($in['project_title'] ?? ''), 190);
        $deadline = rs_clean((string)($in['deadline'] ?? ''), 10);
        if ($projectTitle !== '' && !rs_valid_date_or_empty($deadline)) rs_json(['ok' => false, 'error' => 'Deadline must be a valid date (YYYY-MM-DD).'], 422);
        $check = $db->prepare('SELECT id FROM users WHERE email = ?');
        $check->execute([$email]);
        if ($check->fetch()) rs_json(['ok' => false, 'error' => 'A client account already exists for this email.'], 409);
        $temp = bin2hex(random_bytes(16));
        try {
            $ins = $db->prepare('INSERT INTO users (name, email, phone, company, city, password_hash, role, email_verified) VALUES (?, ?, ?, ?, ?, ?, ?, 1)');
            $ins->execute([$name, $email, $phone, $company, $city, password_hash($temp, PASSWORD_DEFAULT), 'client']);
            $userId = (int)$db->lastInsertId();
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') rs_json(['ok' => false, 'error' => 'A client account already exists for this email.'], 409);
            throw $e;
        }
        // Optional first project + invoice in the same step (admin Add Client flow).
        $projectId = null;
        if ($projectTitle !== '') {
            $service = rs_clean((string)($in['service'] ?? ''), 120);
            $ps = $db->prepare('INSERT INTO projects (user_id, title, service, summary, deadline) VALUES (?, ?, ?, ?, ?)');
            $ps->execute([$userId, $projectTitle, $service, rs_clean((string)($in['project_summary'] ?? ''), 5000), $deadline !== '' ? $deadline : null]);
            $projectId = (int)$db->lastInsertId();
            $amount = (float)($in['amount'] ?? 0);
            if ($amount > 0) {
                $paid = ((string)($in['paid'] ?? '') === '1' || (string)($in['paid'] ?? '') === 'paid') ? 'paid' : 'pending';
                $is = $db->prepare('INSERT INTO invoices (user_id, project_id, title, amount, status) VALUES (?, ?, ?, ?, ?)');
                $is->execute([$userId, $projectId, $projectTitle, $amount, $paid]);
            }
        }
        $note = rs_clean((string)($in['note'] ?? ''), 5000);
        if ($note !== '') {
            $ns = $db->prepare('INSERT INTO client_notes (user_id, body) VALUES (?, ?)');
            $ns->execute([$userId, $note]);
        }
        $code = (string)random_int(100000, 999999);
        $token = bin2hex(random_bytes(32));
        $exp = date('Y-m-d H:i:s', time() + 86400);
        $r = $db->prepare('INSERT INTO password_resets (user_id, code_hash, token_hash, expires_at) VALUES (?, ?, ?, ?)');
        $r->execute([$userId, password_hash($code, PASSWORD_DEFAULT), hash('sha256', $token), $exp]);
        $link = rs_site_url() . '/reset-password?token=' . $token;
        rs_send_mail($email, 'Welcome to AutoWebix — set your portal password',
            "Hello {$name},\n\nWelcome to AutoWebix! Your client portal account is ready.\n\nSet your password here:\n{$link}\n\nOr use this 6-digit code on the Forgot Password page:\n\n    {$code}\n\nThe link and code expire in 24 hours.\n\n— AutoWebix Team\nMultan, Pakistan · info@autowebix.com · WhatsApp +92 307 7445897",
            rs_mail_template('Welcome to AutoWebix', 'Hello ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ',<br><br>Your AutoWebix client portal account is ready. Set your password with the button below — or enter the 6-digit code on the Forgot Password page — to open your dashboard.', 'Set My Password', $link, 'The link and code expire in 24 hours. If you were not expecting this email, please contact us at info@autowebix.com.', $code));
        rs_json(['ok' => true, 'user_id' => $userId, 'project_id' => $projectId, 'message' => 'Client created and welcome email sent.']);
    }

    if ($action === 'client-update') {
        $userId = (int)($in['user_id'] ?? 0);
        rs_admin_require_client($db, $userId);
        $name = rs_clean((string)($in['name'] ?? ''), 120);
        $email = rs_normalize_email((string)($in['email'] ?? ''));
        $phone = rs_clean((string)($in['phone'] ?? ''), 40);
        $company = rs_clean((string)($in['company'] ?? ''), 120);
        $city = rs_clean((string)($in['city'] ?? ''), 80);
        if ($name === '' || !rs_valid_email($email)) rs_json(['ok' => false, 'error' => 'Client name and a valid email are required.'], 422);
        if (!rs_valid_phone($phone)) rs_json(['ok' => false, 'error' => 'Please enter a valid phone number.'], 422);
        $dup = $db->prepare('SELECT id FROM users WHERE email = ? AND id <> ?');
        $dup->execute([$email, $userId]);
        if ($dup->fetch()) rs_json(['ok' => false, 'error' => 'Another account already uses this email.'], 409);
        try {
            $stmt = $db->prepare('UPDATE users SET name = ?, email = ?, phone = ?, company = ?, city = ? WHERE id = ?');
            $stmt->execute([$name, $email, $phone, $company, $city, $userId]);
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') rs_json(['ok' => false, 'error' => 'Another account already uses this email.'], 409);
            throw $e;
        }
        rs_json(['ok' => true, 'message' => 'Client updated.']);
    }

    if ($action === 'project-create') {
        $userId = (int)($in['user_id'] ?? 0);
        $title = rs_clean((string)($in['title'] ?? ''), 190);
        $service = rs_clean((string)($in['service'] ?? ''), 120);
        $summary = rs_clean((string)($in['summary'] ?? ''), 5000);
        $status = rs_clean((string)($in['status'] ?? 'In Progress'), 40);
        $progress = max(0, min(100, (int)($in['progress'] ?? 0)));
        $deadline = rs_clean((string)($in['deadline'] ?? ''), 10);
        if ($userId <= 0 || $title === '') rs_json(['ok' => false, 'error' => 'Client and project title are required.'], 422);
        if (!in_array($status, rs_project_statuses(), true)) rs_json(['ok' => false, 'error' => 'Invalid project status.'], 422);
        if (!rs_valid_date_or_empty($deadline)) rs_json(['ok' => false, 'error' => 'Deadline must be a valid date (YYYY-MM-DD).'], 422);
        if ($status === 'Completed' || $status === 'Delivered') $progress = 100;
        rs_admin_require_client($db, $userId);
        $stmt = $db->prepare('INSERT INTO projects (user_id, title, service, status, progress, summary, deadline) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $title, $service, $status, $progress, $summary, $deadline !== '' ? $deadline : null]);
        $newProjectId = (int)$db->lastInsertId();
        rs_push_on_project($userId, $newProjectId, $title, $status, $progress, true);
        rs_json(['ok' => true, 'id' => $newProjectId, 'message' => 'Project created.']);
    }

    if ($action === 'project-update') {
        $id = (int)($in['id'] ?? 0);
        $chk = $db->prepare('SELECT id, user_id, title, service, status, progress, summary, deadline FROM projects WHERE id = ?');
        $chk->execute([$id]);
        $proj = $chk->fetch();
        if (!$proj) rs_json(['ok' => false, 'error' => 'Project not found.'], 404);
        $title = array_key_exists('title', $in) ? rs_clean((string)$in['title'], 190) : (string)$proj['title'];
        $service = array_key_exists('service', $in) ? rs_clean((string)$in['service'], 120) : (string)$proj['service'];
        $summary = array_key_exists('summary', $in) ? rs_clean((string)$in['summary'], 5000) : (string)$proj['summary'];
        $status = array_key_exists('status', $in) ? rs_clean((string)$in['status'], 40) : (string)$proj['status'];
        $progress = array_key_exists('progress', $in) ? max(0, min(100, (int)$in['progress'])) : (int)$proj['progress'];
        $deadline = array_key_exists('deadline', $in) ? rs_clean((string)$in['deadline'], 10) : (string)($proj['deadline'] ?? '');
        if ($title === '') rs_json(['ok' => false, 'error' => 'Project title cannot be empty.'], 422);
        if (!in_array($status, rs_project_statuses(), true)) rs_json(['ok' => false, 'error' => 'Invalid project status.'], 422);
        if (!rs_valid_date_or_empty($deadline)) rs_json(['ok' => false, 'error' => 'Deadline must be a valid date (YYYY-MM-DD).'], 422);
        if ($status === 'Completed' || $status === 'Delivered') $progress = 100;
        if ($status === 'Not Started') $progress = 0;
        $stmt = $db->prepare('UPDATE projects SET title = ?, service = ?, status = ?, progress = ?, summary = ?, deadline = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $stmt->execute([$title, $service, $status, $progress, $summary, $deadline !== '' ? $deadline : null, $id]);
        if ($status !== (string)$proj['status'] || $progress !== (int)$proj['progress']) {
            rs_push_on_project((int)$proj['user_id'], $id, $title, $status, $progress, false);
        }
        rs_json(['ok' => true, 'message' => 'Project updated.']);
    }

    if ($action === 'project-delete') {
        $id = (int)($in['id'] ?? 0);
        $chk = $db->prepare('SELECT id FROM projects WHERE id = ?');
        $chk->execute([$id]);
        if (!$chk->fetch()) rs_json(['ok' => false, 'error' => 'Project not found.'], 404);
        $stmt = $db->prepare('DELETE FROM projects WHERE id = ?');
        $stmt->execute([$id]);
        rs_json(['ok' => true, 'message' => 'Project deleted.']);
    }

    if ($action === 'invoice-create') {
        $userId = (int)($in['user_id'] ?? 0);
        $projectId = !empty($in['project_id']) ? (int)$in['project_id'] : null;
        $title = rs_clean((string)($in['title'] ?? ''), 190);
        $amount = (float)($in['amount'] ?? 0);
        $status = ((string)($in['status'] ?? 'pending') === 'paid') ? 'paid' : 'pending';
        $due = rs_clean((string)($in['due_date'] ?? ''), 10);
        if ($userId <= 0 || $amount <= 0) rs_json(['ok' => false, 'error' => 'Client and a positive amount are required.'], 422);
        if (!rs_valid_date_or_empty($due)) rs_json(['ok' => false, 'error' => 'Due date must be a valid date (YYYY-MM-DD).'], 422);
        rs_admin_require_client($db, $userId);
        if ($projectId !== null) {
            // An invoice may only reference a project owned by the same client.
            $pchk = $db->prepare('SELECT id FROM projects WHERE id = ? AND user_id = ?');
            $pchk->execute([$projectId, $userId]);
            if (!$pchk->fetch()) rs_json(['ok' => false, 'error' => 'That project does not belong to this client.'], 422);
        }
        $stmt = $db->prepare('INSERT INTO invoices (user_id, project_id, title, amount, status, due_date) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $projectId, $title, $amount, $status, $due !== '' ? $due : null]);
        $newInvoiceId = (int)$db->lastInsertId();
        rs_push_on_invoice($userId, $newInvoiceId, $title, $amount, $status);
        rs_json(['ok' => true, 'id' => $newInvoiceId, 'message' => 'Invoice created.']);
    }

    if ($action === 'invoice-update') {
        $id = (int)($in['id'] ?? 0);
        $chk = $db->prepare('SELECT id, user_id, title, amount, status, due_date FROM invoices WHERE id = ?');
        $chk->execute([$id]);
        $inv = $chk->fetch();
        if (!$inv) rs_json(['ok' => false, 'error' => 'Invoice not found.'], 404);
        $title = array_key_exists('title', $in) ? rs_clean((string)$in['title'], 190) : (string)$inv['title'];
        $amount = array_key_exists('amount', $in) ? (float)$in['amount'] : (float)$inv['amount'];
        $status = array_key_exists('status', $in) ? (((string)$in['status'] === 'paid') ? 'paid' : 'pending') : (string)$inv['status'];
        $due = array_key_exists('due_date', $in) ? rs_clean((string)$in['due_date'], 10) : (string)($inv['due_date'] ?? '');
        if ($amount <= 0) rs_json(['ok' => false, 'error' => 'Amount must be positive.'], 422);
        if (!rs_valid_date_or_empty($due)) rs_json(['ok' => false, 'error' => 'Due date must be a valid date (YYYY-MM-DD).'], 422);
        $stmt = $db->prepare('UPDATE invoices SET title = ?, amount = ?, status = ?, due_date = ? WHERE id = ?');
        $stmt->execute([$title, $amount, $status, $due !== '' ? $due : null, $id]);
        if ($status !== (string)$inv['status']) {
            rs_push_on_invoice((int)$inv['user_id'], $id, $title, $amount, $status, false);
        }
        rs_json(['ok' => true, 'message' => 'Invoice updated.']);
    }

    if ($action === 'invoice-delete') {
        $id = (int)($in['id'] ?? 0);
        $chk = $db->prepare('SELECT id FROM invoices WHERE id = ?');
        $chk->execute([$id]);
        if (!$chk->fetch()) rs_json(['ok' => false, 'error' => 'Invoice not found.'], 404);
        $stmt = $db->prepare('DELETE FROM invoices WHERE id = ?');
        $stmt->execute([$id]);
        rs_json(['ok' => true, 'message' => 'Invoice deleted.']);
    }

    if ($action === 'message-send') {
        $userId = (int)($in['user_id'] ?? 0);
        $body = rs_clean((string)($in['body'] ?? ''), 5000);
        $att = rs_store_attachment();
        if ($userId <= 0 || ($body === '' && $att === null)) rs_json(['ok' => false, 'error' => 'Client and message are required.'], 422);
        // Admin replies go only into that client's own thread: the target must
        // be an existing client account (never an admin or a made-up id).
        $client = rs_admin_require_client($db, $userId);
        $stmt = $db->prepare('INSERT INTO messages (user_id, sender, body, attachment_name, attachment_file, attachment_size, attachment_mime) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, 'team', $body, $att['name'] ?? '', $att['file'] ?? '', $att['size'] ?? 0, $att['mime'] ?? '']);
        $note = $body !== '' ? $body : 'We sent you a file.';
        if ($att !== null) $note .= "\n\nAttachment: {$att['name']} — open it in your AutoWebix dashboard chat.";
        rs_send_mail($client['email'], 'New message from AutoWebix',
            "Hello {$client['name']},\n\n{$note}\n\n— AutoWebix Team",
            rs_mail_template('New message from AutoWebix', 'Hello ' . htmlspecialchars((string)$client['name'], ENT_QUOTES, 'UTF-8') . ',<br><br>' . nl2br(htmlspecialchars($note, ENT_QUOTES, 'UTF-8')), 'Open Your Dashboard', rs_site_url() . '/login', 'Reply from your AutoWebix dashboard chat so we can keep everything in one place.'));
        rs_push_on_team_message($userId, $body, $att !== null);
        rs_json(['ok' => true, 'message' => 'Message sent.']);
    }

    if ($action === 'messages-read') {
        $userId = (int)($in['user_id'] ?? 0);
        rs_admin_require_client($db, $userId);
        $stmt = $db->prepare("UPDATE messages SET is_read = 1 WHERE user_id = ? AND sender = 'client' AND is_read = 0");
        $stmt->execute([$userId]);
        rs_json(['ok' => true, 'message' => 'Marked as read.']);
    }

    if ($action === 'change-status') {
        $id = (int)($in['id'] ?? 0);
        $status = rs_clean((string)($in['status'] ?? ''), 20);
        if (!in_array($status, ['Pending Review', 'In Progress', 'Completed'], true)) {
            rs_json(['ok' => false, 'error' => 'Invalid change-request status.'], 422);
        }
        $chk = $db->prepare("SELECT id, user_id FROM messages WHERE id = ? AND sender = 'client' AND subject = 'Change request'");
        $chk->execute([$id]);
        $changeRow = $chk->fetch();
        if (!$changeRow) rs_json(['ok' => false, 'error' => 'Change request not found.'], 404);
        $stmt = $db->prepare('UPDATE messages SET status = ? WHERE id = ?');
        $stmt->execute([$status, $id]);
        rs_push_on_change_status((int)$changeRow['user_id'], $status);
        rs_json(['ok' => true, 'message' => 'Change request updated.']);
    }

    if ($action === 'note-add') {
        $userId = (int)($in['user_id'] ?? 0);
        $body = rs_clean((string)($in['body'] ?? ''), 5000);
        if ($body === '') rs_json(['ok' => false, 'error' => 'Note cannot be empty.'], 422);
        rs_admin_require_client($db, $userId);
        $stmt = $db->prepare('INSERT INTO client_notes (user_id, body) VALUES (?, ?)');
        $stmt->execute([$userId, $body]);
        rs_json(['ok' => true, 'id' => (int)$db->lastInsertId(), 'message' => 'Note added.']);
    }

    if ($action === 'note-delete') {
        $id = (int)($in['id'] ?? 0);
        $chk = $db->prepare('SELECT id FROM client_notes WHERE id = ?');
        $chk->execute([$id]);
        if (!$chk->fetch()) rs_json(['ok' => false, 'error' => 'Note not found.'], 404);
        $stmt = $db->prepare('DELETE FROM client_notes WHERE id = ?');
        $stmt->execute([$id]);
        rs_json(['ok' => true, 'message' => 'Note deleted.']);
    }

    if ($action === 'subscriber-delete') {
        $id = (int)($in['id'] ?? 0);
        $chk = $db->prepare('SELECT id FROM subscribers WHERE id = ?');
        $chk->execute([$id]);
        if (!$chk->fetch()) rs_json(['ok' => false, 'error' => 'Subscriber not found.'], 404);
        $stmt = $db->prepare('DELETE FROM subscribers WHERE id = ?');
        $stmt->execute([$id]);
        rs_json(['ok' => true, 'message' => 'Subscriber removed.']);
    }

    if ($action === 'profile') {
        $name = rs_clean((string)($in['name'] ?? ''), 120);
        $phone = rs_clean((string)($in['phone'] ?? ''), 40);
        if ($name === '') rs_json(['ok' => false, 'error' => 'Name cannot be empty.'], 422);
        if (!rs_valid_phone($phone)) rs_json(['ok' => false, 'error' => 'Please enter a valid phone number.'], 422);
        $stmt = $db->prepare('UPDATE users SET name = ?, phone = ? WHERE id = ?');
        $stmt->execute([$name, $phone, (int)$admin['id']]);
        rs_json(['ok' => true, 'user' => rs_current_user(), 'message' => 'Profile updated.']);
    }

    if ($action === 'password') {
        $current = (string)($in['current'] ?? '');
        $next = (string)($in['next'] ?? '');
        if (strlen($next) < 10 || strlen($next) > 1024) rs_json(['ok' => false, 'error' => 'New admin password must be at least 10 characters.'], 422);
        $stmt = $db->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([(int)$admin['id']]);
        $row = $stmt->fetch();
        if (!$row || !password_verify($current, $row['password_hash'])) {
            rs_json(['ok' => false, 'error' => 'Current password is incorrect.'], 401);
        }
        $upd = $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $upd->execute([password_hash($next, PASSWORD_DEFAULT), (int)$admin['id']]);
        rs_regenerate_session();
        rs_json(['ok' => true, 'message' => 'Password updated.', 'csrf' => rs_csrf_token()]);
    }

    if ($action === 'settings-save') {
        $pairs = $in['settings'] ?? [];
        if (!is_array($pairs)) rs_json(['ok' => false, 'error' => 'Invalid settings payload.'], 422);
        $stmt = $db->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
        if ((rs_config()['db_driver'] ?? 'mysql') === 'sqlite') {
            $stmt = $db->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
        }
        foreach ($pairs as $k => $v) {
            $stmt->execute([rs_clean((string)$k, 80), rs_clean((string)$v, 2000)]);
        }
        rs_json(['ok' => true, 'message' => 'Settings saved.']);
    }

    rs_json(['ok' => false, 'error' => 'Unknown action.'], 400);
}

// GET: admin data bundle (every number below is a live DB count/sum)
$stats = [];
$stats['leads_total'] = (int)$db->query('SELECT COUNT(*) FROM leads')->fetchColumn();
$stats['leads_new'] = (int)$db->query("SELECT COUNT(*) FROM leads WHERE status = 'New'")->fetchColumn();
$stats['clients_total'] = (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'client'")->fetchColumn();
$stats['projects_total'] = (int)$db->query('SELECT COUNT(*) FROM projects')->fetchColumn();
$stats['projects_active'] = (int)$db->query("SELECT COUNT(*) FROM projects WHERE status NOT IN ('Completed','Delivered')")->fetchColumn();
$stats['subscribers_total'] = (int)$db->query('SELECT COUNT(*) FROM subscribers')->fetchColumn();
$stats['revenue_paid'] = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM invoices WHERE status = 'paid'")->fetchColumn();
$stats['revenue_pending'] = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM invoices WHERE status = 'pending'")->fetchColumn();
$stats['messages_unread'] = (int)$db->query("SELECT COUNT(*) FROM messages WHERE sender = 'client' AND is_read = 0")->fetchColumn();
$stats['change_requests_open'] = (int)$db->query("SELECT COUNT(*) FROM messages WHERE sender = 'client' AND subject = 'Change request' AND status <> 'Completed'")->fetchColumn();
$stats['leads_by_status'] = [];
foreach ($db->query('SELECT status, COUNT(*) AS c FROM leads GROUP BY status') as $r) {
    $stats['leads_by_status'][(string)$r['status']] = (int)$r['c'];
}
$stats['projects_by_status'] = [];
foreach ($db->query('SELECT status, COUNT(*) AS c FROM projects GROUP BY status') as $r) {
    $stats['projects_by_status'][(string)$r['status']] = (int)$r['c'];
}

$leads = $db->query('SELECT id, name, email, phone, service, message, source, status, created_at FROM leads ORDER BY id DESC LIMIT 500')->fetchAll();

$leadReplies = $db->query('SELECT id, lead_id, body, created_at FROM lead_replies ORDER BY id DESC LIMIT 500')->fetchAll();

$clients = $db->query(
    "SELECT u.id, u.name, u.email, u.phone, u.company, u.city, u.created_at,
            COALESCE(SUM(CASE WHEN i.status='paid' THEN i.amount END),0) AS paid_total,
            COALESCE(SUM(CASE WHEN i.status='pending' THEN i.amount END),0) AS pending_total,
            COUNT(DISTINCT p.id) AS project_count
     FROM users u
     LEFT JOIN invoices i ON i.user_id = u.id
     LEFT JOIN projects p ON p.user_id = u.id
     WHERE u.role = 'client'
     GROUP BY u.id ORDER BY u.id DESC LIMIT 500"
)->fetchAll();

$projects = $db->query(
    'SELECT p.id, p.user_id, p.title, p.service, p.status, p.progress, p.summary, p.deadline, p.created_at, p.updated_at, u.name AS client_name, u.email AS client_email
     FROM projects p JOIN users u ON u.id = p.user_id ORDER BY p.id DESC LIMIT 500'
)->fetchAll();

$invoices = $db->query('SELECT id, user_id, project_id, title, amount, status, due_date, created_at FROM invoices ORDER BY id DESC LIMIT 500')->fetchAll();

$messages = $db->query(
    'SELECT m.id, m.user_id, m.sender, m.subject, m.body, m.status, m.is_read, m.attachment_name, m.attachment_size, m.attachment_mime, m.created_at, u.name AS client_name
     FROM messages m JOIN users u ON u.id = m.user_id ORDER BY m.id DESC LIMIT 500'
)->fetchAll();

$notes = $db->query('SELECT id, user_id, body, created_at FROM client_notes ORDER BY id DESC LIMIT 500')->fetchAll();

$subscribers = $db->query('SELECT id, email, created_at FROM subscribers ORDER BY id DESC LIMIT 500')->fetchAll();

rs_json([
    'ok' => true,
    'admin' => $admin,
    'stats' => $stats,
    'leads' => $leads,
    'lead_replies' => $leadReplies,
    'clients' => $clients,
    'projects' => $projects,
    'invoices' => $invoices,
    'messages' => $messages,
    'notes' => $notes,
    'subscribers' => $subscribers,
    'csrf' => rs_csrf_token(),
]);
