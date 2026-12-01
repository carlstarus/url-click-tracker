<?php
declare(strict_types=1);

// Send visitors to the installer or the admin, wherever the tracker is installed.
header('Cache-Control: no-store');
header('Location: ' . (is_file(__DIR__ . '/config.php') ? 'admin/' : 'install/'), true, 302);
exit;
