<?php
declare(strict_types=1);

/*
  Dashboard upgrades:
  - Colorful, useful KPI tiles
  - Click activity line chart (last 14 days)
  - Top links bar chart (last 30 days)
  - Device, browser, OS doughnut charts (last 30 days, if click_meta exists)
  - Top tables with drilldown links to report_page.php and report_link.php
*/

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/Auth.php';
require_once TA_APP_PATH . '/AdminView.php';

Auth::requireLogin();

$pdo = ta_pdo();
$baseUrl = ta_base_url();

$root = dirname(__DIR__);
$adminDir = $root . '/admin/';

function ta_dash_h(string $s): string
{
    if (function_exists('ta_h')) return (string)ta_h($s);
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ta_dash_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS c
        FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :t
    ");
    $stmt->execute([':t' => $table]);
    return ((int)($stmt->fetch(PDO::FETCH_ASSOC)['c'] ?? 0)) > 0;
}

function ta_dash_column_exists(PDO $pdo, string $table, string $col): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS c
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :t
          AND COLUMN_NAME = :c
    ");
    $stmt->execute([':t' => $table, ':c' => $col]);
    return ((int)($stmt->fetch(PDO::FETCH_ASSOC)['c'] ?? 0)) > 0;
}

function ta_dash_first_existing_col(PDO $pdo, string $table, array $candidates): ?string
{
    foreach ($candidates as $c) {
        $c = (string)$c;
        if ($c !== '' && ta_dash_column_exists($pdo, $table, $c)) return $c;
    }
    return null;
}

function ta_dash_query_int(PDO $pdo, string $sql, array $params = []): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)($stmt->fetchColumn() ?? 0);
}

function ta_dash_query_rows(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return is_array($rows) ? $rows : [];
}

function ta_dash_admin_file(string $adminDir, array $candidates, string $fallback): string
{
    foreach ($candidates as $f) {
        $f = trim((string)$f);
        if ($f !== '' && file_exists($adminDir . $f)) return $f;
    }
    return $fallback;
}

$programsFile = ta_dash_admin_file($adminDir, ['affiliate_programs.php', 'programs.php'], 'affiliate_programs.php');
$linksFile    = ta_dash_admin_file($adminDir, ['links.php'], 'links.php');
$reportsFile  = ta_dash_admin_file($adminDir, ['reports.php'], 'reports.php');

$todayUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$endDate = $todayUtc->format('Y-m-d');
$startDate30 = $todayUtc->modify('-30 days')->format('Y-m-d');
$startDate14 = $todayUtc->modify('-13 days')->format('Y-m-d'); // inclusive 14-day window

$startUtc30 = $startDate30 . ' 00:00:00';
$startUtc14 = $startDate14 . ' 00:00:00';

$endPlusUtc = (new DateTimeImmutable($endDate . ' 00:00:00', new DateTimeZone('UTC')))
    ->modify('+1 day')
    ->format('Y-m-d H:i:s');

$hasAffiliatePrograms = ta_dash_table_exists($pdo, 'affiliate_programs');
$hasLinks = ta_dash_table_exists($pdo, 'links');
$hasClicks = ta_dash_table_exists($pdo, 'clicks');
$hasClickMeta = ta_dash_table_exists($pdo, 'click_meta');

$dbError = '';
$stats = [
    'programs' => 0,
    'links' => 0,
    'clicks_all' => 0,
    'clicks_30' => 0,
    'pages_30' => 0,
    'positions_30' => 0,
];

$topLinks30 = [];
$topPages30 = [];
$trend14 = []; // ['YYYY-MM-DD' => clicks]
$deviceRows = [];
$browserRows = [];
$osRows = [];
$programClicks30 = [];

$clicksClickedAtCol = null;
$clicksPageCol = null;
$clicksPosCol = null;
$clicksIsBotCol = null;

$linkProgramFk = null;
$programNameCol = null;

$clickMetaMode = 'none'; // none|wide|kv
$clickMetaDeviceCol = null;  // wide
$clickMetaBrowserCol = null; // wide
$clickMetaOsCol = null;      // wide

