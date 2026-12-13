<?php
require __DIR__ . '/../lib.php';
// google_client_id is a public OAuth identifier (safe to expose to the browser).
rs_json(['ok' => true, 'csrf' => rs_csrf_token(), 'google_client_id' => rs_google_client_id()]);
