<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/Migrator.php';

function ta_migrate_denied(): never
{
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Forbidden';
    exit;
}

$expectedKey = (string)ta_config('setup.migrate_key', '');
$providedKey = (string)($_GET['key'] ?? '');

if ($expectedKey === '' || $expectedKey === 'CHANGE_ME_TO_A_LONG_RANDOM_MIGRATE_KEY') {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Set setup.migrate_key in config.php before running migrations.';
    exit;
}

if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
    ta_migrate_denied();
}

$pdo = null;
$dbError = '';
try {
    $pdo = ta_pdo();
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

$appName = (string)ta_config('app.name', 'URL Click Tracker');
$baseUrl = ta_base_url();

$results = null;
$ran = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_migrations'])) {
    $ran = true;

    if (!$pdo instanceof PDO) {
        $results = [
            'applied' => [],
            'skipped' => [],
            'errors' => ['Database connection failed: ' . $dbError],
        ];
    } else {
        $migrator = new Migrator($pdo, TA_BASE_PATH . '/migrations');
        $results = $migrator->runPending();
    }
}

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo ta_h($appName); ?> Migrations</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
    <div class="row justify-content-center">
        <div class="col-12 col-lg-10 col-xl-9">
            <div class="card shadow-sm rounded-4">
                <div class="card-body p-4 p-md-5">
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                        <h1 class="h4 m-0"><?php echo ta_h($appName); ?> migrations</h1>
                    </div>

                    <div class="mt-3 text-muted">
                        This will apply any pending .sql migration files in <code>migrations/</code>.
                    </div>

                    <div class="mt-4">
                        <?php if (!$pdo instanceof PDO): ?>
                            <div class="alert alert-danger mb-0">
                                <div class="fw-semibold">Database connection failed</div>
                                <div class="small mt-1"><?php echo ta_h($dbError); ?></div>
                                <div class="small mt-2">
                                    Check your DB settings in <code>config.php</code>.
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="alert alert-success mb-0">
                                <div class="fw-semibold">Database connection OK</div>
                                <div class="small mt-1">
                                    Ready to apply migrations.
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="mt-4">
                        <form method="post" action="<?php echo ta_h($baseUrl . '/admin/migrate.php?key=' . urlencode($providedKey)); ?>">
                            <button type="submit" name="run_migrations" value="1" class="btn btn-primary" <?php echo (!$pdo instanceof PDO) ? 'disabled' : ''; ?>>
                                Run migrations
                            </button>
                            <a class="btn btn-outline-secondary ms-2" href="<?php echo ta_h($baseUrl . '/admin/index.php'); ?>">Back to admin</a>
                        </form>
                    </div>

                    <?php if ($ran && is_array($results)): ?>
                        <div class="mt-4">
                            <?php if (!empty($results['applied'])): ?>
                                <div class="alert alert-success">
                                    <div class="fw-semibold">Applied</div>
                                    <div class="small mt-2">
                                        <?php echo ta_h(implode(', ', $results['applied'])); ?>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <?php if (!empty($results['skipped'])): ?>
                                <div class="alert alert-info">
                                    <div class="fw-semibold">Already applied</div>
                                    <div class="small mt-2">
                                        <?php echo ta_h(implode(', ', $results['skipped'])); ?>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <?php if (!empty($results['errors'])): ?>
                                <div class="alert alert-danger mb-0">
                                    <div class="fw-semibold">Errors</div>
                                    <ul class="small mt-2 mb-0">
                                        <?php foreach ($results['errors'] as $err): ?>
                                            <li><?php echo ta_h((string)$err); ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php endif; ?>

                            <?php if (empty($results['applied']) && empty($results['errors'])): ?>
                                <div class="alert alert-secondary mb-0">
                                    <div class="fw-semibold">Nothing to do</div>
                                    <div class="small mt-1">
                                        No pending migrations were found.
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="mt-4 small text-muted">
                        After this succeeds, go back to the admin.
                    </div>
                </div>
            </div>

            <div class="small text-muted mt-3">
                Keep your migrate key private. If you ever change it, update <code>setup.migrate_key</code> in <code>config.php</code>.
            </div>
        </div>
    </div>
</div>
</body>
</html>