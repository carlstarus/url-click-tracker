<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/Auth.php';
require_once TA_APP_PATH . '/AdminView.php';

// Require admin login (defensive, supports multiple Auth method names)
if (class_exists('Auth')) {
    if (method_exists('Auth', 'requireAdmin')) {
        Auth::requireAdmin();
    } elseif (method_exists('Auth', 'require_login')) {
        Auth::require_login();
    } elseif (method_exists('Auth', 'requireLogin')) {
        Auth::requireLogin();
    }
}

$title = 'Health';

// Get PDO (defensive)
$pdo = $pdo ?? null;
if (!$pdo && function_exists('ta_pdo')) {
    $pdo = ta_pdo();
}

function ta_health_h(string $s): string
{
    if (function_exists('ta_h')) return (string)ta_h($s);
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ta_health_bool_badge(bool $ok, string $okText = 'OK', string $badText = 'Issue'): string
{
    $cls = $ok ? 'bg-success' : 'bg-danger';
    $txt = $ok ? $okText : $badText;
    return '<span class="badge ' . $cls . '">' . ta_health_h($txt) . '</span>';
}

function ta_health_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS c
        FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :t
    ");
    $stmt->execute([':t' => $table]);
    return ((int)($stmt->fetch()['c'] ?? 0)) > 0;
}

function ta_health_column_exists(PDO $pdo, string $table, string $col): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS c
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :t
          AND COLUMN_NAME = :c
    ");
    $stmt->execute([':t' => $table, ':c' => $col]);
    return ((int)($stmt->fetch()['c'] ?? 0)) > 0;
}

function ta_health_db_name(PDO $pdo): string
{
    $stmt = $pdo->query("SELECT DATABASE() AS db");
    $row = $stmt->fetch();
    return (string)($row['db'] ?? '');
}

