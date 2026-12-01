<?php
declare(strict_types=1);

/*
  - Carries include_bots through drilldowns + CSV
  - Adds Device, Browser, OS breakdown cards (from click_meta via Reports::linkDeviceBreakdown)
*/

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/Auth.php';
require_once TA_APP_PATH . '/AdminView.php';
require_once TA_APP_PATH . '/Reports.php';
require_once TA_APP_PATH . '/Links.php';

Auth::requireLogin();

$pdo = ta_pdo();
$baseUrl = ta_base_url();

function ta_is_date(string $s): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return false;
    $t = strtotime($s . ' 00:00:00');
    return $t !== false;
}

function ta_pct(int $part, int $whole): int
{
    if ($whole <= 0) return 0;
    $p = (int)round(($part / $whole) * 100);
    if ($p < 0) return 0;
    if ($p > 100) return 100;
    return $p;
}

function ta_breakdown_card(string $title, array $rows, int $totalClicks, string $emptyText): void
{
    ?>
    <div class="card shadow-sm rounded-4 h-100">
        <div class="card-body p-3 p-md-4">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                <div class="fw-semibold"><?php echo ta_h($title); ?></div>
                <div class="text-muted small">Top <?php echo 12; ?></div>
            </div>

            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light">
                    <tr>
                        <th><?php echo ta_h($title); ?></th>
                        <th class="text-end" style="width:90px;">Clicks</th>
                        <th style="width:140px;">Share</th>
                    </tr>
                    </thead>
                    <tbody class="small">
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="3" class="text-muted py-3"><?php echo ta_h($emptyText); ?></td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                            <?php
                            $val = (string)($r['value'] ?? '');
                            $clicks = (int)($r['clicks'] ?? 0);
                            if ($val === '' || $clicks <= 0) continue;
                            $pct = ta_pct($clicks, $totalClicks);
                            ?>
                            <tr>
                                <td title="<?php echo ta_h($val); ?>">
                                    <?php echo ta_h(mb_strimwidth($val, 0, 40, '...')); ?>
                                </td>
                                <td class="text-end fw-semibold"><?php echo (int)$clicks; ?></td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="progress flex-grow-1" style="height:8px;">
                                            <div class="progress-bar" role="progressbar" style="width: <?php echo (int)$pct; ?>%;" aria-valuenow="<?php echo (int)$pct; ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                        </div>
                                        <div class="text-muted" style="width:42px; text-align:right;"><?php echo (int)$pct; ?>%</div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="text-muted small mt-2">
                Breakdown is derived from user agent parsing stored in <code>click_meta</code>. Values may be blank if parsing is not yet enabled.
            </div>
        </div>
    </div>
    <?php
}

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    echo 'Missing id';
    exit;
}

$link = Links::getById($pdo, $id);
if (!$link) {
    http_response_code(404);
    echo 'Link not found';
    exit;
}

$includeBots = (string)($_GET['include_bots'] ?? '0');
$includeBots = ($includeBots === '1') ? '1' : '0';

$todayUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$defaultEnd = $todayUtc->format('Y-m-d');
$defaultStart = $todayUtc->modify('-30 days')->format('Y-m-d');

$startDate = (string)($_GET['start'] ?? $defaultStart);
$endDate = (string)($_GET['end'] ?? $defaultEnd);
if (!ta_is_date($startDate)) $startDate = $defaultStart;
if (!ta_is_date($endDate)) $endDate = $defaultEnd;

$startUtc = $startDate . ' 00:00:00';
$endPlusUtc = (new DateTimeImmutable($endDate . ' 00:00:00', new DateTimeZone('UTC')))
    ->modify('+1 day')
    ->format('Y-m-d H:i:s');

$summary = Reports::linkSummary($pdo, [
    'start_utc' => $startUtc,
    'end_utc' => $endPlusUtc,
    'link_id' => $id,
    'include_bots' => $includeBots,
]);

