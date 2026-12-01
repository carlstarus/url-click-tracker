<?php
declare(strict_types=1);

/*
  - include_bots support (carried through drilldowns + CSV)
  - Devices + Browsers + OS breakdown rendered as “cards” (privacy-safe: no raw IP storage)
*/

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/Auth.php';
require_once TA_APP_PATH . '/AdminView.php';
require_once TA_APP_PATH . '/Reports.php';

Auth::requireLogin();

$pdo = ta_pdo();
$baseUrl = ta_base_url();

function ta_is_date(string $s): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return false;
    $t = strtotime($s . ' 00:00:00');
    return $t !== false;
}

function ta_sum_clicks(array $rows): int
{
    $sum = 0;
    foreach ($rows as $r) {
        $sum += (int)($r['clicks'] ?? 0);
    }
    return $sum;
}

function ta_pct(int $part, int $whole): float
{
    if ($whole <= 0) return 0.0;
    return ($part / $whole) * 100.0;
}

function ta_render_breakdown_card(string $title, array $rows, int $totalClicks, string $emptyText = 'No data in range.'): void
{
    $rows = is_array($rows) ? $rows : [];
    $max = 0;
    foreach ($rows as $r) {
        $c = (int)($r['clicks'] ?? 0);
        if ($c > $max) $max = $c;
    }

    ?>
    <div class="card shadow-sm rounded-4 h-100">
        <div class="card-body p-3 p-md-4">
            <div class="fw-semibold mb-2"><?php echo ta_h($title); ?></div>

            <?php if (empty($rows)): ?>
                <div class="text-muted small"><?php echo ta_h($emptyText); ?></div>
            <?php else: ?>
                <div class="vstack gap-2">
                    <?php foreach ($rows as $r): ?>
                        <?php
                        $val = (string)($r['value'] ?? '');
                        $clicks = (int)($r['clicks'] ?? 0);
                        if ($val === '' || $clicks <= 0) continue;

                        $pctAll = ta_pct($clicks, max(1, $totalClicks));
                        $pctBar = ($max > 0) ? ta_pct($clicks, $max) : 0.0;
                        if ($pctBar < 0) $pctBar = 0.0;
                        if ($pctBar > 100) $pctBar = 100.0;
                        ?>
                        <div class="p-2 border rounded-3 bg-white">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <div class="fw-semibold small text-truncate" style="max-width: 70%;" title="<?php echo ta_h($val); ?>">
                                    <?php echo ta_h($val); ?>
                                </div>
                                <div class="text-end small">
                                    <span class="fw-semibold"><?php echo (int)$clicks; ?></span>
                                    <span class="text-muted">(<?php echo number_format($pctAll, 1); ?>%)</span>
                                </div>
                            </div>
                            <div class="progress mt-2" style="height: 6px;">
                                <div class="progress-bar" role="progressbar"
                                     style="width: <?php echo number_format($pctBar, 2, '.', ''); ?>%;"
                                     aria-valuenow="<?php echo (int)round($pctBar); ?>"
                                     aria-valuemin="0" aria-valuemax="100"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

        </div>
    </div>
    <?php
}

$todayUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$defaultEnd = $todayUtc->format('Y-m-d');
$defaultStart = $todayUtc->modify('-30 days')->format('Y-m-d');

$startDate = (string)($_GET['start'] ?? $defaultStart);
$endDate = (string)($_GET['end'] ?? $defaultEnd);
if (!ta_is_date($startDate)) $startDate = $defaultStart;
if (!ta_is_date($endDate)) $endDate = $defaultEnd;

$pageUrl = (string)($_GET['page'] ?? '');
$pageUrl = trim($pageUrl);

$includeBots = (string)($_GET['include_bots'] ?? '0');
$includeBots = ($includeBots === '1') ? '1' : '0';

if ($pageUrl === '') {
    http_response_code(400);
    echo 'Missing page';
    exit;
}
if (strlen($pageUrl) > 3000) {
    http_response_code(400);
    echo 'Page value too long';
    exit;
}

$startUtc = $startDate . ' 00:00:00';
$endPlusUtc = (new DateTimeImmutable($endDate . ' 00:00:00', new DateTimeZone('UTC')))
    ->modify('+1 day')
    ->format('Y-m-d H:i:s');

$summary = Reports::pageSummary($pdo, [
    'start_utc' => $startUtc,
    'end_utc' => $endPlusUtc,
    'page_url' => $pageUrl,
    'include_bots' => $includeBots,
]);

