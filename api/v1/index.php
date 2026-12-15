<?php
/**
 * Aleltu EIFMS — API v1 Router
 * Handles: OPTIONS preflight, routing, 404
 */

require_once __DIR__ . '/../../includes/functions.php';

// CORS preflight: the request Origin is echoed ONLY when it is listed in
// the api_allowed_origins setting (default: same-origin only).
// See api_cors_headers() in includes/functions.php.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    api_cors_headers();
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept');
    http_response_code(204);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
api_cors_headers();

// Simple router: map method+path to handler files
$method = $_SERVER['REQUEST_METHOD'];
$uri    = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Normalize: strip base path and /api/v1
$path = preg_replace('#^(' . preg_quote(BASE_URL, '#') . ')?/api/v1#', '', $uri);
$path = rtrim($path, '/') ?: '/';

// Route map
$routes = [
    'POST /auth/login'      => __DIR__ . '/auth/login.php',
    'POST /auth/2fa'        => __DIR__ . '/auth/2fa.php',
    'POST /auth/logout'     => __DIR__ . '/auth/logout.php',
    'GET /auth/me'          => __DIR__ . '/auth/me.php',
    'GET /dashboard'        => __DIR__ . '/dashboard/index.php',
    'GET /dairy/cows'       => __DIR__ . '/dairy/cows.php',
    'POST /dairy/milking'   => __DIR__ . '/dairy/milking.php',
    'GET /dairy/milking'    => __DIR__ . '/dairy/milking.php',
    'GET /poultry/flocks'   => __DIR__ . '/poultry/flocks.php',
    'GET /fish/ponds'       => __DIR__ . '/fish/ponds.php',
    'GET /warehouse/stock'  => __DIR__ . '/warehouse/stock.php',
    'GET /employees'        => __DIR__ . '/employees/index.php',
    'POST /employees/attendance' => __DIR__ . '/employees/attendance.php',
    'GET /notifications'    => __DIR__ . '/notifications/index.php',
];

$key = "{$method} {$path}";
if (isset($routes[$key]) && file_exists($routes[$key])) {
    require $routes[$key];
} else {
    http_response_code(404);
    echo json_encode([
        'error'     => 'Not Found',
        'path'      => $path,
        'method'    => $method,
        'available' => array_keys($routes),
    ], JSON_PRETTY_PRINT);
}