$topPages = Reports::linkTopPages($pdo, [
    'start_utc' => $startUtc,
    'end_utc' => $endPlusUtc,
    'link_id' => $id,
    'limit' => 200,
    'include_bots' => $includeBots,
]);

$topPositions = Reports::linkTopPositions($pdo, [
    'start_utc' => $startUtc,
    'end_utc' => $endPlusUtc,
    'link_id' => $id,
    'limit' => 200,
    'include_bots' => $includeBots,
]);

$deviceBreakdown = Reports::linkDeviceBreakdown($pdo, [
    'start_utc' => $startUtc,
    'end_utc' => $endPlusUtc,
    'link_id' => $id,
    'include_bots' => $includeBots,
]);

$slug = (string)($link['slug'] ?? '');
$trackingUrl = $baseUrl . '/go/' . $slug . '?pos=inline_1';

$exportPages = $baseUrl . '/admin/export_csv.php?t=link_pages'
    . '&start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&id=' . (int)$id
    . '&include_bots=' . rawurlencode($includeBots)
    . '&limit=5000';

$exportPositions = $baseUrl . '/admin/export_csv.php?t=link_positions'
    . '&start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&id=' . (int)$id
    . '&include_bots=' . rawurlencode($includeBots)
    . '&limit=5000';

$exportRaw = $baseUrl . '/admin/export_csv.php?t=link_clicks_raw'
    . '&start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&id=' . (int)$id
    . '&include_bots=' . rawurlencode($includeBots);

$backUrl = $baseUrl . '/admin/reports.php?start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&include_bots=' . rawurlencode($includeBots);

$toggleBotsUrl = $baseUrl . '/admin/report_link.php?id=' . (int)$id
    . '&start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&include_bots=' . (($includeBots === '1') ? '0' : '1');

$totalClicks = (int)($summary['total_clicks'] ?? 0);

AdminView::header('Link drilldown | ' . (string)ta_config('app.name', 'URL Click Tracker'));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 m-0">Link drilldown</h1>
        <div class="text-muted small mt-1">
            <span class="fw-semibold">Link:</span> <?php echo ta_h((string)($link['name'] ?? '')); ?> (<?php echo ta_h($slug); ?>)
            <?php if ($includeBots === '1'): ?>
                <span class="badge text-bg-warning ms-2">including bots</span>
            <?php else: ?>
                <span class="badge text-bg-success ms-2">bots excluded</span>
            <?php endif; ?>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-secondary" href="<?php echo ta_h($backUrl); ?>">Back</a>
        <a class="btn btn-outline-primary" href="<?php echo ta_h($baseUrl . '/admin/link_edit.php?id=' . $id); ?>">Edit link</a>
        <a class="btn btn-outline-success" href="<?php echo ta_h($exportRaw); ?>">Export raw clicks CSV</a>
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
                <div class="fw-semibold">Tracking URL</div>
                <div class="mt-2">
                    <input class="form-control" value="<?php echo ta_h($trackingUrl); ?>" readonly>
                </div>
                <div class="form-text">Date range is UTC: <?php echo ta_h($startDate); ?> to <?php echo ta_h($endDate); ?></div>
            </div>
            <div class="col-12 col-lg-5">
                <div class="row g-2">
                    <div class="col-4">
                        <div class="border rounded-3 p-3 bg-white">
                            <div class="text-muted small">Clicks</div>
                            <div class="h5 m-0"><?php echo (int)($summary['total_clicks'] ?? 0); ?></div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="border rounded-3 p-3 bg-white">
                            <div class="text-muted small">Pages</div>
                            <div class="h5 m-0"><?php echo (int)($summary['unique_pages'] ?? 0); ?></div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="border rounded-3 p-3 bg-white">
                            <div class="text-muted small">Positions</div>
                            <div class="h5 m-0"><?php echo (int)($summary['unique_positions'] ?? 0); ?></div>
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
                        <div class="fw-semibold">Top pages feeding this link</div>
                        <div class="text-muted small mt-1">This shows where the clicks come from.</div>
                    </div>
                    <div>
                        <a class="btn btn-outline-primary btn-sm" href="<?php echo ta_h($exportPages); ?>">Download CSV</a>
                    </div>
                </div>

                <?php if (($topPages['error'] ?? '') !== ''): ?>
                    <div class="px-3 px-md-4 pb-4 text-danger small"><?php echo ta_h((string)$topPages['error']); ?></div>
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
                            <?php if (empty($topPages['rows'] ?? [])): ?>
                                <tr><td colspan="2" class="text-center text-muted py-4">No page data yet.</td></tr>
                            <?php else: ?>
                                <?php foreach (($topPages['rows'] ?? []) as $r): ?>
                                    <?php
                                    $pageUrl = (string)($r['page_url'] ?? '');
                                    $clicks = (int)($r['clicks'] ?? 0);
                                    $drill = $baseUrl . '/admin/report_page.php?page=' . rawurlencode($pageUrl)
                                        . '&start=' . rawurlencode($startDate)
                                        . '&end=' . rawurlencode($endDate)
                                        . '&include_bots=' . rawurlencode($includeBots);
                                    ?>
                                    <tr>
                                        <td title="<?php echo ta_h($pageUrl); ?>">
                                            <a href="<?php echo ta_h($drill); ?>" class="text-decoration-none">
                                                <?php echo ta_h(mb_strimwidth($pageUrl, 0, 120, '...')); ?>
                                            </a>
                                        </td>
                                        <td class="text-end fw-semibold"><?php echo (int)$clicks; ?></td>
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
                        <div class="fw-semibold">Top positions for this link</div>
                        <div class="text-muted small mt-1">This tells you which placement types work best for this offer.</div>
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
                            <?php if (empty($topPositions['rows'] ?? [])): ?>
                                <tr><td colspan="2" class="text-center text-muted py-4">No position data yet.</td></tr>
                            <?php else: ?>
                                <?php foreach (($topPositions['rows'] ?? []) as $r): ?>
                                    <?php
                                    $pos = (string)($r['position'] ?? '');
                                    $clicks = (int)($r['clicks'] ?? 0);
                                    ?>
                                    <tr>
                                        <td><code><?php echo ta_h($pos); ?></code></td>
                                        <td class="text-end fw-semibold"><?php echo (int)$clicks; ?></td>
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

