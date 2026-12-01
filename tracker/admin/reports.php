<?php
declare(strict_types=1);

/*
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

$todayUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$defaultEnd = $todayUtc->format('Y-m-d');
$defaultStart = $todayUtc->modify('-30 days')->format('Y-m-d');

$startDate = (string)($_GET['start'] ?? $defaultStart);
$endDate = (string)($_GET['end'] ?? $defaultEnd);
$q = trim((string)($_GET['q'] ?? ''));
$onlyActive = (string)($_GET['only_active'] ?? '0');
$includeBots = (string)($_GET['include_bots'] ?? '0');
$limitPages = (int)($_GET['limit_pages'] ?? 50);
$limitCombos = (int)($_GET['limit_combos'] ?? 100);
$limitLinks = (int)($_GET['limit_links'] ?? 50);

if (!ta_is_date($startDate)) $startDate = $defaultStart;
if (!ta_is_date($endDate)) $endDate = $defaultEnd;

$startUtc = $startDate . ' 00:00:00';
$endPlusUtc = (new DateTimeImmutable($endDate . ' 00:00:00', new DateTimeZone('UTC')))
    ->modify('+1 day')
    ->format('Y-m-d H:i:s');

$includeBotsFlag = ($includeBots === '1');

$summary = Reports::summary($pdo, $startUtc, $endPlusUtc, $includeBotsFlag);

$topPages = Reports::topPages($pdo, [
    'start_utc' => $startUtc,
    'end_utc' => $endPlusUtc,
    'q' => $q,
    'limit' => $limitPages,
    'include_bots' => $includeBots,
]);

$topCombos = Reports::topPagePositions($pdo, [
    'start_utc' => $startUtc,
    'end_utc' => $endPlusUtc,
    'q' => $q,
    'limit' => $limitCombos,
    'include_bots' => $includeBots,
]);

$topLinks = Reports::topLinks($pdo, [
    'start_utc' => $startUtc,
    'end_utc' => $endPlusUtc,
    'q' => $q,
    'only_active' => $onlyActive,
    'limit' => $limitLinks,
    'include_bots' => $includeBots,
]);

$exportTopPages = $baseUrl . '/admin/export_csv.php?t=top_pages'
    . '&start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&q=' . rawurlencode($q)
    . '&include_bots=' . rawurlencode($includeBots)
    . '&limit=' . (int)$limitPages;

$exportTopCombos = $baseUrl . '/admin/export_csv.php?t=top_page_positions'
    . '&start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&q=' . rawurlencode($q)
    . '&include_bots=' . rawurlencode($includeBots)
    . '&limit=' . (int)$limitCombos;

$exportTopLinks = $baseUrl . '/admin/export_csv.php?t=top_links'
    . '&start=' . rawurlencode($startDate)
    . '&end=' . rawurlencode($endDate)
    . '&q=' . rawurlencode($q)
    . '&only_active=' . rawurlencode($onlyActive)
    . '&include_bots=' . rawurlencode($includeBots)
    . '&limit=' . (int)$limitLinks;

AdminView::header('Reports | ' . (string)ta_config('app.name', 'URL Click Tracker'));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 m-0">Reports</h1>
        <div class="text-muted small mt-1">
            Date range is interpreted as UTC. Total clicks: <?php echo (int)$summary['total_clicks']; ?>. Unique pages: <?php echo (int)$summary['unique_pages']; ?>.
        </div>
    </div>
</div>

<div class="card shadow-sm rounded-4 mb-3">
    <div class="card-body p-3 p-md-4">
        <form method="get" action="<?php echo ta_h($baseUrl . '/admin/reports.php'); ?>">
            <div class="row g-2 align-items-end">
                <div class="col-12 col-md-3">
                    <label class="form-label mb-1">Start date</label>
                    <input type="date" class="form-control" name="start" value="<?php echo ta_h($startDate); ?>">
                </div>

                <div class="col-12 col-md-3">
                    <label class="form-label mb-1">End date</label>
                    <input type="date" class="form-control" name="end" value="<?php echo ta_h($endDate); ?>">
                </div>

                <div class="col-12 col-md-4">
                    <label class="form-label mb-1">Search</label>
                    <input type="text" class="form-control" name="q" value="<?php echo ta_h($q); ?>" placeholder="Filter pages, links, programs">
                </div>

                <div class="col-12 col-md-2">
                    <label class="form-label mb-1">Only active links</label>
                    <select class="form-select" name="only_active">
                        <option value="0" <?php echo ($onlyActive !== '1') ? 'selected' : ''; ?>>No</option>
                        <option value="1" <?php echo ($onlyActive === '1') ? 'selected' : ''; ?>>Yes</option>
                    </select>
                </div>

                <div class="col-12 col-md-2">
                    <label class="form-label mb-1">Include bots</label>
                    <div class="form-check">
                        <input type="hidden" name="include_bots" value="0">
                        <input class="form-check-input" type="checkbox" id="include_bots" name="include_bots" value="1" <?php echo ($includeBots === '1') ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="include_bots">Yes</label>
                    </div>
                </div>

                <div class="col-12">
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <button class="btn btn-primary" type="submit">Apply</button>
                        <a class="btn btn-outline-secondary" href="<?php echo ta_h($baseUrl . '/admin/reports.php'); ?>">Reset</a>

                        <div class="ms-auto d-flex flex-wrap gap-2">
                            <div class="d-flex align-items-center gap-2">
                                <span class="small text-muted">Top pages</span>
                                <input type="number" class="form-control form-control-sm" style="width:90px" name="limit_pages" value="<?php echo (int)$limitPages; ?>" min="10" max="5000">
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <span class="small text-muted">Top page+pos</span>
                                <input type="number" class="form-control form-control-sm" style="width:90px" name="limit_combos" value="<?php echo (int)$limitCombos; ?>" min="10" max="5000">
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <span class="small text-muted">Top links</span>
                                <input type="number" class="form-control form-control-sm" style="width:90px" name="limit_links" value="<?php echo (int)$limitLinks; ?>" min="10" max="5000">
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </form>
    </div>
</div>

<div class="row g-3">
    <div class="col-12 col-lg-6">
        <div class="card shadow-sm rounded-4 h-100">
            <div class="card-body p-0">
                <div class="p-3 p-md-4 d-flex flex-wrap justify-content-between align-items-start gap-2">
                    <div>
                        <div class="fw-semibold">Top pages by clicks</div>
                        <div class="text-muted small mt-1">Click a page to drill down into positions and links for that page.</div>
                    </div>
                    <div>
                        <a class="btn btn-outline-primary btn-sm" href="<?php echo ta_h($exportTopPages); ?>">Download CSV</a>
                    </div>
                </div>

                <?php if ($topPages['error'] !== ''): ?>
                    <div class="px-3 px-md-4 pb-4 text-danger small"><?php echo ta_h($topPages['error']); ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                            <tr>
                                <th>Page URL</th>
                                <th class="text-end" style="width:110px;">Clicks</th>
                            </tr>
                            </thead>
                            <tbody class="small">
                            <?php if (empty($topPages['rows'])): ?>
                                <tr><td colspan="2" class="text-center text-muted py-4">No data for this date range.</td></tr>
                            <?php else: ?>
                                <?php foreach ($topPages['rows'] as $r): ?>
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
                        <div class="fw-semibold">Top page + position combos</div>
                        <div class="text-muted small mt-1">Click a page here too, then you can see the full breakdown for that page.</div>
                    </div>
                    <div>
                        <a class="btn btn-outline-primary btn-sm" href="<?php echo ta_h($exportTopCombos); ?>">Download CSV</a>
                    </div>
                </div>

                <?php if ($topCombos['error'] !== ''): ?>
                    <div class="px-3 px-md-4 pb-4 text-danger small"><?php echo ta_h($topCombos['error']); ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                            <tr>
                                <th>Page URL</th>
                                <th style="width:170px;">Position</th>
                                <th class="text-end" style="width:110px;">Clicks</th>
                            </tr>
                            </thead>
                            <tbody class="small">
                            <?php if (empty($topCombos['rows'])): ?>
                                <tr><td colspan="3" class="text-center text-muted py-4">No data for this date range.</td></tr>
                            <?php else: ?>
                                <?php foreach ($topCombos['rows'] as $r): ?>
                                    <?php
                                    $pageUrl = (string)($r['page_url'] ?? '');
                                    $pos = (string)($r['position'] ?? '');
                                    $clicks = (int)($r['clicks'] ?? 0);
                                    $drill = $baseUrl . '/admin/report_page.php?page=' . rawurlencode($pageUrl)
                                        . '&start=' . rawurlencode($startDate)
                                        . '&end=' . rawurlencode($endDate)
                                        . '&include_bots=' . rawurlencode($includeBots);
                                    ?>
                                    <tr>
                                        <td title="<?php echo ta_h($pageUrl); ?>">
                                            <a href="<?php echo ta_h($drill); ?>" class="text-decoration-none">
                                                <?php echo ta_h(mb_strimwidth($pageUrl, 0, 85, '...')); ?>
                                            </a>
                                        </td>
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

    <div class="col-12">
        <div class="card shadow-sm rounded-4">
            <div class="card-body p-0">
                <div class="p-3 p-md-4 d-flex flex-wrap justify-content-between align-items-start gap-2">
                    <div>
                        <div class="fw-semibold">Top links by clicks</div>
                        <div class="text-muted small mt-1">Click a link to drill down into which pages and positions feed it.</div>
                    </div>
                    <div>
                        <a class="btn btn-outline-primary btn-sm" href="<?php echo ta_h($exportTopLinks); ?>">Download CSV</a>
                    </div>
                </div>

                <?php if ($topLinks['error'] !== ''): ?>
                    <div class="px-3 px-md-4 pb-4 text-danger small"><?php echo ta_h($topLinks['error']); ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                            <tr>
                                <th style="width:26%;">Name</th>
                                <th style="width:18%;">Slug</th>
                                <th style="width:24%;">Program</th>
                                <th style="width:12%;">Active</th>
                                <th class="text-end" style="width:120px;">Clicks</th>
                            </tr>
                            </thead>
                            <tbody class="small">
                            <?php if (empty($topLinks['rows'])): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">No data for this date range.</td></tr>
                            <?php else: ?>
                                <?php foreach ($topLinks['rows'] as $r): ?>
                                    <?php
                                    $id = (int)($r['id'] ?? 0);
                                    $name = (string)($r['name'] ?? '');
                                    $slug = (string)($r['slug'] ?? '');
                                    $program = (string)($r['program_company'] ?? '');
                                    $activeFlag = (int)($r['active'] ?? 0) === 1;
                                    $clicks = (int)($r['clicks'] ?? 0);

                                    $drill = $baseUrl . '/admin/report_link.php?id=' . $id
                                        . '&start=' . rawurlencode($startDate)
                                        . '&end=' . rawurlencode($endDate)
                                        . '&include_bots=' . rawurlencode($includeBots);
                                    ?>
                                    <tr>
                                        <td class="fw-semibold">
                                            <a href="<?php echo ta_h($drill); ?>" class="text-decoration-none">
                                                <?php echo ta_h($name); ?>
                                            </a>
                                        </td>
                                        <td><code><?php echo ta_h($slug); ?></code></td>
                                        <td><?php echo ta_h($program); ?></td>
                                        <td>
                                            <?php if ($activeFlag): ?>
                                                <span class="badge text-bg-success">active</span>
                                            <?php else: ?>
                                                <span class="badge text-bg-secondary">inactive</span>
                                            <?php endif; ?>
                                        </td>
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

<?php AdminView::footer(); ?>