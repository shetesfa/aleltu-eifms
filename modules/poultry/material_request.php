<?php
// Guard the require itself: a fatal while loading the shared page must
// render a readable error, never a bare HTTP 500 (Dec 28 live dairy).
try {
    require_once __DIR__ . '/../../includes/material_request_shared.php';
    render_dept_material_request_page('poultry_manager', 'POULTRY', 'reqs.title_poultry', 'Feed & Supplies Request');
} catch (Throwable $e) {
    error_log('material_request load failed: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) { http_response_code(200); }
    echo '<div style="border-left:5px solid #d32f2f;margin:24px;padding:16px;font-family:sans-serif"><strong>'
        . 'Could not load this page. Please retry or tell the administrator.</strong>'
        . '<div style="font-size:12px;margin-top:4px">'
        . htmlspecialchars($e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), ENT_QUOTES, 'UTF-8')
        . '</div></div>';
}
