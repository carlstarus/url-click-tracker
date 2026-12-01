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

$programs = Links::programsForSelect($pdo);

$err = '';

$values = [
    'affiliate_program_id' => '',
    'name' => '',
    'slug' => '',
    'destination_url' => '',
    'active' => '1',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_link'])) {
    if (!Csrf::verifyFromPost()) {
        $err = 'Security check failed. Refresh and try again.';
    } else {
        foreach ($values as $k => $v) {
            $values[$k] = (string)($_POST[$k] ?? $values[$k]);
        }

        try {
            $newId = Links::create($pdo, $values);
            AdminView::setFlash('Link created.', 'success');
            header('Location: ' . $baseUrl . '/admin/link_edit.php?id=' . $newId);
            exit;
        } catch (Throwable $e) {
            $err = $e->getMessage();
        }
    }
}

AdminView::header('Add link | ' . (string)ta_config('app.name', 'URL Click Tracker'));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 m-0">Add link</h1>
        <div class="text-muted small mt-1">Create a tracked link (slug) that logs clicks and redirects.</div>
    </div>
    <div>
        <a class="btn btn-outline-secondary" href="<?php echo ta_h($baseUrl . '/admin/links.php'); ?>">Back</a>
    </div>
</div>

<?php if ($err !== ''): ?>
    <div class="alert alert-danger rounded-4 shadow-sm"><?php echo ta_h($err); ?></div>
<?php endif; ?>

<div class="card shadow-sm rounded-4">
    <div class="card-body p-3 p-md-4">
        <form method="post" action="<?php echo ta_h($baseUrl . '/admin/link_new.php'); ?>">
            <?php echo Csrf::field(); ?>

            <div class="row g-3">
                <div class="col-12 col-lg-6">
                    <label class="form-label">Name</label>
                    <input class="form-control" name="name" value="<?php echo ta_h($values['name']); ?>" required>
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Affiliate program</label>
                    <select class="form-select" name="affiliate_program_id">
                        <option value="">None</option>
                        <?php foreach ($programs as $p): ?>
                            <option value="<?php echo (int)$p['id']; ?>" <?php echo ((string)$p['id'] === (string)$values['affiliate_program_id']) ? 'selected' : ''; ?>>
                                <?php echo ta_h($p['company']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Slug</label>
                    <input class="form-control" name="slug" value="<?php echo ta_h($values['slug']); ?>" required placeholder="example: mushroom-grow-kit">
                    <div class="form-text">Lowercase letters and numbers are best. We normalize it on save.</div>
                </div>

                <div class="col-12 col-lg-6">
                    <label class="form-label">Active</label>
                    <select class="form-select" name="active">
                        <option value="1" <?php echo ($values['active'] === '1') ? 'selected' : ''; ?>>Active</option>
                        <option value="0" <?php echo ($values['active'] === '0') ? 'selected' : ''; ?>>Inactive</option>
                    </select>
                </div>

                <div class="col-12">
                    <label class="form-label">Destination URL</label>
                    <input class="form-control" name="destination_url" value="<?php echo ta_h($values['destination_url']); ?>" required placeholder="https://affiliate-network.com/your-link">
                </div>

                <div class="col-12">
                    <div class="alert alert-info mb-0">
                        Live tracking URL example:
                        <div class="mt-2">
                            <code><?php echo ta_h($baseUrl . '/go/' . trim((string)$values['slug'])); ?>?pos=inline_1</code>
                        </div>
                    </div>
                </div>

                <div class="col-12 d-flex gap-2">
                    <button class="btn btn-primary" type="submit" name="save_link" value="1">Create</button>
                    <a class="btn btn-outline-secondary" href="<?php echo ta_h($baseUrl . '/admin/links.php'); ?>">Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>

<?php AdminView::footer(); ?>