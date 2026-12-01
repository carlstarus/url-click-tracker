<?php
declare(strict_types=1);

// Basic dedupe + rate limiting + bot detection.
// Stores only ip_hash (HMAC), never raw IP.

final class ClickGuard
{
    public static function clientIp(array $server): string
    {
        // Safe default: do not trust X-Forwarded-For unless you add an explicit setting later.
        $ip = (string)($server['REMOTE_ADDR'] ?? '');
        return trim($ip);
    }

    public static function ipHash(string $ip): ?string
    {
        $ip = trim($ip);
        if ($ip === '') return null;

        // Keyed hash so stored values cannot be reversed without your secret.
        $key = '';
        if (function_exists('ta_config')) {
            $key = (string)ta_config('privacy.ip_hash_key', '');
            if ($key === '') $key = (string)ta_config('app.secret_key', '');
        }

        if ($key === '') {
            throw new RuntimeException('app.secret_key is missing from config.php.');
        }

        return hash_hmac('sha256', $ip, $key);
    }

    public static function isProbablyBot(?string $ua): bool
    {
        $ua = trim((string)$ua);
        if ($ua === '') return true;

        $s = strtolower($ua);

        $needles = [
            'bot', 'crawl', 'spider', 'slurp',
            'curl', 'wget', 'python-requests', 'httpclient',
            'go-http-client', 'okhttp',
            'libwww-perl', 'java/',
            'headless', 'phantomjs',
            'selenium', 'webdriver',
        ];

        foreach ($needles as $n) {
            if (strpos($s, $n) !== false) return true;
        }

        return false;
    }

    public static function settings(): array
    {
        // Defaults. You can override via config.php later.
        $dedupeSeconds = 10;      // skip logging same click within 10 seconds
        $ipWindowSeconds = 60;    // rate window
        $ipMaxClicks = 30;        // max logged clicks per IP hash per window
        $ipMaxPerLink = 12;       // max logged clicks per IP hash per link per window
        $logBots = false;         // default: skip bot logging

        if (function_exists('ta_config')) {
            $dedupeSeconds = (int)ta_config('clickguard.dedupe_seconds', $dedupeSeconds);
            $ipWindowSeconds = (int)ta_config('clickguard.ip_window_seconds', $ipWindowSeconds);
            $ipMaxClicks = (int)ta_config('clickguard.ip_max_clicks', $ipMaxClicks);
            $ipMaxPerLink = (int)ta_config('clickguard.ip_max_clicks_per_link', $ipMaxPerLink);
            $logBots = (bool)ta_config('clickguard.log_bots', $logBots);
        }

        if ($dedupeSeconds < 0) $dedupeSeconds = 0;
        if ($ipWindowSeconds < 10) $ipWindowSeconds = 10;
        if ($ipMaxClicks < 1) $ipMaxClicks = 1;
        if ($ipMaxPerLink < 1) $ipMaxPerLink = 1;

        return [
            'dedupe_seconds' => $dedupeSeconds,
            'ip_window_seconds' => $ipWindowSeconds,
            'ip_max_clicks' => $ipMaxClicks,
            'ip_max_per_link' => $ipMaxPerLink,
            'log_bots' => $logBots,
        ];
    }

    public static function shouldLog(PDO $pdo, int $linkId, ?string $ipHash, ?string $sourceUrl, ?string $positionKey, ?string $ua): array
    {
        $cfg = self::settings();

        $ua = (string)$ua;
        $isBot = self::isProbablyBot($ua);

        if ($isBot && !$cfg['log_bots']) {
            return ['log' => false, 'is_bot' => 1, 'reason' => 'bot'];
        }

        // If ipHash missing, allow logging, but cannot rate-limit reliably.
        if ($ipHash === null || $ipHash === '') {
            return ['log' => true, 'is_bot' => $isBot ? 1 : 0, 'reason' => 'ok_no_iphash'];
        }

        $now = time();
        $dedupeCutoff = gmdate('Y-m-d H:i:s', $now - (int)$cfg['dedupe_seconds']);
        $rateCutoff = gmdate('Y-m-d H:i:s', $now - (int)$cfg['ip_window_seconds']);

        // DEDUPE: same link + same ip_hash + same source_url + same position_key inside dedupe window
        if ((int)$cfg['dedupe_seconds'] > 0) {
            $sql = "
                SELECT id
                FROM clicks
                WHERE link_id = :link_id
                  AND ip_hash = :ip_hash
                  AND (source_url <=> :source_url)
                  AND (position_key <=> :position_key)
                  AND clicked_at >= :cutoff
                ORDER BY clicked_at DESC
                LIMIT 1
            ";
            $st = $pdo->prepare($sql);
            $st->execute([
                ':link_id' => $linkId,
                ':ip_hash' => $ipHash,
                ':source_url' => $sourceUrl,
                ':position_key' => $positionKey,
                ':cutoff' => $dedupeCutoff,
            ]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return ['log' => false, 'is_bot' => $isBot ? 1 : 0, 'reason' => 'dedupe'];
            }
        }

        // RATE LIMIT: total per IP hash in window
        $sqlTotal = "
            SELECT COUNT(*) AS c
            FROM clicks
            WHERE ip_hash = :ip_hash
              AND clicked_at >= :cutoff
        ";
        $stT = $pdo->prepare($sqlTotal);
        $stT->execute([
            ':ip_hash' => $ipHash,
            ':cutoff' => $rateCutoff,
        ]);
        $total = (int)($stT->fetch(PDO::FETCH_ASSOC)['c'] ?? 0);
        if ($total >= (int)$cfg['ip_max_clicks']) {
            return ['log' => false, 'is_bot' => $isBot ? 1 : 0, 'reason' => 'rate_ip'];
        }

        // RATE LIMIT: per link per IP hash in window
        $sqlLink = "
            SELECT COUNT(*) AS c
            FROM clicks
            WHERE ip_hash = :ip_hash
              AND link_id = :link_id
              AND clicked_at >= :cutoff
        ";
        $stL = $pdo->prepare($sqlLink);
        $stL->execute([
            ':ip_hash' => $ipHash,
            ':link_id' => $linkId,
            ':cutoff' => $rateCutoff,
        ]);
        $perLink = (int)($stL->fetch(PDO::FETCH_ASSOC)['c'] ?? 0);
        if ($perLink >= (int)$cfg['ip_max_per_link']) {
            return ['log' => false, 'is_bot' => $isBot ? 1 : 0, 'reason' => 'rate_link'];
        }

        return ['log' => true, 'is_bot' => $isBot ? 1 : 0, 'reason' => 'ok'];
    }
}