try {
    if ($hasAffiliatePrograms) {
        $stats['programs'] = ta_dash_query_int($pdo, "SELECT COUNT(*) FROM affiliate_programs");
        $programNameCol = ta_dash_first_existing_col($pdo, 'affiliate_programs', ['name', 'program_company', 'company', 'title']);
    }

    if ($hasLinks) {
        $stats['links'] = ta_dash_query_int($pdo, "SELECT COUNT(*) FROM links");
        $linkProgramFk = ta_dash_first_existing_col($pdo, 'links', ['affiliate_program_id', 'program_id', 'affiliate_programs_id']);
    }

    if ($hasClicks) {
        $clicksClickedAtCol = ta_dash_first_existing_col($pdo, 'clicks', ['clicked_at', 'clicked_at_utc', 'created_at']);
        $clicksPageCol = ta_dash_first_existing_col($pdo, 'clicks', ['source_url', 'page_url', 'source_page', 'page']);
        $clicksPosCol = ta_dash_first_existing_col($pdo, 'clicks', ['position_key', 'position', 'link_position', 'pos']);
        $clicksIsBotCol = ta_dash_first_existing_col($pdo, 'clicks', ['is_bot', 'bot', 'ua_is_bot']);

        if (!$clicksClickedAtCol) {
            throw new RuntimeException("Could not detect clicks timestamp column (expected clicked_at, clicked_at_utc, or created_at).");
        }

        $stats['clicks_all'] = ta_dash_query_int($pdo, "SELECT COUNT(*) FROM clicks");

        $stats['clicks_30'] = ta_dash_query_int(
            $pdo,
            "SELECT COUNT(*) FROM clicks WHERE {$clicksClickedAtCol} >= :s AND {$clicksClickedAtCol} < :e",
            [':s' => $startUtc30, ':e' => $endPlusUtc]
        );

        if ($clicksPageCol) {
            $stats['pages_30'] = ta_dash_query_int(
                $pdo,
                "SELECT COUNT(DISTINCT {$clicksPageCol}) FROM clicks WHERE {$clicksClickedAtCol} >= :s AND {$clicksClickedAtCol} < :e",
                [':s' => $startUtc30, ':e' => $endPlusUtc]
            );
        }

        if ($clicksPosCol) {
            $stats['positions_30'] = ta_dash_query_int(
                $pdo,
                "SELECT COUNT(DISTINCT {$clicksPosCol}) FROM clicks WHERE {$clicksClickedAtCol} >= :s AND {$clicksClickedAtCol} < :e",
                [':s' => $startUtc30, ':e' => $endPlusUtc]
            );
        }

        // Trend (last 14 days)
        $trendMap = [];
        $trendRows = ta_dash_query_rows(
            $pdo,
            "SELECT DATE({$clicksClickedAtCol}) AS d, COUNT(*) AS clicks
             FROM clicks
             WHERE {$clicksClickedAtCol} >= :s AND {$clicksClickedAtCol} < :e
             GROUP BY DATE({$clicksClickedAtCol})
             ORDER BY d ASC",
            [':s' => $startUtc14, ':e' => $endPlusUtc]
        );
        foreach ($trendRows as $r) {
            $d = (string)($r['d'] ?? '');
            if ($d !== '') $trendMap[$d] = (int)($r['clicks'] ?? 0);
        }

        $trend14 = [];
        $cursor = new DateTimeImmutable($startDate14 . ' 00:00:00', new DateTimeZone('UTC'));
        for ($i = 0; $i < 14; $i++) {
            $d = $cursor->format('Y-m-d');
            $trend14[$d] = (int)($trendMap[$d] ?? 0);
            $cursor = $cursor->modify('+1 day');
        }

        // Top links (last 30 days)
        if ($hasLinks) {
            $topLinks30 = ta_dash_query_rows(
                $pdo,
                "SELECT l.id, l.name, l.slug, COUNT(c.id) AS clicks
                 FROM clicks c
                 JOIN links l ON l.id = c.link_id
                 WHERE c.{$clicksClickedAtCol} >= :s AND c.{$clicksClickedAtCol} < :e
                 GROUP BY l.id, l.name, l.slug
                 ORDER BY clicks DESC
                 LIMIT 7",
                [':s' => $startUtc30, ':e' => $endPlusUtc]
            );
        }

        // Top pages (last 30 days)
        if ($clicksPageCol) {
            $topPages30 = ta_dash_query_rows(
                $pdo,
                "SELECT {$clicksPageCol} AS page_url, COUNT(*) AS clicks
                 FROM clicks
                 WHERE {$clicksClickedAtCol} >= :s AND {$clicksClickedAtCol} < :e
                 GROUP BY {$clicksPageCol}
                 ORDER BY clicks DESC
                 LIMIT 7",
                [':s' => $startUtc30, ':e' => $endPlusUtc]
            );
        }

        // Clicks by affiliate program (last 30 days)
        if ($hasAffiliatePrograms && $hasLinks && $linkProgramFk) {
            $nameCol = $programNameCol ?: 'name';
            // If the guessed name column is missing, fall back to id label
            if (!ta_dash_column_exists($pdo, 'affiliate_programs', $nameCol)) {
                $nameCol = null;
            }

            $selectName = $nameCol ? "p.{$nameCol} AS program_name" : "CONCAT('Program #', p.id) AS program_name";

            $programClicks30 = ta_dash_query_rows(
                $pdo,
                "SELECT p.id, {$selectName}, COUNT(c.id) AS clicks
                 FROM clicks c
                 JOIN links l ON l.id = c.link_id
                 JOIN affiliate_programs p ON p.id = l.{$linkProgramFk}
                 WHERE c.{$clicksClickedAtCol} >= :s AND c.{$clicksClickedAtCol} < :e
                 GROUP BY p.id, program_name
                 ORDER BY clicks DESC
                 LIMIT 7",
                [':s' => $startUtc30, ':e' => $endPlusUtc]
            );
        }

        // Device / browser / OS breakdowns
        if ($hasClickMeta) {
            // Wide mode detection
            $clickMetaDeviceCol  = ta_dash_first_existing_col($pdo, 'click_meta', ['device_type']);
            $clickMetaBrowserCol = ta_dash_first_existing_col($pdo, 'click_meta', ['browser_family']);
            $clickMetaOsCol      = ta_dash_first_existing_col($pdo, 'click_meta', ['os_family']);

            if ($clickMetaDeviceCol || $clickMetaBrowserCol || $clickMetaOsCol) {
                $clickMetaMode = 'wide';
            } else {
                // KV mode if meta_key + meta_value exist
                $hasMetaKey = ta_dash_column_exists($pdo, 'click_meta', 'meta_key');
                $hasMetaVal = ta_dash_column_exists($pdo, 'click_meta', 'meta_value');
                if ($hasMetaKey && $hasMetaVal) {
                    $clickMetaMode = 'kv';
                }
            }

            if ($clickMetaMode === 'wide') {
                if ($clickMetaDeviceCol) {
                    $deviceRows = ta_dash_query_rows(
                        $pdo,
                        "SELECT cm.{$clickMetaDeviceCol} AS value, COUNT(*) AS clicks
                         FROM clicks c
                         JOIN click_meta cm ON cm.click_id = c.id
                         WHERE c.{$clicksClickedAtCol} >= :s AND c.{$clicksClickedAtCol} < :e
                         GROUP BY cm.{$clickMetaDeviceCol}
                         ORDER BY clicks DESC",
                        [':s' => $startUtc30, ':e' => $endPlusUtc]
                    );
                }
                if ($clickMetaBrowserCol) {
                    $browserRows = ta_dash_query_rows(
                        $pdo,
                        "SELECT cm.{$clickMetaBrowserCol} AS value, COUNT(*) AS clicks
                         FROM clicks c
                         JOIN click_meta cm ON cm.click_id = c.id
                         WHERE c.{$clicksClickedAtCol} >= :s AND c.{$clicksClickedAtCol} < :e
                         GROUP BY cm.{$clickMetaBrowserCol}
                         ORDER BY clicks DESC
                         LIMIT 8",
                        [':s' => $startUtc30, ':e' => $endPlusUtc]
                    );
                }
                if ($clickMetaOsCol) {
                    $osRows = ta_dash_query_rows(
                        $pdo,
                        "SELECT cm.{$clickMetaOsCol} AS value, COUNT(*) AS clicks
                         FROM clicks c
                         JOIN click_meta cm ON cm.click_id = c.id
                         WHERE c.{$clicksClickedAtCol} >= :s AND c.{$clicksClickedAtCol} < :e
                         GROUP BY cm.{$clickMetaOsCol}
                         ORDER BY clicks DESC
                         LIMIT 8",
                        [':s' => $startUtc30, ':e' => $endPlusUtc]
                    );
                }
            } elseif ($clickMetaMode === 'kv') {
                $deviceRows = ta_dash_query_rows(
                    $pdo,
                    "SELECT cm.meta_value AS value, COUNT(*) AS clicks
                     FROM clicks c
                     JOIN click_meta cm ON cm.click_id = c.id
                     WHERE c.{$clicksClickedAtCol} >= :s AND c.{$clicksClickedAtCol} < :e
                       AND cm.meta_key = 'device_type'
                     GROUP BY cm.meta_value
                     ORDER BY clicks DESC",
                    [':s' => $startUtc30, ':e' => $endPlusUtc]
                );

                $browserRows = ta_dash_query_rows(
                    $pdo,
                    "SELECT cm.meta_value AS value, COUNT(*) AS clicks
                     FROM clicks c
                     JOIN click_meta cm ON cm.click_id = c.id
                     WHERE c.{$clicksClickedAtCol} >= :s AND c.{$clicksClickedAtCol} < :e
                       AND cm.meta_key = 'browser_family'
                     GROUP BY cm.meta_value
                     ORDER BY clicks DESC
                     LIMIT 8",
                    [':s' => $startUtc30, ':e' => $endPlusUtc]
                );

                $osRows = ta_dash_query_rows(
                    $pdo,
                    "SELECT cm.meta_value AS value, COUNT(*) AS clicks
                     FROM clicks c
                     JOIN click_meta cm ON cm.click_id = c.id
                     WHERE c.{$clicksClickedAtCol} >= :s AND c.{$clicksClickedAtCol} < :e
                       AND cm.meta_key = 'os_family'
                     GROUP BY cm.meta_value
                     ORDER BY clicks DESC
                     LIMIT 8",
                    [':s' => $startUtc30, ':e' => $endPlusUtc]
                );
            }
        }
    }
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

// Prepare chart payloads
$trendLabels = array_keys($trend14);
$trendData = array_values($trend14);

$topLinksLabels = [];
$topLinksData = [];
foreach ($topLinks30 as $r) {
    $label = (string)($r['name'] ?? '');
    if ($label === '') $label = (string)($r['slug'] ?? '');
    if ($label === '') $label = 'Link #' . (string)($r['id'] ?? '');
    $topLinksLabels[] = mb_strimwidth($label, 0, 30, '...');
    $topLinksData[] = (int)($r['clicks'] ?? 0);
}

$deviceLabels = [];
$deviceData = [];
foreach ($deviceRows as $r) {
    $v = trim((string)($r['value'] ?? ''));
    if ($v === '') $v = 'unknown';
    $deviceLabels[] = $v;
    $deviceData[] = (int)($r['clicks'] ?? 0);
}

$browserLabels = [];
$browserData = [];
foreach ($browserRows as $r) {
    $v = trim((string)($r['value'] ?? ''));
    if ($v === '') $v = 'other';
    $browserLabels[] = $v;
    $browserData[] = (int)($r['clicks'] ?? 0);
}

$osLabels = [];
$osData = [];
foreach ($osRows as $r) {
    $v = trim((string)($r['value'] ?? ''));
    if ($v === '') $v = 'other';
    $osLabels[] = $v;
    $osData[] = (int)($r['clicks'] ?? 0);
}

$programLabels = [];
$programData = [];
foreach ($programClicks30 as $r) {
    $label = (string)($r['program_name'] ?? '');
    if ($label === '') $label = 'Program #' . (string)($r['id'] ?? '');
    $programLabels[] = mb_strimwidth($label, 0, 28, '...');
    $programData[] = (int)($r['clicks'] ?? 0);
}

AdminView::header('Dashboard | ' . (string)ta_config('app.name', 'URL Click Tracker'));
?>
<style>
/* Light dashboard-only polish (safe, small) */
.ta-kpi {
    border: 1px solid rgba(0,0,0,.075);
    border-radius: 1rem;
    background: #fff;
}
.ta-kpi .ta-kpi-icon {
    width: 42px;
    height: 42px;
    border-radius: 14px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
}
.ta-chart-card canvas { max-height: 280px; }
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 m-0">Dashboard</h1>
        <div class="text-muted small mt-1">
            Quick overview. Charts use UTC window: last 30 days (<?php echo ta_dash_h($startDate30); ?> to <?php echo ta_dash_h($endDate); ?>).
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-primary" href="<?php echo ta_dash_h($baseUrl . '/admin/' . $reportsFile); ?>">Open reports</a>
        <a class="btn btn-outline-secondary" href="<?php echo ta_dash_h($baseUrl . '/admin/' . $linksFile); ?>">Open links</a>
        <a class="btn btn-outline-secondary" href="<?php echo ta_dash_h($baseUrl . '/admin/' . $programsFile); ?>">Open programs</a>
    </div>
</div>

<?php if ($dbError !== ''): ?>
    <div class="alert alert-danger rounded-4 shadow-sm">
        <strong>Dashboard error:</strong> <?php echo ta_dash_h($dbError); ?>
    </div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-12 col-lg-3">
        <div class="ta-kpi p-3 shadow-sm">
            <div class="d-flex align-items-center justify-content-between">
                <div>
                    <div class="text-muted small">Affiliate programs</div>
                    <div class="h4 mb-0"><?php echo (int)$stats['programs']; ?></div>
                </div>
                <div class="ta-kpi-icon bg-primary-subtle text-primary">P</div>
            </div>
            <div class="small text-muted mt-2">Total programs in your system.</div>
        </div>
    </div>

    <div class="col-12 col-lg-3">
        <div class="ta-kpi p-3 shadow-sm">
            <div class="d-flex align-items-center justify-content-between">
                <div>
                    <div class="text-muted small">Links</div>
                    <div class="h4 mb-0"><?php echo (int)$stats['links']; ?></div>
                </div>
                <div class="ta-kpi-icon bg-success-subtle text-success">L</div>
            </div>
            <div class="small text-muted mt-2">Total tracking links created.</div>
        </div>
    </div>

    <div class="col-12 col-lg-3">
        <div class="ta-kpi p-3 shadow-sm">
            <div class="d-flex align-items-center justify-content-between">
                <div>
                    <div class="text-muted small">Clicks (30 days)</div>
                    <div class="h4 mb-0"><?php echo (int)$stats['clicks_30']; ?></div>
                </div>
                <div class="ta-kpi-icon bg-warning-subtle text-warning">C</div>
            </div>
            <div class="small text-muted mt-2">Recent activity for trending and charts.</div>
        </div>
    </div>

    <div class="col-12 col-lg-3">
        <div class="ta-kpi p-3 shadow-sm">
            <div class="d-flex align-items-center justify-content-between">
                <div>
                    <div class="text-muted small">Clicks (all time)</div>
                    <div class="h4 mb-0"><?php echo (int)$stats['clicks_all']; ?></div>
                </div>
                <div class="ta-kpi-icon bg-info-subtle text-info">A</div>
            </div>
            <div class="small text-muted mt-2">
                <?php if ((int)$stats['pages_30'] > 0 || (int)$stats['positions_30'] > 0): ?>
                    30-day uniques: <?php echo (int)$stats['pages_30']; ?> pages, <?php echo (int)$stats['positions_30']; ?> positions.
                <?php else: ?>
                    Lifetime total clicks across all links.
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-12 col-lg-7">
        <div class="card shadow-sm rounded-4 ta-chart-card h-100">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                    <div>
                        <div class="fw-semibold">Click activity (last 14 days)</div>
                        <div class="text-muted small">Fast visual for momentum and spikes.</div>
                    </div>
                    <div class="text-muted small">
                        Range: <?php echo ta_dash_h($startDate14); ?> to <?php echo ta_dash_h($endDate); ?>
                    </div>
                </div>
                <canvas id="taClicksTrend" height="120"></canvas>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-5">
        <div class="card shadow-sm rounded-4 ta-chart-card h-100">
            <div class="card-body">
                <div class="fw-semibold">Device share (last 30 days)</div>
                <div class="text-muted small mb-2">Requires click_meta data.</div>

                <?php if (!$hasClickMeta): ?>
                    <div class="alert alert-secondary mb-0">
                        Device tracking is not enabled yet (click_meta table not found).
                    </div>
                <?php elseif (empty($deviceLabels)): ?>
                    <div class="alert alert-secondary mb-0">
                        No device data found in this range yet.
                    </div>
                <?php else: ?>
                    <canvas id="taDeviceDoughnut" height="160"></canvas>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-12 col-lg-7">
        <div class="card shadow-sm rounded-4 ta-chart-card h-100">
            <div class="card-body">
                <div class="fw-semibold">Top links (last 30 days)</div>
                <div class="text-muted small mb-2">Highest click getters across all placements.</div>

                <?php if (!$hasClicks || empty($topLinksLabels)): ?>
                    <div class="alert alert-secondary mb-0">
                        Not enough click data to chart yet.
                    </div>
                <?php else: ?>
                    <canvas id="taTopLinksBar" height="140"></canvas>

                    <div class="mt-3 table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                            <tr>
                                <th>Link</th>
                                <th style="width:180px;">Slug</th>
                                <th class="text-end" style="width:120px;">Clicks</th>
                            </tr>
                            </thead>
                            <tbody class="small">
                            <?php foreach ($topLinks30 as $r): ?>
                                <?php
                                $lid = (int)($r['id'] ?? 0);
                                $lname = (string)($r['name'] ?? '');
                                $lslug = (string)($r['slug'] ?? '');
                                $lclicks = (int)($r['clicks'] ?? 0);

                                $drill = $baseUrl . '/admin/report_link.php?id=' . $lid
                                    . '&start=' . rawurlencode($startDate30)
                                    . '&end=' . rawurlencode($endDate)
                                    . '&include_bots=0';
                                ?>
                                <tr>
                                    <td class="fw-semibold">
                                        <a class="text-decoration-none" href="<?php echo ta_dash_h($drill); ?>">
                                            <?php echo ta_dash_h($lname !== '' ? $lname : ('Link #' . $lid)); ?>
                                        </a>
                                    </td>
                                    <td><code><?php echo ta_dash_h($lslug); ?></code></td>
                                    <td class="text-end fw-semibold"><?php echo $lclicks; ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-5">
        <div class="card shadow-sm rounded-4 ta-chart-card h-100">
            <div class="card-body">
                <div class="fw-semibold">Top pages (last 30 days)</div>
                <div class="text-muted small mb-2">Where clicks originate (source pages).</div>

                <?php if (!$hasClicks || empty($topPages30)): ?>
                    <div class="alert alert-secondary mb-0">
                        Not enough page data to show yet.
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                            <tr>
                                <th>Page URL</th>
                                <th class="text-end" style="width:120px;">Clicks</th>
                            </tr>
                            </thead>
                            <tbody class="small">
                            <?php foreach ($topPages30 as $r): ?>
                                <?php
                                $purl = (string)($r['page_url'] ?? '');
                                $pclicks = (int)($r['clicks'] ?? 0);
                                $drill = $baseUrl . '/admin/report_page.php?page=' . rawurlencode($purl)
                                    . '&start=' . rawurlencode($startDate30)
                                    . '&end=' . rawurlencode($endDate)
                                    . '&include_bots=0';
                                ?>
                                <tr>
                                    <td title="<?php echo ta_dash_h($purl); ?>">
                                        <a class="text-decoration-none" href="<?php echo ta_dash_h($drill); ?>">
                                            <?php echo ta_dash_h(mb_strimwidth($purl, 0, 95, '...')); ?>
                                        </a>
                                    </td>
                                    <td class="text-end fw-semibold"><?php echo $pclicks; ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-12 col-lg-7">
        <div class="card shadow-sm rounded-4 ta-chart-card h-100">
            <div class="card-body">
                <div class="fw-semibold">Clicks by affiliate program (last 30 days)</div>
                <div class="text-muted small mb-2">Quick view of which networks are producing action.</div>

                <?php if (empty($programLabels)): ?>
                    <div class="alert alert-secondary mb-0">
                        Not enough program click data yet (or links are not tied to programs).
                    </div>
                <?php else: ?>
                    <canvas id="taProgramsBar" height="140"></canvas>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-5">
        <div class="card shadow-sm rounded-4 ta-chart-card h-100">
            <div class="card-body">
                <div class="fw-semibold">Browsers and OS (last 30 days)</div>
                <div class="text-muted small mb-3">Requires click_meta data.</div>

                <?php if (!$hasClickMeta): ?>
                    <div class="alert alert-secondary mb-0">
                        Browser and OS tracking is not enabled yet (click_meta table not found).
                    </div>
                <?php else: ?>
                    <div class="row g-3">
                        <div class="col-12">
                            <?php if (empty($browserLabels)): ?>
                                <div class="alert alert-secondary mb-0">No browser data found in this range yet.</div>
                            <?php else: ?>
                                <div class="fw-semibold small mb-2">Browsers</div>
                                <canvas id="taBrowserDoughnut" height="150"></canvas>
                            <?php endif; ?>
                        </div>
                        <div class="col-12">
                            <?php if (empty($osLabels)): ?>
                                <div class="alert alert-secondary mb-0">No OS data found in this range yet.</div>
                            <?php else: ?>
                                <div class="fw-semibold small mb-2">Operating systems</div>
                                <canvas id="taOsDoughnut" height="150"></canvas>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
(function () {
    if (!window.Chart) return;

    const palette = [
        '#0d6efd', '#198754', '#ffc107', '#dc3545', '#0dcaf0',
        '#6f42c1', '#fd7e14', '#20c997', '#6610f2', '#adb5bd'
    ];

    function pickColors(n) {
        const out = [];
        for (let i = 0; i < n; i++) out.push(palette[i % palette.length]);
        return out;
    }

    // Trend line
    const trendEl = document.getElementById('taClicksTrend');
    if (trendEl) {
        new Chart(trendEl, {
            type: 'line',
            data: {
                labels: <?php echo json_encode($trendLabels, JSON_UNESCAPED_SLASHES); ?>,
                datasets: [{
                    label: 'Clicks',
                    data: <?php echo json_encode($trendData, JSON_UNESCAPED_SLASHES); ?>,
                    borderColor: '#0d6efd',
                    backgroundColor: 'rgba(13,110,253,0.15)',
                    fill: true,
                    tension: 0.3,
                    pointRadius: 3
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: { mode: 'index', intersect: false }
                },
                scales: {
                    y: { beginAtZero: true, ticks: { precision: 0 } }
                }
            }
        });
    }

    // Top links bar
    const topLinksEl = document.getElementById('taTopLinksBar');
    if (topLinksEl) {
        const labels = <?php echo json_encode($topLinksLabels, JSON_UNESCAPED_SLASHES); ?>;
        const data = <?php echo json_encode($topLinksData, JSON_UNESCAPED_SLASHES); ?>;
        new Chart(topLinksEl, {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Clicks',
                    data: data,
                    backgroundColor: pickColors(labels.length),
                    borderRadius: 8
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    y: { beginAtZero: true, ticks: { precision: 0 } }
                }
            }
        });
    }

    // Device doughnut
    const devEl = document.getElementById('taDeviceDoughnut');
    if (devEl) {
        const labels = <?php echo json_encode($deviceLabels, JSON_UNESCAPED_SLASHES); ?>;
        const data = <?php echo json_encode($deviceData, JSON_UNESCAPED_SLASHES); ?>;
        new Chart(devEl, {
            type: 'doughnut',
            data: {
                labels: labels,
                datasets: [{
                    data: data,
                    backgroundColor: pickColors(labels.length)
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom' } }
            }
        });
    }

    // Programs bar
    const progEl = document.getElementById('taProgramsBar');
    if (progEl) {
        const labels = <?php echo json_encode($programLabels, JSON_UNESCAPED_SLASHES); ?>;
        const data = <?php echo json_encode($programData, JSON_UNESCAPED_SLASHES); ?>;
        new Chart(progEl, {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Clicks',
                    data: data,
                    backgroundColor: pickColors(labels.length),
                    borderRadius: 8
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    y: { beginAtZero: true, ticks: { precision: 0 } }
                }
            }
        });
    }

    // Browser doughnut
    const brEl = document.getElementById('taBrowserDoughnut');
    if (brEl) {
        const labels = <?php echo json_encode($browserLabels, JSON_UNESCAPED_SLASHES); ?>;
        const data = <?php echo json_encode($browserData, JSON_UNESCAPED_SLASHES); ?>;
        new Chart(brEl, {
            type: 'doughnut',
            data: {
                labels: labels,
                datasets: [{
                    data: data,
                    backgroundColor: pickColors(labels.length)
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom' } }
            }
        });
    }

    // OS doughnut
    const osEl = document.getElementById('taOsDoughnut');
    if (osEl) {
        const labels = <?php echo json_encode($osLabels, JSON_UNESCAPED_SLASHES); ?>;
        const data = <?php echo json_encode($osData, JSON_UNESCAPED_SLASHES); ?>;
        new Chart(osEl, {
            type: 'doughnut',
            data: {
                labels: labels,
                datasets: [{
                    data: data,
                    backgroundColor: pickColors(labels.length)
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom' } }
            }
        });
    }
})();
</script>

<?php AdminView::footer(); ?>