<div class="row g-3 mt-3">
    <div class="col-12">
        <div class="card shadow-sm rounded-4">
            <div class="card-body p-3 p-md-4">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                    <div>
                        <h2 class="h6 mb-0">Devices, browsers, and OS</h2>
                        <div class="text-muted small mt-1">Aggregated breakdown for this link in the selected UTC range.</div>
                    </div>
                    <div class="text-muted small">
                        Total clicks in range: <span class="fw-semibold"><?php echo (int)$totalClicks; ?></span>
                    </div>
                </div>

                <?php if (!($deviceBreakdown['enabled'] ?? false)): ?>
                    <div class="alert alert-secondary mb-0">
                        Device tracking is not enabled yet. Create the optional <code>click_meta</code> table to record device, OS, and browser info.
                    </div>
                <?php else: ?>
                    <div class="row g-3">
                        <div class="col-12 col-lg-4">
                            <?php
                            ta_breakdown_card(
                                'Device',
                                (array)($deviceBreakdown['devices'] ?? []),
                                $totalClicks,
                                'No device data in range.'
                            );
                            ?>
                        </div>
                        <div class="col-12 col-lg-4">
                            <?php
                            ta_breakdown_card(
                                'Browser',
                                (array)($deviceBreakdown['browsers'] ?? []),
                                $totalClicks,
                                'No browser data in range.'
                            );
                            ?>
                        </div>
                        <div class="col-12 col-lg-4">
                            <?php
                            ta_breakdown_card(
                                'OS',
                                (array)($deviceBreakdown['os'] ?? []),
                                $totalClicks,
                                'No OS data in range.'
                            );
                            ?>
                        </div>
                    </div>
                <?php endif; ?>

            </div>
        </div>
    </div>
</div>

<?php AdminView::footer(); ?>