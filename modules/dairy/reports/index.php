<?php
// Alias: old "reports/" URL; canonical page is module_reports.php.
require_once __DIR__ . '/../../../config/db.php';
$params = $_GET;
if (empty($params['module'])) {
    $params['module'] = 'dairy';
}
header('Location: ' . BASE_URL . '/modules/module_reports.php?' . http_build_query($params));
exit;
