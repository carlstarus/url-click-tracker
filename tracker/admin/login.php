<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/Csrf.php';
require_once TA_APP_PATH . '/Auth.php';

$pdo = ta_pdo();
$appName = (string)ta_config('app.name', 'URL Click Tracker');
$baseUrl = ta_base_url();

$return = (string)($_GET['return'] ?? '');
// Only ever send people back to a page inside this admin
if (!str_starts_with($return, ta_base_path() . '/admin/') || preg_match('/[\\\\\r\n]/', $return)) {
    $return = ta_base_path() . '/admin/index.php';
}

$exists = Auth::anyAdminExists($pdo);

$message = '';
$messageType = 'danger';

if (isset($_GET['logged_out'])) {
    $message = 'Logged out.';
    $messageType = 'success';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    if (!Csrf::verifyFromPost()) {
        $message = 'Security check failed. Refresh and try again.';
        $messageType = 'danger';
    } else {
        $email = (string)($_POST['email'] ?? '');
        $pass = (string)($_POST['password'] ?? '');

        $res = Auth::attemptLogin($pdo, $email, $pass);

        if (!empty($res['ok'])) {
            header('Location: ' . $return);
            exit;
        }

        $message = (string)($res['message'] ?? 'Login failed.');
        $messageType = 'danger';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo ta_h($appName); ?> Login</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
    <div class="row justify-content-center">
        <div class="col-12 col-lg-6 col-xl-5">
            <div class="card shadow-sm rounded-4">
                <div class="card-body p-4 p-md-5">
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                        <h1 class="h4 m-0"><?php echo ta_h($appName); ?> login</h1>
                        <span class="badge text-bg-secondary">Admin</span>
                    </div>

                    <div class="mt-3 text-muted">
                        Sign in to view reports and manage programs and links.
                    </div>

                    <?php if ($message !== ''): ?>
                        <div class="alert alert-<?php echo ta_h($messageType); ?> mt-4"><?php echo ta_h($message); ?></div>
                    <?php endif; ?>

                    <?php if (!$exists): ?>
                        <div class="alert alert-warning mt-4">
                            No admin user exists yet.
                            Run the installer at <code>install/</code> to create one.
                        </div>
                    <?php endif; ?>

                    <form method="post" action="<?php echo ta_h($baseUrl . '/admin/login.php?return=' . urlencode($return)); ?>" class="mt-4">
                        <?php echo Csrf::field(); ?>

                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" name="email" class="form-control" autocomplete="username" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Password</label>
                            <input type="password" name="password" class="form-control" autocomplete="current-password" required>
                        </div>

                        <button type="submit" name="login" value="1" class="btn btn-primary" <?php echo $exists ? '' : 'disabled'; ?>>
                            Log in
                        </button>

                        <a class="btn btn-outline-secondary ms-2" href="<?php echo ta_h($baseUrl . '/admin/index.php'); ?>">Back</a>
                    </form>

                </div>
            </div>

        </div>
    </div>
</div>
</body>
</html>