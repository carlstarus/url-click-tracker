<?php
declare(strict_types=1);

/*
  - Adds include_bots support everywhere
  - Fixes link_clicks_raw to match Reports::linkRawClicksStatement() (sql + params + headers)
  - Adds device/browser/OS breakdown exports for link + page:
      link_devices, link_browsers, link_os
      page_devices, page_browsers, page_os
*/

require __DIR__ . '/../app/bootstrap.php';
require_once TA_APP_PATH . '/Auth.php';
require_once TA_APP_PATH . '/Reports.php';

Auth::requireLogin();

$pdo = ta_pdo();

function ta_is_date(string $s): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return false;
    $t = strtotime($s . ' 00:00:00');
    return $t !== false;
}

function ta_csv_safe($v): string
{
    $s = (string)$v;

    // Prevent Excel formula injection
    $trim = ltrim($s);
    if ($trim !== '' && preg_match('/^[=\+\-@]/', $trim)) {
        $s = "'" . $s;
    }

    // Normalize newlines
    $s = str_replace(["\r\n", "\r"], "\n", $s);

    return $s;
}

$type = (string)($_GET['t'] ?? '');
$type = trim($type);

$todayUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$defaultEnd = $todayUtc->format('Y-m-d');
$defaultStart = $todayUtc->modify('-30 days')->format('Y-m-d');

$startDate = (string)($_GET['start'] ?? $defaultStart);
$endDate = (string)($_GET['end'] ?? $defaultEnd);

$q = trim((string)($_GET['q'] ?? ''));
$onlyActive = (string)($_GET['only_active'] ?? '0');
$onlyActive = ($onlyActive === '1') ? '1' : '0';

$includeBots = (string)($_GET['include_bots'] ?? '0');
$includeBots = ($includeBots === '1' || strtolower($includeBots) === 'true') ? '1' : '0';

$limit = (int)($_GET['limit'] ?? 200);
if ($limit < 10) $limit = 10;
if ($limit > 5000) $limit = 5000;

if (!ta_is_date($startDate)) $startDate = $defaultStart;
if (!ta_is_date($endDate)) $endDate = $defaultEnd;

$startUtc = $startDate . ' 00:00:00';
$endPlusUtc = (new DateTimeImmutable($endDate . ' 00:00:00', new DateTimeZone('UTC')))
    ->modify('+1 day')
    ->format('Y-m-d H:i:s');

$pageUrl = (string)($_GET['page'] ?? '');
$pageUrl = trim($pageUrl);
if ($pageUrl !== '' && strlen($pageUrl) > 3000) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Page value too long';
    exit;
}

$linkId = (int)($_GET['id'] ?? 0);

$rows = [];
$error = '';
$headers = [];
$stmt = null;
$filename = "export_{$startDate}_to_{$endDate}.csv";

/*
  Export types:
    top_pages
    top_page_positions
    top_links

    page_positions
    page_links
    page_devices
    page_browsers
    page_os

    link_pages
    link_positions
    link_clicks_raw
    link_devices
    link_browsers
    link_os
*/

