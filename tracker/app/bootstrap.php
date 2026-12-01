<?php
declare(strict_types=1);

define('TRACKINGAPP_BOOTSTRAPPED', true);

$basePath = realpath(__DIR__ . '/..');
if ($basePath === false) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Bootstrap failed: base path not found.';
    exit;
}

define('TA_BASE_PATH', $basePath);
define('TA_APP_PATH', TA_BASE_PATH . '/app');
define('TA_ADMIN_PATH', TA_BASE_PATH . '/admin');
define('TA_GO_PATH', TA_BASE_PATH . '/go');
define('TA_STORAGE_PATH', TA_BASE_PATH . '/storage');

$configFile = TA_BASE_PATH . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not installed yet. Open the install/ folder of this tracker in your browser.';
    exit;
}

$TA_CONFIG = require $configFile;
if (!is_array($TA_CONFIG)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Bootstrap failed: config.php did not return an array.';
    exit;
}

/*
  Core helpers
*/

function ta_config(string $key, mixed $default = null): mixed
{
    global $TA_CONFIG;

    $parts = explode('.', $key);
    $value = $TA_CONFIG;

    foreach ($parts as $p) {
        if (!is_array($value) || !array_key_exists($p, $value)) {
            return $default;
        }
        $value = $value[$p];
    }

    return $value;
}

function ta_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ta_forbidden(string $message = 'Forbidden'): never
{
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

/*
  Where the tracker is installed, as a URL path with no trailing slash.
  Empty string = the root of a domain or subdomain. Every web entry point sits
  one folder below the app root (admin/, go/), so two levels up from the
  script is the root. Set app.url in config.php to override it.
*/
function ta_base_path(): string
{
    $configured = trim((string)ta_config('app.url', ''));
    if ($configured !== '') {
        return rtrim((string)parse_url($configured, PHP_URL_PATH), '/');
    }

    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $dir = str_replace('\\', '/', dirname(dirname($script)));

    return ($dir === '.' || $dir === '/') ? '' : rtrim($dir, '/');
}

function ta_is_https(): bool
{
    $configured = trim((string)ta_config('app.url', ''));
    if ($configured !== '') {
        return stripos($configured, 'https://') === 0;
    }

    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
}

function ta_base_url(): string
{
    $configured = trim((string)ta_config('app.url', ''));
    if ($configured !== '') {
        return rtrim($configured, '/');
    }

    $scheme = ta_is_https() ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host . ta_base_path();
}

/*
  Ties a login to this install, so two installs on one server never share it.
*/
function ta_install_id(): string
{
    return hash_hmac('sha256', TA_BASE_PATH, (string)ta_config('app.secret_key', ''));
}

/*
  Timezone and error mode
*/

$tz = (string)ta_config('app.timezone', 'America/New_York');
date_default_timezone_set($tz);

$env = (string)ta_config('app.env', 'production');
$isDev = ($env === 'development');

if ($isDev) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    error_reporting(E_ALL);
}

/*
  Session
*/

if (session_status() !== PHP_SESSION_ACTIVE) {
    $secure = ta_is_https();
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => ta_base_path() . '/',
        'domain' => '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('uct_' . substr(ta_install_id(), 0, 12));
    session_start();
}

/*
  Remaining helpers
*/

function ta_pdo(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = (string)ta_config('db.host', 'localhost');
    $name = (string)ta_config('db.name', '');
    $user = (string)ta_config('db.user', '');
    $pass = (string)ta_config('db.pass', '');
    $charset = (string)ta_config('db.charset', 'utf8mb4');

    $dsn = "mysql:host={$host};dbname={$name};charset={$charset}";

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}