<?php
/**
 * Aleltu Farm EIFMS - database connection (plain PDO, XAMPP-ready).
 * Edit these four values to match your XAMPP MySQL setup.
 * Configuration is read from environment variables first, then an ignored
 * config/local.php file. Copy local.php.example when your host cannot expose
 * environment variables. Never commit production credentials.
 */
// Robust local config loading (Dec 28 live dairy: config/local.php existed
// but values were not picked up). Search several locations and accept the
// formats hosts commonly use: returned array (DB_* or host/name/user/pass
// keys), defined DB_* constants, or $db_host/$db_name/$db_user/$db_pass vars.
$local = [];
$localCandidates = array_unique(array_filter([
    __DIR__ . '/local.php',
    dirname(__DIR__) . '/config/local.php',
    !empty($_SERVER['DOCUMENT_ROOT']) ? rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . '/config/local.php' : null,
    getcwd() ? getcwd() . '/config/local.php' : null,
]));
foreach ($localCandidates as $localConfig) {
    if (!is_file($localConfig)) continue;
    $db_host = $db_name = $db_user = $db_pass = null;
    $returned = require $localConfig;
    if (!is_array($local)) $local = []; // local.php may overwrite $local
    if (is_array($returned)) $local = array_merge($local, $returned);
    foreach (['DB_HOST' => $db_host, 'DB_NAME' => $db_name, 'DB_USER' => $db_user, 'DB_PASS' => $db_pass] as $k => $v) {
        if ($v !== null && $v !== '' && empty($local[$k])) $local[$k] = $v;
    }
    break;
}
// Normalize alternate key spellings.
foreach ([
    'DB_HOST' => ['host', 'db_host', 'hostname', 'DBHOST'],
    'DB_NAME' => ['name', 'db_name', 'database', 'dbname', 'DBNAME'],
    'DB_USER' => ['user', 'db_user', 'username', 'DBUSER'],
    'DB_PASS' => ['pass', 'db_pass', 'password', 'DBPASS'],
] as $key => $aliases) {
    if (empty($local[$key])) {
        foreach ($aliases as $alias) {
            if (isset($local[$alias]) && $local[$alias] !== '') { $local[$key] = $local[$alias]; break; }
        }
    }
    // Constants defined by local.php itself.
    if (empty($local[$key]) && defined($key)) $local[$key] = constant($key);
}
// Publish to $GLOBALS: db.php may be required inside a function, where
// top-level $local is function-scoped and `global $local` would be null
// (array_key_exists(): Argument #2 must be of type array, null given).
$GLOBALS['local'] = $local;
function config_value(string $key, ?string $default = null): ?string {
    $local = is_array($GLOBALS['local'] ?? null) ? $GLOBALS['local'] : [];
    foreach (['ALELTU_' . $key, $key] as $envKey) {
        $value = getenv($envKey);
        if ($value === false || $value === '') $value = $_ENV[$envKey] ?? $_SERVER[$envKey] ?? false;
        if ($value !== false && $value !== '') return (string)$value;
    }
    if (array_key_exists($key, $local) && $local[$key] !== null && $local[$key] !== '') return (string)$local[$key];
    if ($key === 'DB_PASS' && array_key_exists($key, $local)) return '';
    return $default;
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
