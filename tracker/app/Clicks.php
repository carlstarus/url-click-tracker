<?php
declare(strict_types=1);

/*
  Supports your schema:
    - clicks.link_id
    - clicks.clicked_at (UTC)
    - clicks.source_url
    - clicks.position_key
    - clicks.referrer
    - clicks.user_agent
    - clicks.ip_hash
    - clicks.is_bot

  Also supports common alternate column names for portability.
  No raw IP is stored here. Only hashed/anonymized variants are supported.
*/

final class Clicks
{
    private static ?array $columnsCache = null;

    public static function log(PDO $pdo, array $data): int
    {
        $cols = self::columns($pdo);
        if (empty($cols)) {
            return 0;
        }

        $nowUtc = gmdate('Y-m-d H:i:s');

        $linkId = (int)($data['link_id'] ?? 0);
        $slug = (string)($data['slug'] ?? '');
        $pos = (string)($data['position_key'] ?? ($data['position'] ?? ''));
        $pageUrl = (string)($data['source_url'] ?? ($data['page_url'] ?? ''));
        $referrer = (string)($data['referrer'] ?? '');
        $ua = (string)($data['user_agent'] ?? '');
        $ipHash = (string)($data['ip_hash'] ?? '');
        $ipAnon = (string)($data['ip_anon'] ?? '');
        $isBot = (int)($data['is_bot'] ?? 0);

        $fields = [];
        $params = [];

        $set = function (string $col, $val) use (&$fields, &$params, $cols): void {
            if (!isset($cols[$col])) return;
            $fields[] = $col;
            $params[':' . $col] = $val;
        };

        // Required-ish
        $set('link_id', $linkId);

        // Useful identifiers
        $set('slug', $slug);
        $set('link_slug', $slug);

        // Page and position
        $set('position_key', $pos);
        $set('position', $pos);
        $set('pos', $pos);
        $set('link_position', $pos);
        $set('pos_key', $pos);

        $set('source_url', $pageUrl);
        $set('page_url', $pageUrl);
        $set('page', $pageUrl);
        $set('source_page', $pageUrl);
        $set('landing_url', $pageUrl);
        $set('url', $pageUrl);

        // Referrer and UA
        $set('referrer', $referrer);
        $set('referer', $referrer);
        $set('ref_url', $referrer);

        $set('user_agent', $ua);
        $set('ua', $ua);

        // IP privacy fields
        $set('ip_hash', $ipHash);
        $set('ip_address_hash', $ipHash);

        $set('ip_anon', $ipAnon);
        $set('ip_anonymized', $ipAnon);

        // Bot flag
        $set('is_bot', $isBot);

        // Timestamps (support multiple names)
        $set('created_at', $nowUtc);
        $set('clicked_at', $nowUtc);
        $set('clicked_at_utc', $nowUtc);
        $set('occurred_at', $nowUtc);

        if (empty($fields)) {
            return 0;
        }

        $sql = "INSERT INTO clicks (" . implode(',', $fields) . ")
                VALUES (" . implode(',', array_keys($params)) . ")";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return (int)$pdo->lastInsertId();
    }

    public static function clientIp(): string
    {
        $trustProxy = (bool)ta_config('app.trust_proxy', false);

        if ($trustProxy) {
            $cf = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
            if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
                return $cf;
            }

            $xff = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
            if ($xff !== '') {
                $parts = array_map('trim', explode(',', $xff));
                foreach ($parts as $p) {
                    if ($p !== '' && filter_var($p, FILTER_VALIDATE_IP)) {
                        return $p;
                    }
                }
            }
        }

        $ra = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($ra !== '' && filter_var($ra, FILTER_VALIDATE_IP)) {
            return $ra;
        }

        return '';
    }

    public static function hashIp(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') return '';

        $secret = (string)ta_config('app.secret_key', '');

        return hash_hmac('sha256', $ip, $secret);
    }

    public static function anonymizeIp(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') return '';

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            if (count($parts) === 4) {
                return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.0';
            }
            return $ip;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            // Keep first 4 hextets, zero the rest
            $normalized = strtolower($ip);
            $chunks = explode(':', $normalized);

            // Expand shorthand :: to full 8 hextets
            if (strpos($normalized, '::') !== false) {
                $parts = explode('::', $normalized);
                $left = ($parts[0] !== '') ? explode(':', $parts[0]) : [];
                $right = (isset($parts[1]) && $parts[1] !== '') ? explode(':', $parts[1]) : [];
                $missing = 8 - (count($left) + count($right));
                if ($missing < 0) $missing = 0;
                $chunks = array_merge($left, array_fill(0, $missing, '0'), $right);
            }

            $chunks = array_pad($chunks, 8, '0');

            for ($i = 4; $i < 8; $i++) {
                $chunks[$i] = '0';
            }

            return implode(':', $chunks);
        }

        return '';
    }

    private static function columns(PDO $pdo): array
    {
        if (self::$columnsCache !== null) {
            return self::$columnsCache;
        }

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

        self::$columnsCache = $cols;
        return $cols;
    }
}