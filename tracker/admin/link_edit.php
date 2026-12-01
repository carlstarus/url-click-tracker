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

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    echo 'Missing id';
    exit;
}

$row = Links::getById($pdo, $id);
if (!$row) {
    http_response_code(404);
    echo 'Link not found';
    exit;
}

$programs = Links::programsForSelect($pdo);
$err = '';

$values = [
    'affiliate_program_id' => ($row['affiliate_program_id'] === null) ? '' : (string)$row['affiliate_program_id'],
    'name' => (string)($row['name'] ?? ''),
    'slug' => (string)($row['slug'] ?? ''),
    'destination_url' => (string)($row['destination_url'] ?? ''),
    'active' => ((int)($row['active'] ?? 0) === 1) ? '1' : '0',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_link'])) {
    if (!Csrf::verifyFromPost()) {
        $err = 'Security check failed. Refresh and try again.';
    } else {
        foreach ($values as $k => $v) {
            $values[$k] = (string)($_POST[$k] ?? $values[$k]);
        }

        try {
            Links::update($pdo, $id, $values);
            AdminView::setFlash('Link updated.', 'success');
            header('Location: ' . $baseUrl . '/admin/link_edit.php?id=' . $id);
            exit;
        } catch (Throwable $e) {
            $err = $e->getMessage();
        }
    }
}

$trackingUrl = $baseUrl . '/go/' . $values['slug'] . '?pos=inline_1';
$clickCount = Links::clickCount($pdo, $id);

AdminView::header('Edit link | ' . (string)ta_config('app.name', 'URL Click Tracker'));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 m-0">Edit link</h1>
        <div class="text-muted small mt-1">ID: <?php echo (int)$id; ?> | Clicks: <?php echo (int)$clickCount; ?></div>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-secondary" href="<?php echo ta_h($baseUrl . '/admin/links.php'); ?>">Back</a>
    </div>
</div>

<?php if ($err !== ''): ?>
    <div class="alert alert-danger rounded-4 shadow-sm"><?php echo ta_h($err); ?></div>
<?php endif; ?>

<div class="card shadow-sm rounded-4 mb-3">
    <div class="card-body p-3 p-md-4">
        <div class="fw-semibold">Tracking URL</div>
        <div class="text-muted small mt-1">This is live. It logs clicks and redirects.</div>

        <div class="input-group mt-3">
            <input type="text" class="form-control" value="<?php echo ta_h($trackingUrl); ?>" readonly id="taTrackingUrl">
            <button class="btn btn-outline-primary" type="button" id="taCopyBtn">Copy</button>
        </div>
        <div class="form-text">Change the pos value to match the link placement on the page.</div>
    </div>
</div>

<div class="card shadow-sm rounded-4">
    <div class="card-body p-3 p-md-4">
        <form method="post" action="<?php echo ta_h($baseUrl . '/admin/link_edit.php?id=' . $id); ?>">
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
                    <input class="form-control" name="slug" value="<?php echo ta_h($values['slug']); ?>" required>
                    <div class="form-text">We normalize slug on save. Keep it stable once you publish links.</div>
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
                    <input class="form-control" name="destination_url" value="<?php echo ta_h($values['destination_url']); ?>" required>
                </div>

                <div class="col-12 d-flex gap-2">
                    <button class="btn btn-primary" type="submit" name="save_link" value="1">Save</button>
                    <a class="btn btn-outline-secondary" href="<?php echo ta_h($baseUrl . '/admin/links.php'); ?>">Cancel</a>
                </div>

                <div class="col-12 mt-2">
                    <div class="border rounded-3 p-3 bg-white">
                        <div class="fw-semibold text-danger">Danger zone</div>
                        <div class="text-muted small mt-1">
                            Delete is blocked if this link has any clicks. In that case, set it inactive instead.
                        </div>

                        <form method="post" action="<?php echo ta_h($baseUrl . '/admin/link_delete.php'); ?>" class="mt-3"
                              onsubmit="return confirm('Delete this link? This cannot be undone.');">
                            <?php echo Csrf::field(); ?>
                            <input type="hidden" name="id" value="<?php echo (int)$id; ?>">
                            <button class="btn btn-outline-danger" type="submit">Delete link</button>
                        </form>
                    </div>
                </div>

            </div>
        </form>
    </div>
</div>

<script>
(function () {
  var btn = document.getElementById('taCopyBtn');
  var input = document.getElementById('taTrackingUrl');
  if (!btn || !input) return;

  btn.addEventListener('click', function () {
    try {
      input.select();
      input.setSelectionRange(0, 99999);
      var txt = input.value;

      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(txt).then(function () {
          btn.textContent = 'Copied';
          setTimeout(function () { btn.textContent = 'Copy'; }, 900);
        }).catch(function () {
          document.execCommand('copy');
          btn.textContent = 'Copied';
          setTimeout(function () { btn.textContent = 'Copy'; }, 900);
        });
      } else {
        document.execCommand('copy');
        btn.textContent = 'Copied';
        setTimeout(function () { btn.textContent = 'Copy'; }, 900);
      }
    } catch (e) {
      btn.textContent = 'Copy failed';
      setTimeout(function () { btn.textContent = 'Copy'; }, 900);
    }
  });
})();
</script>

<?php AdminView::footer(); ?>