<?php
declare(strict_types=1);

/*
  Purpose:
    - Privacy-safe User Agent parsing
    - Stores normalized device/browser/OS signals on the click row when columns exist
    - Optionally stores the same signals in click_meta (if present)

  Privacy:
    - No raw IP stored (handled elsewhere)
    - UA hash is stored (HMAC-SHA256) for dedupe / analytics without keeping raw UA
    - Raw UA can still be stored on clicks.user_agent if your install has that column
*/

final class DeviceTracking
{
    private static ?array $clickCols = null;
    private static ?bool $metaOk = null;

    public static function capture(PDO $pdo, int $clickId, string $userAgent, bool $isBot): void
    {
        if ($clickId <= 0) {
            return;
        }

        $ua = trim($userAgent);
        if ($ua === '') {
            return;
        }

        $parsed = self::parseUserAgent($ua);

        // Prefer ClickGuard bot decision, but keep parser signal as a fallback.
        $isBotFinal = $isBot || (($parsed['is_bot'] ?? 0) === 1);

        $secret = (string)ta_config('app.secret_key', '');
        $uaHash = hash_hmac('sha256', $ua, $secret);

        // Update clicks table columns if they exist (fast path).
        self::updateClickSignals($pdo, $clickId, $parsed, $uaHash);

        // Optional: store in click_meta for modular reporting or older schemas.
        self::storeMeta($pdo, $clickId, $parsed, $uaHash, $isBotFinal);
    }

    public static function parseUserAgent(string $ua): array
    {
        $ua = trim($ua);
        $l = strtolower($ua);

        $isBot = self::looksLikeBot($l);

        // Device type
        $isTablet = (bool)preg_match('/\b(ipad|tablet|kindle|silk)\b/i', $ua)
            || (strpos($l, 'android') !== false && strpos($l, 'mobile') === false);
        $isMobile = !$isTablet && (bool)preg_match('/\b(mobile|iphone|ipod|android)\b/i', $ua);

        $deviceType = 'desktop';
        if ($isBot) {
            $deviceType = 'bot';
        } elseif ($isTablet) {
            $deviceType = 'tablet';
        } elseif ($isMobile) {
            $deviceType = 'mobile';
        }

        // OS family + major
        $osFamily = 'Other';
        $osMajor = null;

        if (preg_match('/windows nt\s+(\d+)(?:\.(\d+))?/i', $ua, $m)) {
            $osFamily = 'Windows';
            $osMajor = (int)$m[1];
        } elseif (preg_match('/android\s+(\d+)(?:\.(\d+))?/i', $ua, $m)) {
            $osFamily = 'Android';
            $osMajor = (int)$m[1];
        } elseif (preg_match('/\biphone os\s+(\d+)[_\.\d]*/i', $ua, $m)) {
            $osFamily = 'iOS';
            $osMajor = (int)$m[1];
        } elseif (preg_match('/\bcpu (?:iphone )?os\s+(\d+)[_\.\d]*/i', $ua, $m)) {
            $osFamily = 'iOS';
            $osMajor = (int)$m[1];
        } elseif (preg_match('/mac os x\s+(\d+)[_\.\d]*/i', $ua, $m)) {
            $osFamily = 'macOS';
            $osMajor = (int)$m[1];
        } elseif (strpos($l, 'cros') !== false) {
            $osFamily = 'ChromeOS';
            $osMajor = null;
        } elseif (strpos($l, 'linux') !== false) {
            $osFamily = 'Linux';
            $osMajor = null;
        }

        // Browser family + major
        $browserFamily = 'Other';
        $browserMajor = null;

        if (preg_match('/edg\/(\d+)/i', $ua, $m)) {
            $browserFamily = 'Edge';
            $browserMajor = (int)$m[1];
        } elseif (preg_match('/opr\/(\d+)/i', $ua, $m)) {
            $browserFamily = 'Opera';
            $browserMajor = (int)$m[1];
        } elseif (preg_match('/samsungbrowser\/(\d+)/i', $ua, $m)) {
            $browserFamily = 'Samsung Internet';
            $browserMajor = (int)$m[1];
        } elseif (preg_match('/chrome\/(\d+)/i', $ua, $m) && !preg_match('/chromium\/(\d+)/i', $ua)) {
            $browserFamily = 'Chrome';
            $browserMajor = (int)$m[1];
        } elseif (preg_match('/firefox\/(\d+)/i', $ua, $m)) {
            $browserFamily = 'Firefox';
            $browserMajor = (int)$m[1];
        } elseif (preg_match('/version\/(\d+).*safari/i', $ua, $m) && strpos($l, 'chrome/') === false && strpos($l, 'crios/') === false) {
            $browserFamily = 'Safari';
            $browserMajor = (int)$m[1];
        } elseif (preg_match('/crios\/(\d+)/i', $ua, $m)) {
            $browserFamily = 'Chrome';
            $browserMajor = (int)$m[1];
        }

        // WebView signal
        $isWebView = 0;
        if (strpos($l, ' wv') !== false || strpos($l, '; wv)') !== false || strpos($l, 'webview') !== false) {
            $isWebView = 1;
        }
        // Common in-app browsers
        if (strpos($l, 'fbav') !== false || strpos($l, 'instagram') !== false || strpos($l, 'line/') !== false) {
            $isWebView = 1;
        }

        return [
            'is_bot' => $isBot ? 1 : 0,
            'device_type' => $deviceType,
            'os_family' => $osFamily,
            'os_major' => $osMajor,
            'browser_family' => $browserFamily,
            'browser_major' => $browserMajor,
            'is_webview' => $isWebView,
        ];
    }

