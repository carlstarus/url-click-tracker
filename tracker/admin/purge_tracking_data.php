<?php
declare(strict_types=1);

/*
  Purpose:
    Remove testing/garbage tracking data WITHOUT touching admin login.

  Clears:
    - click_meta
    - clicks
    - links
    - affiliate_programs

  Preserves:
    - admin_users
    - ta_migrations
*/

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/Auth.php';
require_once TA_APP_PATH . '/AdminView.php';

if (class_exists('Auth')) {
    if (method_exists('Auth', 'requireAdmin')) {
        Auth::requireAdmin();
    } elseif (method_exists('Auth', 'requireLogin')) {
        Auth::requireLogin();
    } elseif (method_exists('Auth', 'require_login')) {
        Auth::require_login();
    }
}

$pdo = ta_pdo();
$baseUrl = ta_base_url();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function ta_purge_h(string $s): string
{
    if (function_exists('ta_h')) return (string)ta_h($s);
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ta_purge_table_exists(PDO $pdo, string $table): bool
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

function ta_purge_count(PDO $pdo, string $table): int
{
    if (!ta_purge_table_exists($pdo, $table)) return 0;
    $sql = "SELECT COUNT(*) AS c FROM `{$table}`";
    $stmt = $pdo->query($sql);
    return (int)($stmt->fetch(PDO::FETCH_ASSOC)['c'] ?? 0);
}

function ta_purge_csrf_token(): string
{
    if (!isset($_SESSION['ta_csrf'])) {
        $_SESSION['ta_csrf'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['ta_csrf'];
}

function ta_purge_csrf_verify(string $token): bool
{
    $sess = (string)($_SESSION['ta_csrf'] ?? '');
    return $sess !== '' && hash_equals($sess, $token);
}

/**
 * Try TRUNCATE first (fast, resets auto increment). If it fails, fall back to DELETE + AUTO_INCREMENT reset.
 */
function ta_purge_clear_table(PDO $pdo, string $table): array
{
    if (!ta_purge_table_exists($pdo, $table)) {
        return ['ok' => true, 'method' => 'missing', 'error' => ''];
    }

    try {
        $pdo->exec("TRUNCATE TABLE `{$table}`");
        return ['ok' => true, 'method' => 'truncate', 'error' => ''];
    } catch (Throwable $e) {
        // Fallback
        try {
            $pdo->exec("DELETE FROM `{$table}`");
            // Reset AI (works for InnoDB)
            $pdo->exec("ALTER TABLE `{$table}` AUTO_INCREMENT = 1");
            return ['ok' => true, 'method' => 'delete', 'error' => ''];
        } catch (Throwable $e2) {
            return ['ok' => false, 'method' => 'failed', 'error' => $e2->getMessage()];
        }
    }
}

$title = 'Purge Tracking Data';

$tables = [
    'click_meta',
    'clicks',
    'links',
    'affiliate_programs',
];

$countsBefore = [];
foreach ($tables as $t) {
    $countsBefore[$t] = ta_purge_count($pdo, $t);
}

$didRun = false;
$ok = false;
$errors = [];
$results = [];
$confirmExpected = 'PURGE';
$confirmInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $confirmInput = trim((string)($_POST['confirm'] ?? ''));
    $csrf = (string)($_POST['csrf'] ?? '');

    if (!ta_purge_csrf_verify($csrf)) {
        $errors[] = 'Security check failed. Please refresh and try again.';
    } elseif ($confirmInput !== $confirmExpected) {
        $errors[] = 'Confirmation phrase did not match. Type PURGE exactly.';
    } else {
        $didRun = true;

        // Disable FK checks for the duration (safer with TRUNCATE and FK relationships)
        try {
            $pdo->exec("SET FOREIGN_KEY_CHECKS=0");
        } catch (Throwable $e) {
            // Non-fatal
        }

        // Important order due to foreign keys:
        // click_meta -> clicks -> links -> affiliate_programs
        $order = ['click_meta', 'clicks', 'links', 'affiliate_programs'];

        foreach ($order as $tbl) {
            $results[$tbl] = ta_purge_clear_table($pdo, $tbl);
            if (!($results[$tbl]['ok'] ?? false)) {
                $errors[] = "Failed clearing {$tbl}: " . (string)($results[$tbl]['error'] ?? 'Unknown error');
            }
        }

        try {
            $pdo->exec("SET FOREIGN_KEY_CHECKS=1");
        } catch (Throwable $e) {
            // Non-fatal
        }

        $ok = empty($errors);
    }
}

$countsAfter = [];
if ($didRun) {
    foreach ($tables as $t) {
        $countsAfter[$t] = ta_purge_count($pdo, $t);
    }
}

AdminView::header($title . ' | ' . (string)ta_config('app.name', 'URL Click Tracker'));
?>
<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <div class="text-muted small">Admin</div>
            <h1 class="h3 mb-0"><?php echo ta_purge_h($title); ?></h1>
            <div class="text-muted small mt-1">
                This deletes test data only. Admin login is not touched.
            </div>
        </div>
        <div class="d-flex gap-2">
            <a class="btn btn-outline-secondary btn-sm" href="<?php echo ta_purge_h(rtrim($baseUrl, '/') . '/admin/index.php'); ?>">Back to dashboard</a>
        </div>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger">
            <div class="fw-semibold mb-1">Purge failed</div>
            <ul class="mb-0">
                <?php foreach ($errors as $e): ?>
                    <li><?php echo ta_purge_h((string)$e); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php elseif ($didRun && $ok): ?>
        <div class="alert alert-success">
            <div class="fw-semibold mb-1">Purge complete</div>
            Tracking data has been removed.
        </div>
    <?php endif; ?>

    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <div class="card shadow-sm">
                <div class="card-body">
                    <h2 class="h5 mb-3">What will be deleted</h2>

                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                            <tr>
                                <th>Table</th>
                                <th class="text-end">Rows now</th>
                                <?php if ($didRun): ?>
                                    <th class="text-end">Rows after</th>
                                    <th class="text-end">Method</th>
                                <?php endif; ?>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($tables as $t): ?>
                                <tr>
                                    <td><code><?php echo ta_purge_h($t); ?></code></td>
                                    <td class="text-end"><?php echo (int)($countsBefore[$t] ?? 0); ?></td>
                                    <?php if ($didRun): ?>
                                        <td class="text-end"><?php echo (int)($countsAfter[$t] ?? 0); ?></td>
                                        <td class="text-end">
                                            <?php
                                            $m = (string)($results[$t]['method'] ?? '');
                                            if ($m === 'truncate') echo '<span class="badge bg-success">truncate</span>';
                                            elseif ($m === 'delete') echo '<span class="badge bg-warning text-dark">delete</span>';
                                            elseif ($m === 'missing') echo '<span class="badge bg-secondary">missing</span>';
                                            else echo '<span class="badge bg-danger">failed</span>';
                                            ?>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="text-muted small mt-3">
                        Note: affiliate programs do not auto-delete when links are deleted because your schema uses ON DELETE SET NULL.
                        This page clears the affiliate_programs table explicitly.
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-6">
            <div class="card shadow-sm border-danger">
                <div class="card-body">
                    <h2 class="h5 mb-2 text-danger">Danger zone</h2>
                    <div class="text-muted small mb-3">
                        This is permanent. Export anything you need first.
                    </div>

                    <form method="post" action="">
                        <input type="hidden" name="csrf" value="<?php echo ta_purge_h(ta_purge_csrf_token()); ?>">

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Type <code>PURGE</code> to confirm</label>
                            <input type="text" name="confirm" class="form-control" value="<?php echo ta_purge_h($confirmInput); ?>" autocomplete="off" spellcheck="false">
                        </div>

                        <button type="submit" class="btn btn-danger">Purge tracking data now</button>
                        <a class="btn btn-outline-secondary ms-2" href="<?php echo ta_purge_h(rtrim($baseUrl, '/') . '/admin/reports.php'); ?>">Cancel</a>
                    </form>

                    <div class="text-muted small mt-3">
                        Keeps: <code>admin_users</code>, <code>ta_migrations</code>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php AdminView::footer(); ?>