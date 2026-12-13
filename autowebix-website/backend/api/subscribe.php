<?php
require __DIR__ . '/../lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') rs_json(['ok' => false, 'error' => 'Method not allowed.'], 405);
$in = rs_input();
rs_csrf_check($in);
rs_throttle('subscribe', 5, 600);

$email = rs_normalize_email((string)($in['email'] ?? ''));
if (!rs_valid_email($email)) {
    rs_json(['ok' => false, 'error' => 'Please enter a valid email address.'], 422);
}

try {
    $stmt = rs_db()->prepare('INSERT INTO subscribers (email) VALUES (?)');
    $stmt->execute([$email]);
} catch (PDOException $e) {
    // Duplicate email (unique) — treat as already subscribed.
    if ((string)$e->getCode() !== '23000') throw $e;
}

rs_json(['ok' => true, 'message' => 'You are on the list! We will email you at launch.']);