// Decide export
if ($type === 'top_pages') {
    $res = Reports::topPages($pdo, [
        'start_utc' => $startUtc,
        'end_utc' => $endPlusUtc,
        'q' => $q,
        'limit' => $limit,
        'include_bots' => $includeBots,
    ]);
    $rows = $res['rows'] ?? [];
    $error = (string)($res['error'] ?? '');
    $headers = ['page_url', 'clicks'];
    $filename = "top-pages_{$startDate}_to_{$endDate}.csv";

} elseif ($type === 'top_page_positions') {
    $res = Reports::topPagePositions($pdo, [
        'start_utc' => $startUtc,
        'end_utc' => $endPlusUtc,
        'q' => $q,
        'limit' => $limit,
        'include_bots' => $includeBots,
    ]);
    $rows = $res['rows'] ?? [];
    $error = (string)($res['error'] ?? '');
    $headers = ['page_url', 'position', 'clicks'];
    $filename = "top-page-positions_{$startDate}_to_{$endDate}.csv";

} elseif ($type === 'top_links') {
    $res = Reports::topLinks($pdo, [
        'start_utc' => $startUtc,
        'end_utc' => $endPlusUtc,
        'q' => $q,
        'only_active' => $onlyActive,
        'limit' => $limit,
        'include_bots' => $includeBots,
    ]);
    $rows = $res['rows'] ?? [];
    $error = (string)($res['error'] ?? '');
    $headers = ['id', 'name', 'slug', 'program_company', 'active', 'clicks'];
    $filename = "top-links_{$startDate}_to_{$endDate}.csv";

} elseif ($type === 'page_positions') {
    if ($pageUrl === '') {
        $error = 'Missing page';
    } else {
        $res = Reports::pageTopPositions($pdo, [
            'start_utc' => $startUtc,
            'end_utc' => $endPlusUtc,
            'page_url' => $pageUrl,
            'limit' => $limit,
            'include_bots' => $includeBots,
        ]);
        $rows = $res['rows'] ?? [];
        $error = (string)($res['error'] ?? '');
        $headers = ['position', 'clicks'];
    }
    $filename = "page-positions_{$startDate}_to_{$endDate}.csv";

} elseif ($type === 'page_links') {
    if ($pageUrl === '') {
        $error = 'Missing page';
    } else {
        $res = Reports::pageTopLinks($pdo, [
            'start_utc' => $startUtc,
            'end_utc' => $endPlusUtc,
            'page_url' => $pageUrl,
            'limit' => $limit,
            'include_bots' => $includeBots,
        ]);
        $rows = $res['rows'] ?? [];
        $error = (string)($res['error'] ?? '');
        $headers = ['id', 'name', 'slug', 'program_company', 'active', 'clicks'];
    }
    $filename = "page-links_{$startDate}_to_{$endDate}.csv";

} elseif ($type === 'page_devices' || $type === 'page_browsers' || $type === 'page_os') {
    if ($pageUrl === '') {
        $error = 'Missing page';
    } else {
        $res = Reports::pageDeviceBreakdown($pdo, [
            'start_utc' => $startUtc,
            'end_utc' => $endPlusUtc,
            'page_url' => $pageUrl,
            'include_bots' => $includeBots,
        ]);

        if (!($res['enabled'] ?? false)) {
            $reason = (string)($res['reason'] ?? 'Device tracking not enabled.');
            $error = $reason !== '' ? $reason : 'Device tracking not enabled.';
        } else {
            if ($type === 'page_devices') {
                $rows = $res['devices'] ?? [];
                $headers = ['value', 'clicks'];
                $filename = "page-devices_{$startDate}_to_{$endDate}.csv";
            } elseif ($type === 'page_browsers') {
                $rows = $res['browsers'] ?? [];
                $headers = ['value', 'clicks'];
                $filename = "page-browsers_{$startDate}_to_{$endDate}.csv";
            } else { // page_os
                $rows = $res['os'] ?? [];
                $headers = ['value', 'clicks'];
                $filename = "page-os_{$startDate}_to_{$endDate}.csv";
            }
        }
    }

} elseif ($type === 'link_pages') {
    if ($linkId <= 0) {
        $error = 'Missing id';
    } else {
        $res = Reports::linkTopPages($pdo, [
            'start_utc' => $startUtc,
            'end_utc' => $endPlusUtc,
            'link_id' => $linkId,
            'limit' => $limit,
            'include_bots' => $includeBots,
        ]);
        $rows = $res['rows'] ?? [];
        $error = (string)($res['error'] ?? '');
        $headers = ['page_url', 'clicks'];
    }
    $filename = "link-pages_link{$linkId}_{$startDate}_to_{$endDate}.csv";

} elseif ($type === 'link_positions') {
    if ($linkId <= 0) {
        $error = 'Missing id';
    } else {
        $res = Reports::linkTopPositions($pdo, [
            'start_utc' => $startUtc,
            'end_utc' => $endPlusUtc,
            'link_id' => $linkId,
            'limit' => $limit,
            'include_bots' => $includeBots,
        ]);
        $rows = $res['rows'] ?? [];
        $error = (string)($res['error'] ?? '');
        $headers = ['position', 'clicks'];
    }
    $filename = "link-positions_link{$linkId}_{$startDate}_to_{$endDate}.csv";

} elseif ($type === 'link_devices' || $type === 'link_browsers' || $type === 'link_os') {
    if ($linkId <= 0) {
        $error = 'Missing id';
    } else {
        $res = Reports::linkDeviceBreakdown($pdo, [
            'start_utc' => $startUtc,
            'end_utc' => $endPlusUtc,
            'link_id' => $linkId,
            'include_bots' => $includeBots,
        ]);

        if (!($res['enabled'] ?? false)) {
            $reason = (string)($res['reason'] ?? 'Device tracking not enabled.');
            $error = $reason !== '' ? $reason : 'Device tracking not enabled.';
        } else {
            if ($type === 'link_devices') {
                $rows = $res['devices'] ?? [];
                $headers = ['value', 'clicks'];
                $filename = "link-devices_link{$linkId}_{$startDate}_to_{$endDate}.csv";
            } elseif ($type === 'link_browsers') {
                $rows = $res['browsers'] ?? [];
                $headers = ['value', 'clicks'];
                $filename = "link-browsers_link{$linkId}_{$startDate}_to_{$endDate}.csv";
            } else { // link_os
                $rows = $res['os'] ?? [];
                $headers = ['value', 'clicks'];
                $filename = "link-os_link{$linkId}_{$startDate}_to_{$endDate}.csv";
            }
        }
    }

} elseif ($type === 'link_clicks_raw') {
    if ($linkId <= 0) {
        $error = 'Missing id';
    } else {
        $res = Reports::linkRawClicksStatement($pdo, [
            'start_utc' => $startUtc,
            'end_utc' => $endPlusUtc,
            'link_id' => $linkId,
            'include_bots' => $includeBots,
        ]);

        $sql = (string)($res['sql'] ?? '');
        $params = (array)($res['params'] ?? []);
        $headers = (array)($res['headers'] ?? []);
        $error = (string)($res['error'] ?? '');

        if ($error === '') {
            if ($sql === '' || empty($headers)) {
                $error = 'Raw export not available.';
            } else {
                try {
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                } catch (Throwable $e) {
                    $error = 'Failed to export raw clicks.';
                    $stmt = null;
                }
            }
        }
    }
    $filename = "link-clicks-raw_link{$linkId}_{$startDate}_to_{$endDate}.csv";

} else {
    $error = 'Unknown export type';
    $filename = "export_{$startDate}_to_{$endDate}.csv";
}

if ($error !== '') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo $error;
    exit;
}

$filename = preg_replace('/[^a-zA-Z0-9_\-\.]+/', '-', $filename) ?? $filename;

// CSV headers
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true);
header('Pragma: no-cache', true);

// Excel friendly BOM
echo "\xEF\xBB\xBF";

$fh = fopen('php://output', 'w');
if ($fh === false) {
    exit;
}

// Header row
fputcsv($fh, $headers);

// Raw clicks stream
if ($type === 'link_clicks_raw') {
    if (!$stmt) {
        fclose($fh);
        exit;
    }

    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $out = [];
        foreach ($headers as $h) {
            $out[] = ta_csv_safe($r[$h] ?? '');
        }
        fputcsv($fh, $out);
    }

    fclose($fh);
    exit;
}

// Normal row arrays
foreach ($rows as $r) {
    $out = [];
    foreach ($headers as $h) {
        $out[] = ta_csv_safe($r[$h] ?? '');
    }
    fputcsv($fh, $out);
}

fclose($fh);
exit;