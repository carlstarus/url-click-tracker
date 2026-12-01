<?php
declare(strict_types=1);

// Logs click then redirects. Adds dedupe + rate cap + bot filtering (no raw IP stored).

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/ClickGuard.php';
require_once TA_APP_PATH . '/Clicks.php';
require_once TA_APP_PATH . '/DeviceTracking.php';

// Get PDO (defensive)
$pdo = $pdo ?? null;
if (!$pdo && function_exists('ta_pdo')) {
    $pdo = ta_pdo();
}
if (!$pdo instanceof PDO) {
    http_response_code(500);
    echo 'Database not available.';
    exit;
}

function ta_go_clean_string(?string $s, int $maxLen): ?string
{
    $s = trim((string)$s);
    if ($s === '') return null;

    // Remove control characters
    $s = preg_replace('/[^\P{C}\n\r\t]+/u', '', $s);
    if ($s === null) $s = '';

    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($s, 'UTF-8') > $maxLen) {
            $s = mb_substr($s, 0, $maxLen, 'UTF-8');
        }
    } else {
        if (strlen($s) > $maxLen) {
            $s = substr($s, 0, $maxLen);
        }
    }

    return $s === '' ? null : $s;
}

function ta_go_slug_from_request(): ?string
{
    $slug = '';

    // PATH_INFO sometimes contains the slug if rewrite is used
    if (!empty($_SERVER['PATH_INFO'])) {
        $slug = (string)$_SERVER['PATH_INFO'];
    } else {
        $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $path = is_string($path) ? $path : '';

        $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');

        // If request is {base}/go/{slug}
        if ($dir !== '' && strpos($path, $dir . '/') === 0) {
            $slug = substr($path, strlen($dir) + 1);
        } else {
            // If request is {base}/go/index.php/{slug}
            if ($script !== '' && strpos($path, $script . '/') === 0) {
                $slug = substr($path, strlen($script) + 1);
            }
        }
    }

    $slug = trim($slug, " \t\n\r\0\x0B/");

    // /go/index.php?s=slug carries the slug in the query string, not the path
    if ($slug === 'index.php') {
        $slug = '';
    }

    // Query fallback: ?slug= or ?s=
    if ($slug === '') {
        $slug = (string)($_GET['slug'] ?? $_GET['s'] ?? '');
        $slug = trim($slug);
    }

    if ($slug === '') return null;

    // Strict slug characters
    if (!preg_match('/^[a-zA-Z0-9_-]{1,120}$/', $slug)) {
        return null;
    }

    return $slug;
}

$slug = ta_go_slug_from_request();
if ($slug === null) {
    http_response_code(404);
    echo 'Not found.';
    exit;
}

// Load link
$stmt = $pdo->prepare("
    SELECT id, destination_url, active
    FROM links
    WHERE slug = :slug
    LIMIT 1
");
$stmt->execute([':slug' => $slug]);
$link = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$link) {
    http_response_code(404);
    echo 'Not found.';
    exit;
}

$linkId = (int)$link['id'];
$dest = (string)($link['destination_url'] ?? '');
$active = (int)($link['active'] ?? 0);

if ($active !== 1 || $dest === '') {
    http_response_code(404);
    echo 'Not found.';
    exit;
}

// Inputs
$sourceUrl = ta_go_clean_string((string)($_GET['src'] ?? ''), 900);
$positionKey = ta_go_clean_string((string)($_GET['pos'] ?? $_GET['position'] ?? $_GET['v'] ?? $_GET['cta'] ?? $_GET['sec'] ?? ''), 190);
$referrer = ta_go_clean_string((string)($_SERVER['HTTP_REFERER'] ?? ''), 900);
$userAgent = ta_go_clean_string((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 512);

// If src missing, use referrer
if ($sourceUrl === null && $referrer !== null) {
    $sourceUrl = $referrer;
}

// If src is not a full URL, drop it (avoid storing junk)
if ($sourceUrl !== null && !preg_match('#^https?://#i', $sourceUrl)) {
    $sourceUrl = null;
}

$ip = ClickGuard::clientIp($_SERVER);
$ipHash = ClickGuard::ipHash($ip);

// Decide whether to log
$decision = ClickGuard::shouldLog($pdo, $linkId, $ipHash, $sourceUrl, $positionKey, $userAgent);
$shouldLog = (bool)($decision['log'] ?? false);
$isBot = (int)($decision['is_bot'] ?? 0);

if ($shouldLog) {
    try {
        $clickId = Clicks::log($pdo, [
            'link_id' => $linkId,
            'slug' => $slug,
            'source_url' => (string)($sourceUrl ?? ''),
            'position_key' => (string)($positionKey ?? ''),
            'referrer' => (string)($referrer ?? ''),
            'ip_hash' => (string)$ipHash,
            'user_agent' => (string)($userAgent ?? ''),
            'is_bot' => $isBot,
        ]);

        if ($clickId > 0 && $userAgent !== null && $userAgent !== '') {
            DeviceTracking::capture($pdo, $clickId, $userAgent, (bool)$isBot);
        }
    } catch (Throwable $e) {
        // Fail open: never block redirects due to logging issues.
    }
}

// Redirect headers
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer-when-downgrade');

header('Location: ' . $dest, true, 302);
exit;