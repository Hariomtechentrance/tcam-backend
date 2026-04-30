<?php
/**
 * Returns a server-side CSRF token for forms (session-backed).
 */
header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__ . '/security-config.php';

echo json_encode(['csrf_token' => Security::generateCSRFToken()]);
