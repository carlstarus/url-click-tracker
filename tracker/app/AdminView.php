<?php
declare(strict_types=1);

/*
  Professional admin shell:
  - Left sidebar navigation (active states)
  - Top bar with user + quick links
  - Responsive sidebar toggle for mobile
  - Cache-busting asset versions using filemtime()
  - Adds Health page link if /admin/health.php exists
  - Adds Purge Tracking Data link (Danger zone) if /admin/purge_tracking_data.php exists
  - Adds flash messages: AdminView::setFlash() + auto render
*/

final class AdminView
{
    private const FLASH_KEY = 'ta_flash';

    public static function setFlash(string $message, string $type = 'success'): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        $type = trim($type);
        if ($type === '') $type = 'info';

        $_SESSION[self::FLASH_KEY] = [
            'message' => $message,
            'type' => $type,
        ];
    }

    private static function pullFlash(): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        if (!isset($_SESSION[self::FLASH_KEY]) || !is_array($_SESSION[self::FLASH_KEY])) {
            return null;
        }

        $flash = $_SESSION[self::FLASH_KEY];
        unset($_SESSION[self::FLASH_KEY]);

        $msg = (string)($flash['message'] ?? '');
        $type = (string)($flash['type'] ?? 'info');

        $msg = trim($msg);
        $type = trim($type);

        if ($msg === '') return null;
        if ($type === '') $type = 'info';

        return ['message' => $msg, 'type' => $type];
    }

    private static function renderFlash(): void
    {
        $flash = self::pullFlash();
        if (!$flash) return;

        $msg = (string)$flash['message'];
        $type = (string)$flash['type'];

        // Map to Bootstrap alert types safely
        $allowed = ['primary','secondary','success','danger','warning','info','light','dark'];
        if (!in_array($type, $allowed, true)) {
            $type = 'info';
        }

        $esc = static function (string $s): string {
            if (function_exists('ta_h')) return (string)ta_h($s);
            return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };

        echo '<div class="alert alert-' . $esc($type) . ' rounded-4 shadow-sm mb-3">';
        echo $esc($msg);
        echo '</div>';
    }

    public static function header(string $title = 'Admin'): void
    {
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
        }

        $baseUrl = function_exists('ta_base_url') ? (string)ta_base_url() : '';
        $appName = function_exists('ta_config') ? (string)ta_config('app.name', 'URL Click Tracker') : 'URL Click Tracker';

        $esc = static function (string $s): string {
            if (function_exists('ta_h')) return (string)ta_h($s);
            return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };

        $currentPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $currentPath = is_string($currentPath) ? $currentPath : '';

        $root = dirname(__DIR__);
        $adminDir = $root . '/admin/';

        $resolveAdminFile = static function (array $candidates) use ($adminDir): ?string {
            foreach ($candidates as $f) {
                $f = trim((string)$f);
                if ($f === '') continue;
                if (file_exists($adminDir . $f)) return $f;
            }
            return null;
        };

        $adminUrl = static function (string $file) use ($baseUrl): string {
            return rtrim($baseUrl, '/') . '/admin/' . ltrim($file, '/');
        };

        $isActive = static function (string $url) use ($currentPath): bool {
            $p = parse_url($url, PHP_URL_PATH);
            $p = is_string($p) ? $p : '';
            if ($p === '') return false;

            if ($p === $currentPath) return true;
            if (substr($currentPath, -strlen($p)) === $p) return true;

            return false;
        };

        // Detect your actual filenames (first one found wins)
        $dashboardFile = $resolveAdminFile(['index.php', 'dashboard.php', 'home.php']) ?? 'index.php';
        $programsFile  = $resolveAdminFile(['affiliate_programs.php', 'programs.php']) ?? 'affiliate_programs.php';
        $linksFile     = $resolveAdminFile(['links.php']) ?? 'links.php';
        $reportsFile   = $resolveAdminFile(['reports.php']) ?? 'reports.php';
        $settingsFile  = $resolveAdminFile(['settings.php']) ?? null;
        $logsFile      = $resolveAdminFile(['logs.php']) ?? null;
        $healthFile    = $resolveAdminFile(['health.php', 'status.php']) ?? null;

        // Danger zone tool
        $purgeFile     = $resolveAdminFile(['purge_tracking_data.php']) ?? null;

        $logoutFile    = $resolveAdminFile(['logout.php']) ?? null;
        $loginFile     = $resolveAdminFile(['login.php']) ?? 'login.php';

        // User display (defensive)
        $userLabel = '';
        $userEmail = '';
        if (class_exists('Auth')) {
            if (method_exists('Auth', 'user')) {
                $u = Auth::user();
                if (is_array($u)) {
                    $userLabel = (string)($u['name'] ?? $u['email'] ?? '');
                    $userEmail = (string)($u['email'] ?? '');
                }
            } elseif (isset($_SESSION) && is_array($_SESSION)) {
                $userLabel = (string)($_SESSION['admin_email'] ?? $_SESSION['email'] ?? '');
                $userEmail = (string)($_SESSION['admin_email'] ?? $_SESSION['email'] ?? '');
            }
        }

        $nav = [
            'Main' => [
                ['label' => 'Dashboard', 'file' => $dashboardFile],
            ],
            'Tracking' => [
                ['label' => 'Affiliate Programs', 'file' => $programsFile],
                ['label' => 'Links', 'file' => $linksFile],
            ],
            'Reports' => [
                ['label' => 'Reports', 'file' => $reportsFile],
            ],
        ];

        $tools = [];
        if ($healthFile) $tools[] = ['label' => 'Health', 'file' => $healthFile];
        if ($logsFile) $tools[] = ['label' => 'Logs', 'file' => $logsFile];
        if (!empty($tools)) {
            $nav['Tools'] = $tools;
        }

        // Danger zone navigation
        if ($purgeFile) {
            $nav['Danger zone'] = [
                [
                    'label' => 'Purge tracking data',
                    'file' => $purgeFile,
                    'danger' => true,
                    'badge' => 'DANGER',
                ],
            ];
        }

        if ($settingsFile) {
            $nav['Account'] = [
                ['label' => 'Settings', 'file' => $settingsFile],
            ];
        }

        // Cache-busting asset versions
        $cssFs = $root . '/admin/assets/admin.css';
        $jsFs  = $root . '/admin/assets/admin.js';
        $cssVer = @filemtime($cssFs);
        $jsVer  = @filemtime($jsFs);
        if (!$cssVer) $cssVer = time();
        if (!$jsVer) $jsVer = time();

        $assetsCss = rtrim($baseUrl, '/') . '/admin/assets/admin.css?v=' . $cssVer;
        $assetsJs  = rtrim($baseUrl, '/') . '/admin/assets/admin.js?v=' . $jsVer;

        // Avoid double " | app name" if caller already included it
        $pageTitle = $title !== '' ? $title : $appName;
        if ($title !== '' && stripos($title, $appName) === false) {
            $pageTitle = $title . ' | ' . $appName;
        }

        echo '<!doctype html>';
        echo '<html lang="en">';
        echo '<head>';
        echo '  <meta charset="utf-8">';
        echo '  <meta name="viewport" content="width=device-width, initial-scale=1">';

        echo '  <title>' . $esc($pageTitle) . '</title>';

        // Bootstrap 5 (CDN)
        echo '  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">';
        echo '  <link href="' . $esc($assetsCss) . '" rel="stylesheet">';
        echo '</head>';

        echo '<body class="ta-admin">';

        echo '  <div class="ta-shell">';
        echo '    <aside class="ta-sidebar" id="taSidebar">';
        echo '      <div class="ta-brand">';
        echo '        <a class="ta-brand-link" href="' . $esc($adminUrl($dashboardFile)) . '">';
        echo '          <span class="ta-brand-dot"></span>';
        echo '          <span class="ta-brand-text">' . $esc($appName) . '</span>';
        echo '        </a>';
        echo '      </div>';

        echo '      <nav class="ta-nav">';
        foreach ($nav as $groupLabel => $items) {
            if (empty($items)) continue;

            $groupTitleClass = 'ta-nav-group-title';
            if (strtolower((string)$groupLabel) === 'danger zone') {
                $groupTitleClass .= ' text-danger';
            }

            echo '        <div class="ta-nav-group">';
            echo '          <div class="' . $esc($groupTitleClass) . '">' . $esc((string)$groupLabel) . '</div>';

            foreach ($items as $item) {
                $file = (string)($item['file'] ?? '');
                $label = (string)($item['label'] ?? '');
                $danger = (bool)($item['danger'] ?? false);
                $badge = trim((string)($item['badge'] ?? ''));

                if ($file === '' || $label === '') continue;

                $url = $adminUrl($file);
                $active = $isActive($url) ? ' ta-active' : '';

                $extraCls = '';
                if ($danger) {
                    $extraCls = ' text-danger fw-semibold';
                }

                echo '          <a class="ta-nav-link' . $active . $extraCls . '" href="' . $esc($url) . '">';
                echo '            <span class="ta-nav-label">' . $esc($label) . '</span>';
                if ($badge !== '') {
                    $badgeClass = $danger ? 'badge text-bg-danger ms-2' : 'badge text-bg-secondary ms-2';
                    echo '            <span class="' . $esc($badgeClass) . '">' . $esc($badge) . '</span>';
                }
                echo '          </a>';
            }

            echo '        </div>';
        }

        echo '      </nav>';

        echo '      <div class="ta-sidebar-footer">';
        if ($logoutFile) {
            echo '        <a class="ta-nav-link ta-logout" href="' . $esc($adminUrl($logoutFile)) . '">Logout</a>';
        } else {
            echo '        <a class="ta-nav-link ta-logout" href="' . $esc($adminUrl($loginFile)) . '">Login</a>';
        }
        echo '      </div>';

        echo '    </aside>';

        echo '    <div class="ta-main">';
        echo '      <header class="ta-topbar">';
        echo '        <div class="ta-topbar-left">';
        echo '          <button type="button" class="btn btn-sm btn-outline-secondary ta-sidebar-toggle" id="taSidebarToggle" aria-label="Toggle navigation">';
        echo '            <span class="ta-burger"></span>';
        echo '          </button>';
        echo '          <div class="ta-page-title">' . $esc($title) . '</div>';
        echo '        </div>';

        echo '        <div class="ta-topbar-right">';
        if ($userLabel !== '') {
            echo '          <div class="ta-user">';
            echo '            <div class="ta-user-name">' . $esc($userLabel) . '</div>';
            if ($userEmail !== '' && $userEmail !== $userLabel) {
                echo '            <div class="ta-user-email">' . $esc($userEmail) . '</div>';
            }
            echo '          </div>';
        }
        if ($settingsFile) {
            echo '          <a class="btn btn-sm btn-outline-primary" href="' . $esc($adminUrl($settingsFile)) . '">Settings</a>';
        }
        if ($logoutFile) {
            echo '          <a class="btn btn-sm btn-primary" href="' . $esc($adminUrl($logoutFile)) . '">Logout</a>';
        }
        echo '        </div>';
        echo '      </header>';

        echo '      <main class="ta-content">';

        // Auto render flash message after redirects
        self::renderFlash();
    }

    public static function footer(): void
    {
        $baseUrl = function_exists('ta_base_url') ? (string)ta_base_url() : '';
        $root = dirname(__DIR__);

        $jsFs = $root . '/admin/assets/admin.js';
        $jsVer = @filemtime($jsFs);
        if (!$jsVer) $jsVer = time();

        $assetsJs = rtrim($baseUrl, '/') . '/admin/assets/admin.js?v=' . $jsVer;

        echo '      </main>';
        echo '    </div>';
        echo '  </div>';

        echo '  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>';
        echo '  <script src="' . htmlspecialchars($assetsJs, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></script>';

        echo '</body>';
        echo '</html>';
    }
}