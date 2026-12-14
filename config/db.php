<?php
/**
 * Aleltu Farm EIFMS - database connection (plain PDO, XAMPP-ready).
 * Edit these four values to match your XAMPP MySQL setup.
 * Configuration is read from environment variables first, then an ignored
 * config/local.php file. Copy local.php.example when your host cannot expose
 * environment variables. Never commit production credentials.
 */
$localConfig = __DIR__ . '/local.php';
$local = is_file($localConfig) ? require $localConfig : [];
if (!is_array($local)) {
    throw new RuntimeException('config/local.php must return an array.');
}
function config_value(string $key, ?string $default = null): ?string {
    global $local;
    $value = getenv('ALELTU_' . $key);
    if ($value !== false && $value !== '') return $value;
    return isset($local[$key]) && $local[$key] !== '' ? (string)$local[$key] : $default;
}

$isLocal = (php_sapi_name() === 'cli') || in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1', '::1'], true);
if (!defined('DB_HOST')) define('DB_HOST', config_value('DB_HOST', $isLocal ? '127.0.0.1' : null));
if (!defined('DB_NAME')) define('DB_NAME', config_value('DB_NAME', $isLocal ? 'aleltu_eifms' : null));
if (!defined('DB_USER')) define('DB_USER', config_value('DB_USER', $isLocal ? 'root' : null));
if (!defined('DB_PASS')) define('DB_PASS', config_value('DB_PASS', $isLocal ? '' : null));

if (!DB_HOST || !DB_NAME || !DB_USER || DB_PASS === null) {
    throw new RuntimeException('Database configuration is missing. Set ALELTU_DB_HOST, ALELTU_DB_NAME, ALELTU_DB_USER, and ALELTU_DB_PASS, or create config/local.php from local.php.example.');
}

// Dynamic BASE_URL detection:
// When running in a subfolder like /aleltu-eifms (e.g. localhost XAMPP): BASE_URL = '/aleltu-eifms'
// When hosted at domain root on InfinityFree: BASE_URL = ''
if (!defined('BASE_URL')) {
    $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    if (strpos($scriptDir, '/aleltu-eifms') !== false) {
        define('BASE_URL', '/aleltu-eifms');
    } else {
        define('BASE_URL', '');
    }
}

if (!function_exists('url')) {
    function url(string $path = ''): string {
        return BASE_URL . '/' . ltrim($path, '/');
    }
}

// SAD section 16.4 — outbound-only integration point with the external
// Aleltu POS System. Leave blank until Aleltu's POS team confirms an
// endpoint; Distribution safely no-ops without it (see dispatch_push_to_pos()
// in includes/functions.php).
if (!defined('POS_WEBHOOK_URL')) {
    define('POS_WEBHOOK_URL', '');
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dbHost = DB_HOST;
            $dbPort = null;
            if (preg_match('/^(.+):(\d+)$/', (string)DB_HOST, $m)) {
                $dbHost = $m[1];
                $dbPort = $m[2];
            }
            $dsn = "mysql:host=" . $dbHost . ($dbPort ? ";port=" . $dbPort : "") . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $pdo = new PDO(
                $dsn,
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]
            );
        } catch (PDOException $e) {
            die('Database connection failed: ' . htmlspecialchars($e->getMessage()) .
                '<br>Check config/db.php — is MySQL running in XAMPP, and does the "aleltu_eifms" database exist?');
        }
    }
    return $pdo;
}
