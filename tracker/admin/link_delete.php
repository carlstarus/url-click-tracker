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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Method Not Allowed';
    exit;
}

if (!Csrf::verifyFromPost()) {
    AdminView::setFlash('Security check failed. Try again.', 'danger');
    header('Location: ' . ta_base_url() . '/admin/links.php');
    exit;
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    AdminView::setFlash('Missing link id.', 'danger');
    header('Location: ' . ta_base_url() . '/admin/links.php');
    exit;
}

$pdo = ta_pdo();

try {
    Links::delete($pdo, $id);
    AdminView::setFlash('Link deleted.', 'success');
    header('Location: ' . ta_base_url() . '/admin/links.php');
    exit;
} catch (Throwable $e) {
    AdminView::setFlash($e->getMessage(), 'danger');
    header('Location: ' . ta_base_url() . '/admin/link_edit.php?id=' . $id);
    exit;
}