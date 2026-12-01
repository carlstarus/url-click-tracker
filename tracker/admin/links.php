<?php
declare(strict_types=1);

/*
*/

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/Auth.php';
require_once TA_APP_PATH . '/Csrf.php';
require_once TA_APP_PATH . '/AdminView.php';
require_once TA_APP_PATH . '/Links.php';

Auth::requireLogin();

$pdo = ta_pdo();
$baseUrl = ta_base_url();

$q = trim((string)($_GET['q'] ?? ''));
$programId = trim((string)($_GET['program_id'] ?? ''));
$active = trim((string)($_GET['active'] ?? ''));

$page = (int)($_GET['page'] ?? 1);
$perPage = (int)($_GET['per_page'] ?? 50);
if ($perPage <= 0) $perPage = 50;

$filters = [
    'q' => $q,
    'program_id' => $programId,
    'active' => $active,
];

$list = Links::list($pdo, $filters, $page, $perPage);
$programs = Links::programsForSelect($pdo);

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

AdminView::header('Links | ' . (string)ta_config('app.name', 'URL Click Tracker'));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 m-0">Links</h1>
        <div class="text-muted small mt-1">Total: <?php echo (int)$list['total']; ?></div>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-primary" href="<?php echo ta_h($baseUrl . '/admin/link_new.php'); ?>">Add link</a>
    </div>
</div>

<div class="card shadow-sm rounded-4 mb-3">
    <div class="card-body p-3 p-md-4">
        <form method="get" action="<?php echo ta_h($baseUrl . '/admin/links.php'); ?>">
            <div class="row g-2 align-items-end">
                <div class="col-12 col-lg-4">
                    <label class="form-label mb-1">Search</label>
                    <input type="text" name="q" value="<?php echo ta_h($q); ?>" class="form-control" placeholder="Name, slug, destination, program">
                </div>

                <div class="col-12 col-md-6 col-lg-4">
                    <label class="form-label mb-1">Program</label>
                    <select class="form-select" name="program_id">
                        <option value="">All</option>
                        <?php foreach ($programs as $p): ?>
                            <option value="<?php echo (int)$p['id']; ?>" <?php echo ((string)$p['id'] === $programId) ? 'selected' : ''; ?>>
                                <?php echo ta_h($p['company']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12 col-md-6 col-lg-2">
                    <label class="form-label mb-1">Active</label>
                    <select class="form-select" name="active">
                        <option value="">All</option>
                        <option value="1" <?php echo ($active === '1') ? 'selected' : ''; ?>>Active</option>
                        <option value="0" <?php echo ($active === '0') ? 'selected' : ''; ?>>Inactive</option>
                    </select>
                </div>

                <div class="col-12 col-lg-2 d-flex align-items-end gap-2">
                    <button class="btn btn-outline-primary w-100" type="submit">Apply</button>
                    <a class="btn btn-outline-secondary w-100" href="<?php echo ta_h($baseUrl . '/admin/links.php'); ?>">Reset</a>
                </div>

                <div class="col-12 d-flex justify-content-end">
                    <div class="d-flex align-items-center gap-2">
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
                    <th style="width:22%;">Name</th>
                    <th style="width:16%;">Slug</th>
                    <th style="width:20%;">Program</th>
                    <th style="width:12%;">Active</th>
                    <th style="width:22%;">Destination</th>
                    <th class="text-end" style="width:8%;">Edit</th>
                </tr>
                </thead>
                <tbody class="small">
                <?php if (empty($list['rows'])): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">No links found.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($list['rows'] as $row): ?>
                        <?php
                        $id = (int)$row['id'];
                        $name = (string)($row['name'] ?? '');
                        $slug = (string)($row['slug'] ?? '');
                        $programCompany = (string)($row['program_company'] ?? '');
                        $isActive = (int)($row['active'] ?? 0) === 1;
                        $dest = (string)($row['destination_url'] ?? '');

                        $destShort = $dest;
                        if (mb_strlen($destShort) > 60) {
                            $destShort = mb_substr($destShort, 0, 57) . '...';
                        }
                        ?>
                        <tr>
                            <td class="fw-semibold"><?php echo ta_h($name); ?></td>
                            <td><code><?php echo ta_h($slug); ?></code></td>
                            <td><?php echo ta_h($programCompany); ?></td>
                            <td>
                                <?php if ($isActive): ?>
                                    <span class="badge text-bg-success">active</span>
                                <?php else: ?>
                                    <span class="badge text-bg-secondary">inactive</span>
                                <?php endif; ?>
                            </td>
                            <td title="<?php echo ta_h($dest); ?>"><?php echo ta_h($destShort); ?></td>
                            <td class="text-end">
                                <a class="btn btn-sm btn-outline-primary" href="<?php echo ta_h($baseUrl . '/admin/link_edit.php?id=' . $id); ?>">Edit</a>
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
        <div class="small text-muted">Page <?php echo (int)$list['page']; ?> of <?php echo (int)$list['pages']; ?></div>
        <div class="btn-group" role="group" aria-label="Pagination">
            <?php
            $prev = max(1, (int)$list['page'] - 1);
            $next = min((int)$list['pages'], (int)$list['page'] + 1);
            ?>
            <a class="btn btn-outline-secondary btn-sm <?php echo ((int)$list['page'] <= 1) ? 'disabled' : ''; ?>"
               href="<?php echo ta_h($baseUrl . '/admin/links.php?' . ta_build_query(['page' => $prev])); ?>">
                Prev
            </a>
            <a class="btn btn-outline-secondary btn-sm <?php echo ((int)$list['page'] >= (int)$list['pages']) ? 'disabled' : ''; ?>"
               href="<?php echo ta_h($baseUrl . '/admin/links.php?' . ta_build_query(['page' => $next])); ?>">
                Next
            </a>
        </div>
    </div>
<?php endif; ?>

<?php AdminView::footer(); ?>