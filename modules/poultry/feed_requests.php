<?php
// Alias: staff call this page "feed requests"; canonical page is material_request.php.
require_once __DIR__ . '/../../config/db.php';
header('Location: ' . BASE_URL . '/modules/poultry/material_request.php');
exit;