function ta_health_try_query(PDO $pdo): array
{
    try {
        $stmt = $pdo->query("SELECT 1 AS ok");
        $row = $stmt->fetch();
        return ['ok' => ((int)($row['ok'] ?? 0) === 1), 'error' => ''];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

$dbOk = false;
$dbErr = '';
$dbName = '';
$schema = [
    'tables' => [],
    'tables_optional' => [],
    'clicks_cols' => [],
];

if ($pdo instanceof PDO) {
    $ping = ta_health_try_query($pdo);
    $dbOk = (bool)$ping['ok'];
    $dbErr = (string)$ping['error'];

    if ($dbOk) {
        $dbName = ta_health_db_name($pdo);

        // Required tables (matches schema)
        $schema['tables'] = [
            'ta_migrations' => ta_health_table_exists($pdo, 'ta_migrations'),
            'admin_users' => ta_health_table_exists($pdo, 'admin_users'),
            'affiliate_programs' => ta_health_table_exists($pdo, 'affiliate_programs'),
            'links' => ta_health_table_exists($pdo, 'links'),
            'clicks' => ta_health_table_exists($pdo, 'clicks'),
        ];

        // Optional tables (modules)
        $schema['tables_optional'] = [
            'click_meta' => ta_health_table_exists($pdo, 'click_meta'),
        ];

        // Clicks signals (used by reports + CSV)
        $clickCols = [
            'link_id' => ['link_id'],
            'clicked_at' => ['clicked_at', 'clicked_at_utc', 'created_at'],
            'source_url' => ['source_url', 'page_url', 'source_page', 'page'],
            'position_key' => ['position_key', 'position', 'link_position', 'pos'],
            'referrer' => ['referrer', 'referer', 'ref_url'],
            'user_agent' => ['user_agent', 'ua'],
            'ip_hash' => ['ip_hash', 'ip_anon', 'ip_anonymized'],
            'is_bot' => ['is_bot', 'ua_is_bot'],
        ];

        foreach ($clickCols as $label => $candidates) {
            $found = false;
            foreach ($candidates as $col) {
                if (ta_health_column_exists($pdo, 'clicks', (string)$col)) {
                    $found = true;
                    break;
                }
            }
            $schema['clicks_cols'][$label] = $found;
        }
    }
}

$phpVersion = PHP_VERSION;
$pdoLoaded = extension_loaded('pdo');
$pdoMysqlLoaded = extension_loaded('pdo_mysql');
$opensslLoaded = extension_loaded('openssl');
$mbstringLoaded = extension_loaded('mbstring');

$baseUrl = function_exists('ta_base_url') ? (string)ta_base_url() : '';
$appName = function_exists('ta_config') ? (string)ta_config('app.name', 'URL Click Tracker') : 'URL Click Tracker';

$deviceTrackingEnabled = (bool)($schema['tables_optional']['click_meta'] ?? false);

AdminView::header($title);
?>

<div class="container-fluid">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <div class="text-muted small">Admin</div>
            <h1 class="h3 mb-0"><?php echo ta_health_h($title); ?></h1>
        </div>
        <div class="d-flex gap-2">
            <a href="<?php echo ta_health_h(rtrim($baseUrl, '/') . '/admin/index.php'); ?>" class="btn btn-outline-secondary btn-sm">Back to dashboard</a>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <div class="card shadow-sm">
                <div class="card-body">
                    <h2 class="h5 mb-3">System</h2>

                    <div class="mb-2 d-flex justify-content-between align-items-center">
                        <div>App</div>
                        <div class="text-end"><strong><?php echo ta_health_h($appName); ?></strong></div>
                    </div>

                    <div class="mb-2 d-flex justify-content-between align-items-center">
                        <div>Base URL</div>
                        <div class="text-end text-muted small"><?php echo ta_health_h($baseUrl); ?></div>
                    </div>

                    <div class="mb-2 d-flex justify-content-between align-items-center">
                        <div>PHP</div>
                        <div class="text-end"><?php echo ta_health_h($phpVersion); ?></div>
                    </div>

                    <div class="mb-2 d-flex justify-content-between align-items-center">
                        <div>PDO</div>
                        <div class="text-end"><?php echo ta_health_bool_badge($pdoLoaded); ?></div>
                    </div>

                    <div class="mb-2 d-flex justify-content-between align-items-center">
                        <div>pdo_mysql</div>
                        <div class="text-end"><?php echo ta_health_bool_badge($pdoMysqlLoaded); ?></div>
                    </div>

                    <div class="mb-2 d-flex justify-content-between align-items-center">
                        <div>OpenSSL</div>
                        <div class="text-end"><?php echo ta_health_bool_badge($opensslLoaded); ?></div>
                    </div>

                    <div class="mb-2 d-flex justify-content-between align-items-center">
                        <div>mbstring</div>
                        <div class="text-end"><?php echo ta_health_bool_badge($mbstringLoaded); ?></div>
                    </div>

                    <div class="text-muted small mt-3">
                        Tip: if anything shows Issue, fix extensions in your hosting panel and refresh.
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-6">
            <div class="card shadow-sm">
                <div class="card-body">
                    <h2 class="h5 mb-3">Database</h2>

                    <div class="mb-2 d-flex justify-content-between align-items-center">
                        <div>Connection</div>
                        <div class="text-end"><?php echo ta_health_bool_badge($dbOk, 'Connected', 'Not connected'); ?></div>
                    </div>

                    <div class="mb-2 d-flex justify-content-between align-items-center">
                        <div>Database name</div>
                        <div class="text-end">
                            <?php echo $dbName !== '' ? ta_health_h($dbName) : '<span class="text-muted">n/a</span>'; ?>
                        </div>
                    </div>

                    <?php if (!$dbOk && $dbErr !== ''): ?>
                        <div class="alert alert-danger mt-3 mb-0">
                            <strong>DB error:</strong> <?php echo ta_health_h($dbErr); ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($dbOk): ?>
                        <div class="mt-3">
                            <h3 class="h6 mb-2">Required tables</h3>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead class="table-light">
                                    <tr>
                                        <th>Table</th>
                                        <th class="text-end">Status</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($schema['tables'] as $table => $ok): ?>
                                        <tr>
                                            <td><?php echo ta_health_h((string)$table); ?></td>
                                            <td class="text-end"><?php echo ta_health_bool_badge((bool)$ok, 'Present', 'Missing'); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <h3 class="h6 mt-3 mb-2">Optional modules</h3>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead class="table-light">
                                    <tr>
                                        <th>Module</th>
                                        <th class="text-end">Status</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td>Device, browser, OS tracking (click_meta)</td>
                                            <td class="text-end"><?php echo ta_health_bool_badge($deviceTrackingEnabled, 'Enabled', 'Disabled'); ?></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="mt-3">
                            <h3 class="h6 mb-2">Clicks schema signals</h3>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead class="table-light">
                                    <tr>
                                        <th>Signal</th>
                                        <th class="text-end">Status</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($schema['clicks_cols'] as $label => $ok): ?>
                                        <tr>
                                            <td><?php echo ta_health_h((string)$label); ?></td>
                                            <td class="text-end"><?php echo ta_health_bool_badge((bool)$ok, 'Detected', 'Not found'); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <div class="text-muted small mt-2">
                                These signals confirm the reports and CSV exports can work with your schema.
                            </div>
                        </div>
                    <?php endif; ?>

                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card shadow-sm">
                <div class="card-body">
                    <h2 class="h5 mb-3">Diagnostics</h2>

                    <?php
                    $diag = [
                        'app' => $appName,
                        'base_url' => $baseUrl,
                        'php' => $phpVersion,
                        'pdo' => $pdoLoaded ? 'yes' : 'no',
                        'pdo_mysql' => $pdoMysqlLoaded ? 'yes' : 'no',
                        'openssl' => $opensslLoaded ? 'yes' : 'no',
                        'mbstring' => $mbstringLoaded ? 'yes' : 'no',
                        'db_connected' => $dbOk ? 'yes' : 'no',
                        'db_name' => $dbName,
                        'tables_required' => $schema['tables'],
                        'tables_optional' => $schema['tables_optional'],
                        'modules' => [
                            'device_tracking' => $deviceTrackingEnabled ? 'enabled' : 'disabled',
                        ],
                        'clicks_signals' => $schema['clicks_cols'],
                        'time' => gmdate('c'),
                    ];
                    $diagJson = json_encode($diag, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                    ?>

                    <div class="mb-2 text-muted small">
                        Copy this into a support ticket if you ever need troubleshooting.
                    </div>

                    <textarea class="form-control" rows="10" readonly><?php echo ta_health_h((string)$diagJson); ?></textarea>
                </div>
            </div>
        </div>
    </div>
</div>

<?php AdminView::footer(); ?>