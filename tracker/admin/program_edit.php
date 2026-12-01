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
$baseUrl = ta_base_url();

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    echo 'Missing id';
    exit;
}

$row = Programs::getById($pdo, $id);
if (!$row) {
    http_response_code(404);
    echo 'Program not found';
    exit;
}

$statuses = Programs::statuses();
$commissionTypes = Programs::commissionTypes();

$err = '';

$values = [
    'website' => (string)($row['website'] ?? ''),
    'type' => (string)($row['type'] ?? ''),
    'company' => (string)($row['company'] ?? ''),
    'products' => (string)($row['products'] ?? ''),
    'commission_value' => ($row['commission_value'] === null) ? '' : (string)$row['commission_value'],
    'commission_type' => (string)($row['commission_type'] ?? 'unknown'),
    'affiliate_page_url' => (string)($row['affiliate_page_url'] ?? ''),
    'network' => (string)($row['network'] ?? ''),
    'program_status' => (string)($row['program_status'] ?? 'unknown'),
    'cookie_days' => ($row['cookie_days'] === null) ? '' : (string)$row['cookie_days'],
    'payout_terms' => (string)($row['payout_terms'] ?? ''),
    'currency' => (string)($row['currency'] ?? ''),
    'payout_threshold' => ($row['payout_threshold'] === null) ? '' : (string)$row['payout_threshold'],
    'notes' => (string)($row['notes'] ?? ''),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_program'])) {
    if (!Csrf::verifyFromPost()) {
        $err = 'Security check failed. Refresh and try again.';
    } else {
        foreach ($values as $k => $v) {
            $values[$k] = (string)($_POST[$k] ?? $values[$k]);
        }

        try {
            Programs::update($pdo, $id, $values);
            AdminView::setFlash('Program updated.', 'success');
            header('Location: ' . $baseUrl . '/admin/program_edit.php?id=' . $id);
            exit;
        } catch (Throwable $e) {
            $err = $e->getMessage();
        }
    }
}

AdminView::header('Edit program | ' . (string)ta_config('app.name', 'URL Click Tracker'));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 m-0">Edit affiliate program</h1>
        <div class="text-muted small mt-1">ID: <?php echo (int)$id; ?></div>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-secondary" href="<?php echo ta_h($baseUrl . '/admin/programs.php'); ?>">Back</a>
    </div>
</div>

<?php if ($err !== ''): ?>
    <div class="alert alert-danger rounded-4 shadow-sm"><?php echo ta_h($err); ?></div>
<?php endif; ?>

<div class="card shadow-sm rounded-4">
    <div class="card-body p-3 p-md-4">
        <form method="post" action="<?php echo ta_h($baseUrl . '/admin/program_edit.php?id=' . $id); ?>">
            <?php echo Csrf::field(); ?>

            <div class="row g-3">
                <div class="col-12 col-lg-6">
                    <label class="form-label">Company</label>
                    <input class="form-control" name="company" value="<?php echo ta_h($values['company']); ?>" required>
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Network</label>
                    <input class="form-control" name="network" value="<?php echo ta_h($values['network']); ?>">
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Type</label>
                    <input class="form-control" name="type" value="<?php echo ta_h($values['type']); ?>">
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Status</label>
                    <select class="form-select" name="program_status">
                        <?php foreach ($statuses as $s): ?>
                            <option value="<?php echo ta_h($s); ?>" <?php echo ($values['program_status'] === $s) ? 'selected' : ''; ?>>
                                <?php echo ta_h(ucfirst($s)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12">
                    <label class="form-label">Products</label>
                    <input class="form-control" name="products" value="<?php echo ta_h($values['products']); ?>">
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Website</label>
                    <input class="form-control" name="website" value="<?php echo ta_h($values['website']); ?>">
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Affiliate page URL</label>
                    <input class="form-control" name="affiliate_page_url" value="<?php echo ta_h($values['affiliate_page_url']); ?>">
                </div>

                <div class="col-12 col-lg-4">
                    <label class="form-label">Commission value</label>
                    <input class="form-control" name="commission_value" value="<?php echo ta_h($values['commission_value']); ?>">
                </div>

                <div class="col-12 col-lg-4">
                    <label class="form-label">Commission type</label>
                    <select class="form-select" name="commission_type">
                        <?php foreach ($commissionTypes as $ct): ?>
                            <option value="<?php echo ta_h($ct); ?>" <?php echo ($values['commission_type'] === $ct) ? 'selected' : ''; ?>>
                                <?php echo ta_h($ct); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12 col-lg-4">
                    <label class="form-label">Cookie days</label>
                    <input class="form-control" name="cookie_days" value="<?php echo ta_h($values['cookie_days']); ?>">
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Payout terms</label>
                    <input class="form-control" name="payout_terms" value="<?php echo ta_h($values['payout_terms']); ?>">
                </div>

                <div class="col-12 col-lg-3">
                    <label class="form-label">Currency</label>
                    <input class="form-control" name="currency" value="<?php echo ta_h($values['currency']); ?>">
                </div>

                <div class="col-12 col-lg-3">
                    <label class="form-label">Payout threshold</label>
                    <input class="form-control" name="payout_threshold" value="<?php echo ta_h($values['payout_threshold']); ?>">
                </div>

                <div class="col-12">
                    <label class="form-label">Notes</label>
                    <textarea class="form-control" name="notes" rows="4"><?php echo ta_h($values['notes']); ?></textarea>
                </div>

                <div class="col-12 d-flex gap-2">
                    <button class="btn btn-primary" type="submit" name="save_program" value="1">Save</button>
                    <a class="btn btn-outline-secondary" href="<?php echo ta_h($baseUrl . '/admin/programs.php'); ?>">Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>

<?php
AdminView::footer();