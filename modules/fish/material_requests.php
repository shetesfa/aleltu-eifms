<?php
// Alias: plural "material_requests" URL; canonical page is material_request.php.
require_once __DIR__ . '/../../config/db.php';
$qs = $_SERVER['QUERY_STRING'] ?? '';
header('Location: ' . BASE_URL . '/modules/fish/material_request.php' . ($qs !== '' ? '?' . $qs : ''));
exit;
