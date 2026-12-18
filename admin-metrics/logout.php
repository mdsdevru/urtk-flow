<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

metrics_send_security_headers(false);
metrics_load_config();
metrics_start_session();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method Not Allowed');
}

$csrf = (string)($_POST['csrf_token'] ?? '');
if (!metrics_verify_csrf($csrf)) {
    http_response_code(403);
    exit('Invalid CSRF token');
}

metrics_destroy_session();
header('Location: /secure/metrics/login.php');
exit;
