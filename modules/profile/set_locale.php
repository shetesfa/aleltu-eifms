<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        set_user_locale(current_user()['id'], $_POST['locale']);
    } catch (Throwable $e) {
        // Invalid locale submitted — just ignore and fall through to the redirect.
    }
}

$fallback = BASE_URL . '/index.php';
$ref = $_SERVER['HTTP_REFERER'] ?? '';
$refParts = $ref !== '' ? parse_url($ref) : false;
$curHost = $_SERVER['HTTP_HOST'] ?? '';
$back = ($refParts && empty($refParts['host'])) || ($refParts && !empty($refParts['host']) && strcasecmp($refParts['host'] . (isset($refParts['port']) ? ':' . $refParts['port'] : ''), $curHost) === 0)
    ? ($refParts['path'] ?? $fallback) . (isset($refParts['query']) ? '?' . $refParts['query'] : '')
    : $fallback;
if (!str_starts_with($back, '/') || str_starts_with($back, '//')) {
    $back = $fallback;
}
header('Location: ' . $back);
exit;
