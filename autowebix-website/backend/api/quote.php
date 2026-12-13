<?php
require __DIR__ . '/../lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') rs_json(['ok' => false, 'error' => 'Method not allowed.'], 405);
$in = rs_input();
rs_csrf_check($in);
rs_throttle('quote', 5, 600);

if (!empty($in['website'])) rs_json(['ok' => true, 'message' => 'Thank you! Your quote request has been received.']);

$name = rs_clean((string)($in['name'] ?? ''), 120);
$email = rs_normalize_email((string)($in['email'] ?? ''));
$phone = rs_clean((string)($in['phone'] ?? ''), 40);
$service = rs_clean((string)($in['services'] ?? ($in['service'] ?? '')), 120);

// Forms fix: a lead must name a real service (legacy values from old cached pages still accepted).
$rs_services = ['Web Development', 'WordPress & WooCommerce', 'Ecommerce & Online Stores', 'Business & Corporate Websites', 'Landing Pages & Sales Funnels', 'Website Redesign & UI Modernization', 'Education & LMS Websites', 'Website-to-Android App', 'Business Software', 'Inventory & Stock Management', 'Clinic & Patient Management', 'Learning Management System (LMS Portal)', 'POS & Billing Systems', 'AI Automation', 'n8n Workflow Automation', 'CRM, Google Sheets & MySQL Sync', 'WhatsApp AI Chatbots', 'Other / Custom Project', 'Business Software & Systems', 'AI Automation & n8n', 'E-Commerce & Redesign'];
if ($service === '' || !in_array($service, $rs_services, true)) {
    rs_json(['ok' => false, 'error' => 'Please select a service so we can route your enquiry correctly.'], 422);
}
$message = rs_clean((string)($in['message'] ?? ''), 5000);

if ($name === '' || !rs_valid_email($email) || $message === '') {
    rs_json(['ok' => false, 'error' => 'Please fill your name, a valid email and a short message.'], 422);
}

$db = rs_db();
$stmt = $db->prepare('INSERT INTO leads (name, email, phone, service, message, source) VALUES (?, ?, ?, ?, ?, ?)');
$stmt->execute([$name, $email, $phone, $service, $message, 'quote']);
rs_push_on_lead($name, $service, (int)$db->lastInsertId());

rs_notify(
    'New free-quote request — ' . $name,
    "Name: {$name}\nEmail: {$email}\nPhone: {$phone}\nService: {$service}\n\n{$message}",
    $email
);

rs_json(['ok' => true, 'message' => 'Thank you! Your quote request has been received. We will reply within one business day.']);
