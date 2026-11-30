<?php
require_once __DIR__ . '/../app/helpers/csrf.php';

session_id('csrf-test-' . bin2hex(random_bytes(8)));
session_start();
$_SESSION = [];
$token = csrfToken();

if (strlen($token) !== 64 || csrfToken() !== $token) {
    throw new RuntimeException('CSRF token was not generated as a stable session token.');
}
if (strpos(csrfField(), 'name="_csrf_token"') === false) {
    throw new RuntimeException('CSRF form field was not rendered.');
}

$_SERVER['HTTP_X_CSRF_TOKEN'] = $token;
if (!csrfValidateRequest()) {
    throw new RuntimeException('Valid CSRF request header was rejected.');
}

$_SERVER['HTTP_X_CSRF_TOKEN'] = 'invalid';
if (csrfValidateRequest()) {
    throw new RuntimeException('Invalid CSRF request header was accepted.');
}

unset($_SERVER['HTTP_X_CSRF_TOKEN']);
$_POST['_csrf_token'] = $token;
if (!csrfValidateRequest()) {
    throw new RuntimeException('Valid CSRF form token was rejected.');
}

unset($_POST['_csrf_token']);
if (csrfValidateRequest()) {
    throw new RuntimeException('Missing CSRF token was accepted.');
}

echo "CSRF protection tests passed.\n";
session_destroy();
