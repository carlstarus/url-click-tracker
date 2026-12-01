<?php
declare(strict_types=1);

$basePath = realpath(__DIR__ . '/..');
if ($basePath === false) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Installer error: base path not found.';
    exit;
}

$storagePath = $basePath . '/storage';
$lockFile    = $storagePath . '/install.lock';
$configFile  = $basePath . '/config.php';

$https  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
$scheme = $https ? 'https' : 'http';
$host   = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
// URL path of the tracker: one folder above install/
$basePathUrl = str_replace('\\', '/', dirname(dirname(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')))));
$basePathUrl = ($basePathUrl === '.' || $basePathUrl === '/') ? '' : rtrim($basePathUrl, '/');
$baseUrl = $scheme . '://' . $host . $basePathUrl;

$hostNoPort = trim((string)$host);
$hostNoPort = preg_replace('/:\d+$/', '', $hostNoPort) ?: $hostNoPort;

// Installer lock: ONLY install.lock disables the installer
if (is_file($lockFile)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not Found';
    exit;
}

// If config.php already exists, do NOT proceed (prevents accidental overwrite)
if (is_file($configFile)) {
    http_response_code(409);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Installer blocked: config.php already exists.\n"
       . "Delete config.php to run the installer.\n";
    exit;
}

if (!is_dir($storagePath)) {
    @mkdir($storagePath, 0755, true);
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $basePathUrl . '/',
        'domain' => '',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('uct_install_' . substr(hash('sha256', $basePath), 0, 8));
    session_start();
}

if (empty($_SESSION['install_csrf'])) {
    $_SESSION['install_csrf'] = bin2hex(random_bytes(16));
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function post(string $k, string $default = ''): string
{
    $v = (string)($_POST[$k] ?? $default);
    return trim($v);
}

function generate_secret(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function split_sql_statements(string $sql): array
{
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql) ?? $sql;
    $sql = preg_replace('#/\*.*?\*/#s', '', $sql) ?? $sql;

    $lines = preg_split("/\r\n|\n|\r/", $sql) ?: [];
    $clean = [];
    foreach ($lines as $line) {
        $t = trim($line);
        if ($t === '') continue;
        if (str_starts_with($t, '--')) continue;
        if (str_starts_with($t, '/*!')) continue;
        $clean[] = $line;
    }
    $sql = implode("\n", $clean);

    $statements = [];
    $buffer = '';
    $inString = false;
    $stringChar = '';

    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];

        if ($inString) {
            $buffer .= $ch;
            if ($ch === $stringChar) {
                $prev = $i > 0 ? $sql[$i - 1] : '';
                if ($prev !== '\\') {
                    $inString = false;
                    $stringChar = '';
                }
            }
            continue;
        }

        if ($ch === '"' || $ch === "'") {
            $inString = true;
            $stringChar = $ch;
            $buffer .= $ch;
            continue;
        }

        if ($ch === ';') {
            $stmt = trim($buffer);
            if ($stmt !== '') $statements[] = $stmt;
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $tail = trim($buffer);
    if ($tail !== '') $statements[] = $tail;

    return $statements;
}

function write_file_atomic(string $path, string $contents, int $chmod = 0640): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
    $ok = @file_put_contents($tmp, $contents, LOCK_EX);
    if ($ok === false) {
        @unlink($tmp);
        throw new RuntimeException('Failed to write file: ' . $path);
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Failed to move file into place: ' . $path);
    }
    @chmod($path, $chmod);
}

function cleanup_tables(PDO $pdo): void
{
    $tables = ['click_meta','clicks','links','affiliate_programs','admin_users','ta_migrations'];

    try { $pdo->exec("SET FOREIGN_KEY_CHECKS=0"); } catch (Throwable $e) {}

    foreach ($tables as $t) {
        try { $pdo->exec("DROP TABLE IF EXISTS `" . $t . "`"); } catch (Throwable $e) {}
    }

    try { $pdo->exec("SET FOREIGN_KEY_CHECKS=1"); } catch (Throwable $e) {}
}

$err = '';

$defaults = [
    'app_name' => 'URL Click Tracker',
    'env' => 'production',
    'timezone' => 'America/New_York',
    'secret_key' => generate_secret(),

    'db_host' => 'localhost',
    'db_name' => '',
    'db_user' => '',
    'db_pass' => '',
    'db_charset' => 'utf8mb4',

    'admin_email' => '',
    'admin_pass' => '',
    'admin_pass2' => '',
];

$values = $defaults;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($values as $k => $v) {
        $values[$k] = (string)($_POST[$k] ?? $v);
    }
}

$schemaFile = $basePath . '/migrations/001_schema.sql';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['do_install'])) {
    $csrf = post('csrf');
    if (!hash_equals((string)($_SESSION['install_csrf'] ?? ''), $csrf)) {
        $err = 'Security check failed. Refresh and try again.';
    } else {
        $appName   = post('app_name', 'URL Click Tracker');
        $env       = post('env', 'production');
        $timezone  = post('timezone', 'America/New_York');
        $secretKey = post('secret_key', '');
        if ($secretKey === '') $secretKey = generate_secret();

        $dbHost    = post('db_host', 'localhost');
        $dbName    = post('db_name', '');
        $dbUser    = post('db_user', '');
        $dbPass    = (string)($_POST['db_pass'] ?? '');
        $dbCharset = post('db_charset', 'utf8mb4');

        $adminEmail = post('admin_email', '');
        $adminPass  = (string)($_POST['admin_pass'] ?? '');
        $adminPass2 = (string)($_POST['admin_pass2'] ?? '');

        if ($appName === '' || $timezone === '' || $dbName === '' || $dbUser === '') {
            $err = 'App name, timezone, database name, and database user are required.';
        } elseif ($adminEmail === '' || $adminPass === '' || $adminPass2 === '') {
            $err = 'Admin email and password are required.';
        } elseif ($adminPass !== $adminPass2) {
            $err = 'Admin passwords do not match.';
        } elseif (strlen($adminPass) < 10) {
            $err = 'Admin password must be at least 10 characters.';
        } else {
            // Connect DB
            $pdo = null;
            try {
                if (!extension_loaded('pdo_mysql')) {
                    throw new RuntimeException('PDO MySQL is not available on this server.');
                }

                $dsn = "mysql:host={$dbHost};dbname={$dbName};charset={$dbCharset}";
                $pdo = new PDO($dsn, $dbUser, $dbPass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (Throwable $e) {
                $err = 'Database connection failed: ' . $e->getMessage();
            }

            // Ensure empty schema for our tables
            if ($err === '' && $pdo instanceof PDO) {
                try {
                    $check = $pdo->prepare("
                        SELECT COUNT(*) AS c
                        FROM information_schema.tables
                        WHERE table_schema = :db
                          AND table_name IN ('admin_users','affiliate_programs','links','clicks','click_meta','ta_migrations')
                    ");
                    $check->execute([':db' => $dbName]);
                    $exists = (int)($check->fetch()['c'] ?? 0);
                    if ($exists > 0) {
                        $err = 'This database already contains tracker tables. Use an empty database for installation.';
                    }
                } catch (Throwable $e) {
                    $err = 'Could not inspect database tables: ' . $e->getMessage();
                }
            }

            // Apply schema + create admin + write config + lock
            if ($err === '' && $pdo instanceof PDO) {
                $schemaStarted = false;

                try {
                    // Apply schema (no transaction, DDL auto-commits in MariaDB/MySQL)
                    $schemaSql = @file_get_contents($schemaFile);
                    if ($schemaSql === false || trim($schemaSql) === '') {
                        throw new RuntimeException('Missing schema file: migrations/001_schema.sql');
                    }
                    $schemaStarted = true;
                    $statements = split_sql_statements($schemaSql);
                    foreach ($statements as $stmt) {
                        $pdo->exec($stmt);
                    }

                    // Record the schema so the migration screen does not run it again
                    $pdo->exec("INSERT INTO ta_migrations (filename, applied_at) VALUES ('001_schema.sql', NOW())");

                    // Create admin user
                    $hash = password_hash($adminPass, PASSWORD_DEFAULT);
                    if ($hash === false) {
                        throw new RuntimeException('Failed to hash admin password.');
                    }

                    $ins = $pdo->prepare("INSERT INTO admin_users (email, password_hash) VALUES (:email, :hash)");
                    $ins->execute([
                        ':email' => $adminEmail,
                        ':hash' => $hash,
                    ]);

                    // Build config
                    $config = [
                        'app' => [
                            'name' => $appName,
                            'env' => ($env === 'development') ? 'development' : 'production',
                            'timezone' => $timezone,
                            'secret_key' => $secretKey,
                            'url' => '',
                        ],
                        'setup' => [
                            'migrate_key' => generate_secret(),
                        ],
                        'db' => [
                            'host' => $dbHost,
                            'name' => $dbName,
                            'user' => $dbUser,
                            'pass' => $dbPass,
                            'charset' => $dbCharset,
                        ],
                    ];

                    $configPhp  = "<?php\n";
                    $configPhp .= "declare(strict_types=1);\n\n";
                    $configPhp .= "// Generated by the installer\n\n";
                    $configPhp .= "if (!defined('TRACKINGAPP_BOOTSTRAPPED')) {\n";
                    $configPhp .= "    http_response_code(403);\n";
                    $configPhp .= "    header('Content-Type: text/plain; charset=utf-8');\n";
                    $configPhp .= "    echo 'Forbidden';\n";
                    $configPhp .= "    exit;\n";
                    $configPhp .= "}\n\n";
                    $configPhp .= "return " . var_export($config, true) . ";\n";

                    write_file_atomic($configFile, $configPhp, 0640);
                    write_file_atomic($lockFile, 'installed_at=' . date('c') . "\n", 0640);

                    $_SESSION = [];
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_destroy();
                    }

                    header('Location: ' . $baseUrl . '/admin/login.php');
                    exit;
                } catch (Throwable $e) {
                    if ($schemaStarted) {
                        try { cleanup_tables($pdo); } catch (Throwable $ignored) {}
                    }
                    if (is_file($configFile)) {
                        @unlink($configFile);
                    }
                    $err = 'Install failed: ' . $e->getMessage();
                }
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>URL Click Tracker Installer</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
    <div class="row justify-content-center">
        <div class="col-12 col-lg-9 col-xl-8">
            <div class="card shadow-sm rounded-4">
                <div class="card-body p-4 p-md-5">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <h1 class="h4 m-0">URL Click Tracker installer</h1>
                        <span class="badge text-bg-secondary"><?php echo h($hostNoPort !== '' ? $hostNoPort : $host); ?></span>
                    </div>

                    <div class="text-muted mt-2">
                        This wizard creates the database tables, writes config.php, creates the first admin user, and locks the installer.
                    </div>

                    <?php if ($err !== ''): ?>
                        <div class="alert alert-danger mt-4"><?php echo h($err); ?></div>
                    <?php endif; ?>

                    <form method="post" class="mt-4">
                        <input type="hidden" name="csrf" value="<?php echo h((string)$_SESSION['install_csrf']); ?>">
                        <input type="hidden" name="do_install" value="1">

                        <div class="row g-3">
                            <div class="col-12">
                                <div class="fw-semibold">App settings</div>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label">App name</label>
                                <input type="text" name="app_name" class="form-control" value="<?php echo h($values['app_name']); ?>" required>
                            </div>
                            <div class="col-12 col-md-3">
                                <label class="form-label">Environment</label>
                                <select name="env" class="form-select">
                                    <option value="production" <?php echo $values['env']==='production'?'selected':''; ?>>production</option>
                                    <option value="development" <?php echo $values['env']==='development'?'selected':''; ?>>development</option>
                                </select>
                            </div>
                            <div class="col-12 col-md-3">
                                <label class="form-label">Timezone</label>
                                <input type="text" name="timezone" class="form-control" value="<?php echo h($values['timezone']); ?>" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Secret key</label>
                                <input type="text" name="secret_key" class="form-control" value="<?php echo h($values['secret_key']); ?>" required>
                                <div class="form-text">Long random string. Used for secure hashing.</div>
                            </div>

                            <div class="col-12 mt-2">
                                <div class="fw-semibold">Database settings</div>
                            </div>
                            <div class="col-12 col-md-4">
                                <label class="form-label">DB host</label>
                                <input type="text" name="db_host" class="form-control" value="<?php echo h($values['db_host']); ?>" required>
                            </div>
                            <div class="col-12 col-md-4">
                                <label class="form-label">DB name</label>
                                <input type="text" name="db_name" class="form-control" value="<?php echo h($values['db_name']); ?>" required>
                            </div>
                            <div class="col-12 col-md-4">
                                <label class="form-label">DB charset</label>
                                <input type="text" name="db_charset" class="form-control" value="<?php echo h($values['db_charset']); ?>">
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label">DB user</label>
                                <input type="text" name="db_user" class="form-control" value="<?php echo h($values['db_user']); ?>" required>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label">DB password</label>
                                <input type="password" name="db_pass" class="form-control" value="<?php echo h($values['db_pass']); ?>">
                            </div>

                            <div class="col-12 mt-2">
                                <div class="fw-semibold">Create admin user</div>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Admin email</label>
                                <input type="email" name="admin_email" class="form-control" value="<?php echo h($values['admin_email']); ?>" required>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label">Admin password</label>
                                <input type="password" name="admin_pass" class="form-control" required>
                                <div class="form-text">Minimum 10 characters.</div>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label">Confirm password</label>
                                <input type="password" name="admin_pass2" class="form-control" required>
                            </div>

                            <div class="col-12 mt-3">
                                <button type="submit" class="btn btn-primary btn-lg">Install</button>
                                <a class="btn btn-outline-secondary btn-lg ms-2" href="<?php echo h($baseUrl); ?>/">Cancel</a>
                            </div>

                            <div class="col-12 mt-3">
                                <div class="alert alert-warning rounded-4 mb-0">
                                    After install completes, the installer locks itself. For extra safety, delete the install/ folder.
                                </div>
                            </div>
                        </div>
                    </form>

                </div>
            </div>

            <div class="small text-muted mt-3">
                Install URL: <?php echo h($baseUrl); ?>/install/
            </div>
        </div>
    </div>
</div>
</body>
</html>