$topPositions = Reports::pageTopPositions($pdo, [
    'start_utc' => $startUtc,
    'end_utc' => $endPlusUtc,
    'page_url' => $pageUrl,
    'limit' => 200,
    'include_bots' => $includeBots,
]);

$deviceBreakdown = Reports::pageDeviceBreakdown($pdo, [
    'start_utc' => $startUtc,
    'end_utc' => $endPlusUtc,
    'page_url' => $pageUrl,
    'include_bots' => $includeBots,
]);

$topLinks = Reports::pageTopLinks($pdo, [
    'start_utc' => $startUtc,
    'end_utc' => $endPlusUtc,
    'page_url' => $pageUrl,
    'limit' => 200,
    'include_bots' => $includeBots,
]);

$exportPositions = $baseUrl . '/admin/export_csv.php?t=page_positions'
    . '&start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&page=' . rawurlencode($pageUrl)
    . '&include_bots=' . rawurlencode($includeBots)
    . '&limit=5000';

$exportLinks = $baseUrl . '/admin/export_csv.php?t=page_links'
    . '&start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&page=' . rawurlencode($pageUrl)
    . '&include_bots=' . rawurlencode($includeBots)
    . '&limit=5000';

$backUrl = $baseUrl . '/admin/reports.php?start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&include_bots=' . rawurlencode($includeBots);

$toggleBotsUrl = $baseUrl . '/admin/report_page.php?page=' . rawurlencode($pageUrl)
    . '&start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&include_bots=' . (($includeBots === '1') ? '0' : '1');

AdminView::header('Page drilldown | ' . (string)ta_config('app.name', 'URL Click Tracker'));

$totalClicks = (int)($summary['total_clicks'] ?? 0);
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 m-0">Page drilldown</h1>
        <div class="text-muted small mt-1">
            <span class="fw-semibold">Page:</span> <?php echo ta_h(mb_strimwidth($pageUrl, 0, 140, '...')); ?>
            <?php if ($includeBots === '1'): ?>
                <span class="badge text-bg-warning ms-2">including bots</span>
            <?php else: ?>
                <span class="badge text-bg-success ms-2">bots excluded</span>
            <?php endif; ?>
        </div>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-secondary" href="<?php echo ta_h($backUrl); ?>">Back</a>
        <?php if ($includeBots === '1'): ?>
            <a class="btn btn-outline-success" href="<?php echo ta_h($toggleBotsUrl); ?>">Exclude bots</a>
        <?php else: ?>
            <a class="btn btn-outline-warning" href="<?php echo ta_h($toggleBotsUrl); ?>">Include bots</a>
        <?php endif; ?>
    </div>
</div>

