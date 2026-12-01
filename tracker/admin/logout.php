<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/Auth.php';

Auth::logout();

header('Location: ' . ta_base_url() . '/admin/login.php?logged_out=1');
exit;