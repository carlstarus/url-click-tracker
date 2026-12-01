<?php
declare(strict_types=1);

/*
*/

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/Auth.php';
require_once TA_APP_PATH . '/Csrf.php';
require_once TA_APP_PATH . '/AdminView.php';
require_once TA_APP_PATH . '/Programs.php';

Auth::requireLogin();

$pdo = ta_pdo();

$q = trim((string)($_GET['q'] ?? ''));
$status = trim((string)($_GET['status'] ?? ''));
$type = trim((string)($_GET['type'] ?? ''));
$network = trim((string)($_GET['network'] ?? ''));

$page = (int)($_GET['page'] ?? 1);
$perPage = (int)($_GET['per_page'] ?? 50);
if ($perPage <= 0) $perPage = 50;

$filters = [
    'q' => $q,
    'status' => $status,
    'type' => $type,
    'network' => $network,
];

$list = Programs::list($pdo, $filters, $page, $perPage);

$statuses = Programs::statuses();
$types = Programs::distinct($pdo, 'type');
$networks = Programs::distinct($pdo, 'network');

$baseUrl = ta_base_url();

AdminView::header('Programs | ' . (string)ta_config('app.name', 'URL Click Tracker'));

function ta_build_query(array $overrides = []): string
{
    $params = $_GET;
    foreach ($overrides as $k => $v) {
        if ($v === null) {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    return http_build_query($params);
}

?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 m-0">Affiliate programs</h1>
        <div class="text-muted small mt-1">
            Total: <?php echo (int)$list['total']; ?>
        </div>
    </div>

    <div class="d-flex gap-2">
        <a class="btn btn-primary" href="<?php echo ta_h($baseUrl . '/admin/program_new.php'); ?>">Add program</a>
    </div>
</div>

<div class="card shadow-sm rounded-4 mb-3">
    <div class="card-body p-3 p-md-4">
        <form method="get" action="<?php echo ta_h($baseUrl . '/admin/programs.php'); ?>">
            <div class="row g-2 align-items-end">
                <div class="col-12 col-lg-4">
                    <label class="form-label mb-1">Search</label>
                    <input type="text" name="q" value="<?php echo ta_h($q); ?>" class="form-control" placeholder="Company, products, network, type">
                </div>

                <div class="col-12 col-md-4 col-lg-2">
                    <label class="form-label mb-1">Status</label>
                    <select class="form-select" name="status">
                        <option value="">All</option>
                        <?php foreach ($statuses as $s): ?>
                            <option value="<?php echo ta_h($s); ?>" <?php echo ($status === $s) ? 'selected' : ''; ?>>
                                <?php echo ta_h(ucfirst($s)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12 col-md-4 col-lg-3">
                    <label class="form-label mb-1">Type</label>
                    <select class="form-select" name="type">
                        <option value="">All</option>
                        <?php foreach ($types as $t): ?>
                            <option value="<?php echo ta_h($t); ?>" <?php echo ($type === $t) ? 'selected' : ''; ?>>
                                <?php echo ta_h($t); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12 col-md-4 col-lg-3">
                    <label class="form-label mb-1">Network</label>
                    <select class="form-select" name="network">
                        <option value="">All</option>
                        <?php foreach ($networks as $n): ?>
                            <option value="<?php echo ta_h($n); ?>" <?php echo ($network === $n) ? 'selected' : ''; ?>>
                                <?php echo ta_h($n); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12 d-flex gap-2">
                    <button class="btn btn-outline-primary" type="submit">Apply</button>
                    <a class="btn btn-outline-secondary" href="<?php echo ta_h($baseUrl . '/admin/programs.php'); ?>">Reset</a>

                    <div class="ms-auto d-flex align-items-center gap-2">
                        <label class="form-label mb-0 small text-muted">Per page</label>
                        <select class="form-select form-select-sm" style="width:110px;" name="per_page" onchange="this.form.submit()">
                            <?php foreach ([25, 50, 100, 200] as $pp): ?>
                                <option value="<?php echo (int)$pp; ?>" <?php echo ($perPage === $pp) ? 'selected' : ''; ?>>
                                    <?php echo (int)$pp; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm rounded-4">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead class="table-light">
                <tr>
                    <th style="width:34%;">Company</th>
                    <th style="width:14%;">Status</th>
                    <th style="width:16%;">Network</th>
                    <th style="width:16%;">Type</th>
                    <th style="width:12%;">Commission</th>
                    <th class="text-end" style="width:8%;">Edit</th>
                </tr>
                </thead>
                <tbody class="small">
                <?php if (empty($list['rows'])): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">No programs found.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($list['rows'] as $row): ?>
                        <?php
                        $id = (int)$row['id'];
                        $company = (string)($row['company'] ?? '');
                        $st = (string)($row['program_status'] ?? 'unknown');
                        $net = (string)($row['network'] ?? '');
                        $ty = (string)($row['type'] ?? '');
                        $cv = $row['commission_value'];
                        $ct = (string)($row['commission_type'] ?? 'unknown');

                        $commissionText = '';
                        if ($cv !== null && $cv !== '') {
                            $commissionText = (string)$cv . ($ct === 'percent' ? '%' : '');
                            if ($ct === 'flat') $commissionText .= ' flat';
                            if ($ct === 'tiered') $commissionText .= ' tiered';
                        } else {
                            $commissionText = $ct;
                        }

                        $badge = 'secondary';
                        if ($st === 'active') $badge = 'success';
                        if ($st === 'paused') $badge = 'warning';
                        if ($st === 'rejected') $badge = 'danger';
                        ?>
                        <tr>
                            <td class="fw-semibold"><?php echo ta_h($company); ?></td>
                            <td><span class="badge text-bg-<?php echo ta_h($badge); ?>"><?php echo ta_h($st); ?></span></td>
                            <td><?php echo ta_h($net); ?></td>
                            <td><?php echo ta_h($ty); ?></td>
                            <td><?php echo ta_h($commissionText); ?></td>
                            <td class="text-end">
                                <a class="btn btn-sm btn-outline-primary"
                                   href="<?php echo ta_h($baseUrl . '/admin/program_edit.php?id=' . $id); ?>">
                                    Edit
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($list['pages'] > 1): ?>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3">
        <div class="small text-muted">
            Page <?php echo (int)$list['page']; ?> of <?php echo (int)$list['pages']; ?>
        </div>
        <div class="btn-group" role="group" aria-label="Pagination">
            <?php
            $prev = max(1, (int)$list['page'] - 1);
            $next = min((int)$list['pages'], (int)$list['page'] + 1);
            ?>
            <a class="btn btn-outline-secondary btn-sm <?php echo ((int)$list['page'] <= 1) ? 'disabled' : ''; ?>"
               href="<?php echo ta_h($baseUrl . '/admin/programs.php?' . ta_build_query(['page' => $prev])); ?>">
                Prev
            </a>
            <a class="btn btn-outline-secondary btn-sm <?php echo ((int)$list['page'] >= (int)$list['pages']) ? 'disabled' : ''; ?>"
               href="<?php echo ta_h($baseUrl . '/admin/programs.php?' . ta_build_query(['page' => $next])); ?>">
                Next
            </a>
        </div>
    </div>
<?php endif; ?>

<?php
AdminView::footer();