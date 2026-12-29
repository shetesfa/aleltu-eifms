<?php
// Alias: old/guessed "requests" URL; canonical page is material_request.php.
require_once __DIR__ . '/../../config/db.php';
$qs = $_SERVER['QUERY_STRING'] ?? '';
header('Location: ' . BASE_URL . '/modules/poultry/material_request.php' . ($qs !== '' ? '?' . $qs : ''));
exit;