<div class="card shadow-sm rounded-4 mb-3">
    <div class="card-body p-3 p-md-4">
        <div class="row g-3">
            <div class="col-12 col-lg-7">
                <div class="fw-semibold">Full page URL</div>
                <div class="mt-2">
                    <input class="form-control" value="<?php echo ta_h($pageUrl); ?>" readonly>
                </div>
                <div class="form-text">Date range is UTC: <?php echo ta_h($startDate); ?> to <?php echo ta_h($endDate); ?></div>
            </div>
            <div class="col-12 col-lg-5">
                <div class="row g-2">
                    <div class="col-4">
                        <div class="border rounded-3 p-3 bg-white">
                            <div class="text-muted small">Clicks</div>
                            <div class="h5 m-0"><?php echo (int)$summary['total_clicks']; ?></div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="border rounded-3 p-3 bg-white">
                            <div class="text-muted small">Positions</div>
                            <div class="h5 m-0"><?php echo (int)$summary['unique_positions']; ?></div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="border rounded-3 p-3 bg-white">
                            <div class="text-muted small">Links</div>
                            <div class="h5 m-0"><?php echo (int)$summary['unique_links']; ?></div>
                        </div>
                    </div>
                </div>
                <?php if ((string)($summary['error'] ?? '') !== ''): ?>
                    <div class="text-danger small mt-2"><?php echo ta_h((string)$summary['error']); ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-12 col-lg-6">
        <div class="card shadow-sm rounded-4 h-100">
            <div class="card-body p-0">
                <div class="p-3 p-md-4 d-flex flex-wrap justify-content-between align-items-start gap-2">
                    <div>
                        <div class="fw-semibold">Top positions on this page</div>
                        <div class="text-muted small mt-1">These are your winners for placement.</div>
                    </div>
                    <div>
                        <a class="btn btn-outline-primary btn-sm" href="<?php echo ta_h($exportPositions); ?>">Download CSV</a>
                    </div>
                </div>

                <?php if (($topPositions['error'] ?? '') !== ''): ?>
                    <div class="px-3 px-md-4 pb-4 text-danger small"><?php echo ta_h((string)$topPositions['error']); ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                            <tr>
                                <th>Position</th>
                                <th class="text-end" style="width:120px;">Clicks</th>
                            </tr>
                            </thead>
                            <tbody class="small">
                            <?php if (empty($topPositions['rows'])): ?>
                                <tr><td colspan="2" class="text-center text-muted py-4">No position data yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($topPositions['rows'] as $r): ?>
                                    <?php
                                    $pos = (string)($r['position'] ?? '');
                                    $clicks = (int)($r['clicks'] ?? 0);
                                    ?>
                                    <tr>
                                        <td><code><?php echo ta_h($pos); ?></code></td>
                                        <td class="text-end fw-semibold"><?php echo $clicks; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

            </div>
        </div>
    </div>

    <div class="col-12 col-lg-6">
        <div class="card shadow-sm rounded-4 h-100">
            <div class="card-body p-0">
                <div class="p-3 p-md-4 d-flex flex-wrap justify-content-between align-items-start gap-2">
                    <div>
                        <div class="fw-semibold">Top links clicked on this page</div>
                        <div class="text-muted small mt-1">This tells you what offers get clicks from this page.</div>
                    </div>
                    <div>
                        <a class="btn btn-outline-primary btn-sm" href="<?php echo ta_h($exportLinks); ?>">Download CSV</a>
                    </div>
                </div>

                <?php if (($topLinks['error'] ?? '') !== ''): ?>
                    <div class="px-3 px-md-4 pb-4 text-danger small"><?php echo ta_h((string)$topLinks['error']); ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                            <tr>
                                <th>Name</th>
                                <th style="width:180px;">Slug</th>
                                <th class="text-end" style="width:120px;">Clicks</th>
                            </tr>
                            </thead>
                            <tbody class="small">
                            <?php if (empty($topLinks['rows'])): ?>
                                <tr><td colspan="3" class="text-center text-muted py-4">No link data yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($topLinks['rows'] as $r): ?>
                                    <?php
                                    $id = (int)($r['id'] ?? 0);
                                    $name = (string)($r['name'] ?? '');
                                    $slug = (string)($r['slug'] ?? '');
                                    $clicks = (int)($r['clicks'] ?? 0);

                                    $drill = $baseUrl . '/admin/report_link.php?id=' . $id
                                        . '&start=' . rawurlencode($startDate)
                                        . '&end=' . rawurlencode($endDate)
                                        . '&include_bots=' . rawurlencode($includeBots);
                                    ?>
                                    <tr>
                                        <td class="fw-semibold">
                                            <a class="text-decoration-none" href="<?php echo ta_h($drill); ?>">
                                                <?php echo ta_h($name); ?>
                                            </a>
                                        </td>
                                        <td><code><?php echo ta_h($slug); ?></code></td>
                                        <td class="text-end fw-semibold"><?php echo $clicks; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

            </div>
        </div>
    </div>
</div>

<div class="row g-3 mt-1">
    <div class="col-12">
        <div class="card shadow-sm rounded-4">
            <div class="card-body p-3 p-md-4">
                <h2 class="h6 mb-2">Devices, browsers, and OS</h2>

                <?php if (!($deviceBreakdown['enabled'] ?? false)): ?>
                    <div class="alert alert-secondary mb-0">
                        Device tracking is not enabled yet. Create the optional <code>click_meta</code> table to record device, OS, and browser info.
                    </div>
                <?php else: ?>
                    <div class="row g-3">
                        <div class="col-12 col-lg-4">
                            <?php ta_render_breakdown_card('Device', (array)($deviceBreakdown['devices'] ?? []), $totalClicks, 'No device data in range.'); ?>
                        </div>
                        <div class="col-12 col-lg-4">
                            <?php ta_render_breakdown_card('Browser', (array)($deviceBreakdown['browsers'] ?? []), $totalClicks, 'No browser data in range.'); ?>
                        </div>
                        <div class="col-12 col-lg-4">
                            <?php ta_render_breakdown_card('OS', (array)($deviceBreakdown['os'] ?? []), $totalClicks, 'No OS data in range.'); ?>
                        </div>
                    </div>
                    <div class="text-muted small mt-3">
                        Percentages are relative to total clicks for this page in the selected UTC date range.
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php AdminView::footer(); ?>