    private static function looksLikeBot(string $uaLower): bool
    {
        if ($uaLower === '') return false;

        $needles = [
            'bot', 'spider', 'crawl', 'slurp', 'bingpreview', 'facebookexternalhit', 'pinterest',
            'headless', 'lighthouse', 'pagespeed', 'gtmetrix', 'python-requests', 'curl/',
            'wget/', 'httpclient', 'okhttp', 'scrapy', 'feedfetcher', 'googleother'
        ];

        foreach ($needles as $n) {
            if (strpos($uaLower, $n) !== false) {
                return true;
            }
        }
        return false;
    }

    private static function updateClickSignals(PDO $pdo, int $clickId, array $parsed, string $uaHash): void
    {
        $cols = self::clickColumns($pdo);
        if (empty($cols)) {
            return;
        }

        $set = [];
        $params = [':id' => $clickId];

        $add = function (string $col, $val) use (&$set, &$params, $cols): void {
            if (!isset($cols[$col])) return;
            $set[] = "{$col} = :{$col}";
            $params[":{$col}"] = $val;
        };

        $add('device_type', (string)($parsed['device_type'] ?? ''));
        $add('os_family', (string)($parsed['os_family'] ?? ''));
        $add('os_major', $parsed['os_major'] ?? null);
        $add('browser_family', (string)($parsed['browser_family'] ?? ''));
        $add('browser_major', $parsed['browser_major'] ?? null);
        $add('is_webview', (int)($parsed['is_webview'] ?? 0));
        $add('ua_hash', $uaHash);

        if (empty($set)) {
            return;
        }

        // Fail open: never block redirects due to analytics updates.
        try {
            $sql = "UPDATE clicks SET " . implode(', ', $set) . " WHERE id = :id";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        } catch (Throwable $e) {
        }
    }

    private static function storeMeta(PDO $pdo, int $clickId, array $parsed, string $uaHash, bool $isBotFinal): void
    {
        if (!self::metaReady($pdo)) {
            return;
        }

        $rows = [];
        $add = function (string $k, $v) use (&$rows): void {
            $k = trim($k);
            if ($k === '') return;

            $val = is_null($v) ? '' : (string)$v;
            $val = trim($val);
            if ($val === '') return;

            if (strlen($k) > 64) $k = substr($k, 0, 64);
            if (strlen($val) > 255) $val = substr($val, 0, 255);

            $rows[] = ['k' => $k, 'v' => $val];
        };

        $add('device_type', $parsed['device_type'] ?? '');
        $add('os_family', $parsed['os_family'] ?? '');
        $add('os_major', $parsed['os_major'] ?? '');
        $add('browser_family', $parsed['browser_family'] ?? '');
        $add('browser_major', $parsed['browser_major'] ?? '');
        $add('is_webview', (string)((int)($parsed['is_webview'] ?? 0)));
        $add('ua_hash', $uaHash);
        $add('ua_is_bot', $isBotFinal ? '1' : '0');

        if (empty($rows)) {
            return;
        }

        self::upsertMetaRows($pdo, $clickId, $rows);
    }

    private static function clickColumns(PDO $pdo): array
    {
        if (self::$clickCols !== null) {
            return self::$clickCols;
        }

        try {
            $stmt = $pdo->query("SELECT COLUMN_NAME
                                 FROM INFORMATION_SCHEMA.COLUMNS
                                 WHERE TABLE_SCHEMA = DATABASE()
                                   AND TABLE_NAME = 'clicks'");
            $cols = [];
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $c = (string)($r['COLUMN_NAME'] ?? '');
                if ($c !== '') {
                    $cols[$c] = true;
                }
            }
            self::$clickCols = $cols;
        } catch (Throwable $e) {
            self::$clickCols = [];
        }

        return self::$clickCols;
    }

    private static function metaReady(PDO $pdo): bool
    {
        if (self::$metaOk !== null) {
            return self::$metaOk;
        }

        try {
            $stmt = $pdo->prepare("SELECT 1
                                   FROM INFORMATION_SCHEMA.TABLES
                                   WHERE TABLE_SCHEMA = DATABASE()
                                     AND TABLE_NAME = 'click_meta'
                                   LIMIT 1");
            $stmt->execute();
            $ok = (bool)$stmt->fetchColumn();
            self::$metaOk = $ok;
        } catch (Throwable $e) {
            self::$metaOk = false;
        }

        return self::$metaOk;
    }

    private static function upsertMetaRows(PDO $pdo, int $clickId, array $rows): void
    {
        try {
            $sql = "INSERT INTO click_meta (click_id, meta_key, meta_value)
                    VALUES (:click_id, :meta_key, :meta_value)
                    ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)";
            $stmt = $pdo->prepare($sql);

            foreach ($rows as $r) {
                $stmt->execute([
                    ':click_id' => $clickId,
                    ':meta_key' => (string)$r['k'],
                    ':meta_value' => (string)$r['v'],
                ]);
            }
        } catch (Throwable $e) {
            // Fail open
        }
    }
}