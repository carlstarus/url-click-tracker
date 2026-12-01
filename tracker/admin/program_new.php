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

$statuses = Programs::statuses();
$commissionTypes = Programs::commissionTypes();

$err = '';

$values = [
    'website' => '',
    'type' => '',
    'company' => '',
    'products' => '',
    'commission_value' => '',
    'commission_type' => 'unknown',
    'affiliate_page_url' => '',
    'network' => '',
    'program_status' => 'unknown',
    'cookie_days' => '',
    'payout_terms' => '',
    'currency' => '',
    'payout_threshold' => '',
    'notes' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_program'])) {
    if (!Csrf::verifyFromPost()) {
        $err = 'Security check failed. Refresh and try again.';
    } else {
        foreach ($values as $k => $v) {
            $values[$k] = (string)($_POST[$k] ?? $values[$k]);
        }

        try {
            $newId = Programs::create($pdo, $values);
            AdminView::setFlash('Program created.', 'success');
            header('Location: ' . $baseUrl . '/admin/program_edit.php?id=' . $newId);
            exit;
        } catch (Throwable $e) {
            $err = $e->getMessage();
        }
    }
}

AdminView::header('Add program | ' . (string)ta_config('app.name', 'URL Click Tracker'));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 m-0">Add affiliate program</h1>
        <div class="text-muted small mt-1">Enter your program details.</div>
    </div>
    <div>
        <a class="btn btn-outline-secondary" href="<?php echo ta_h($baseUrl . '/admin/programs.php'); ?>">Back</a>
    </div>
</div>

<?php if ($err !== ''): ?>
    <div class="alert alert-danger rounded-4 shadow-sm"><?php echo ta_h($err); ?></div>
<?php endif; ?>

<div class="card shadow-sm rounded-4">
    <div class="card-body p-3 p-md-4">
        <form method="post" action="<?php echo ta_h($baseUrl . '/admin/program_new.php'); ?>">
            <?php echo Csrf::field(); ?>

            <div class="row g-3">
                <div class="col-12 col-lg-6">
                    <label class="form-label">Company</label>
                    <input class="form-control" name="company" value="<?php echo ta_h($values['company']); ?>" required>
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Network</label>
                    <input class="form-control" name="network" value="<?php echo ta_h($values['network']); ?>" placeholder="Impact, CJ, ShareASale, direct">
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Type</label>
                    <input class="form-control" name="type" value="<?php echo ta_h($values['type']); ?>" placeholder="Supplies, lab gear, grow kits">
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
                    <input class="form-control" name="products" value="<?php echo ta_h($values['products']); ?>" placeholder="What do they sell">
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Website</label>
                    <input class="form-control" name="website" value="<?php echo ta_h($values['website']); ?>" placeholder="https://example.com or domain">
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Affiliate page URL</label>
                    <input class="form-control" name="affiliate_page_url" value="<?php echo ta_h($values['affiliate_page_url']); ?>" placeholder="Program signup or landing page">
                </div>

                <div class="col-12 col-lg-4">
                    <label class="form-label">Commission value</label>
                    <input class="form-control" name="commission_value" value="<?php echo ta_h($values['commission_value']); ?>" placeholder="Example: 10 or 25">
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
                    <input class="form-control" name="cookie_days" value="<?php echo ta_h($values['cookie_days']); ?>" placeholder="Example: 30">
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Payout terms</label>
                    <input class="form-control" name="payout_terms" value="<?php echo ta_h($values['payout_terms']); ?>" placeholder="net-30, net-60, monthly">
                </div>

                <div class="col-12 col-lg-3">
                    <label class="form-label">Currency</label>
                    <input class="form-control" name="currency" value="<?php echo ta_h($values['currency']); ?>" placeholder="USD">
                </div>

                <div class="col-12 col-lg-3">
                    <label class="form-label">Payout threshold</label>
                    <input class="form-control" name="payout_threshold" value="<?php echo ta_h($values['payout_threshold']); ?>" placeholder="Example: 50">
                </div>

                <div class="col-12">
                    <label class="form-label">Notes</label>
                    <textarea class="form-control" name="notes" rows="4"><?php echo ta_h($values['notes']); ?></textarea>
                </div>

                <div class="col-12 d-flex gap-2">
                    <button class="btn btn-primary" type="submit" name="save_program" value="1">Create</button>
                    <a class="btn btn-outline-secondary" href="<?php echo ta_h($baseUrl . '/admin/programs.php'); ?>">Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>

<?php
AdminView::footer();