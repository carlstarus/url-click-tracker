<?php
declare(strict_types=1);

/*
  Your schema:
    clicks.source_url (page URL)
    clicks.position_key (position)
    clicks.clicked_at (timestamp)
    clicks.ip_hash (raw export)
    clicks.is_bot (0 or 1)

  click_meta schema (key/value):
    click_meta.meta_key values you showed:
      device_type
      os_family, os_major
      browser_family, browser_major
      is_webview
      ua_hash
      ua_is_bot

  Notes:
  - Default excludes bots if clicks.is_bot exists, unless include_bots=1
  - Browser/OS breakdowns now read browser_family/os_family (and fallback to legacy browser/os keys if present)
*/

final class Reports
{
    private static ?array $clickColsCache = null;
    private static ?array $clickMetaColsCache = null;
    private static ?bool $clickMetaOkCache = null;

    public static function capabilities(PDO $pdo): array
    {
        $cols = self::clickColumns($pdo);

        // Your schema uses clicked_at (but keep candidates for compatibility)
        $ts = self::bestColumn($cols, ['created_at', 'clicked_at', 'clicked_at_utc', 'occurred_at']);

        // Your schema uses source_url
        $page = self::bestColumn($cols, ['page_url', 'page', 'source_page', 'source_url', 'landing_url', 'url']);

        // Your schema uses position_key
        $pos = self::bestColumn($cols, ['position', 'pos', 'link_position', 'position_key', 'pos_key']);

        // Primary key column for joining click_meta (recommended: clicks.id)
        $pk = self::bestColumn($cols, ['id', 'click_id']);

        $hasLinkId = isset($cols['link_id']);
        $hasIsBot = isset($cols['is_bot']);

        $meta = self::clickMetaCapabilities($pdo);
        $hasClickMeta = ($pk !== null) && (bool)($meta['ok'] ?? false);

        return [
            'timestamp_col' => $ts,
            'page_col' => $page,
            'pos_col' => $pos,
            'click_pk_col' => $pk,
            'has_link_id' => $hasLinkId,
            'has_is_bot' => $hasIsBot,
            'has_click_meta' => $hasClickMeta,
            'click_meta' => $meta,
        ];
    }

    private static function includeBotsFromOpts(array $opts): bool
    {
        $v = (string)($opts['include_bots'] ?? '0');
        return $v === '1' || strtolower($v) === 'true';
    }

    private static function botWhere(array $cap, bool $includeBots): string
    {
        if ($includeBots) return '1=1';
        if (!($cap['has_is_bot'] ?? false)) return '1=1';
        return 'COALESCE(c.is_bot,0) = 0';
    }

    public static function summary(PDO $pdo, string $startUtc, string $endUtc, bool $includeBots = false): array
    {
        $cap = self::capabilities($pdo);
        if (!$cap['timestamp_col']) {
            return ['total_clicks' => 0, 'unique_pages' => 0];
        }

        $tsExpr = self::tsExpr($cap['timestamp_col']);
        $pageExpr = $cap['page_col'] ? self::colExpr($cap['page_col']) : "''";
        $botSql = self::botWhere($cap, $includeBots);

        $stmt = $pdo->prepare("SELECT COUNT(*) AS c
                               FROM clicks c
                               WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                                 AND {$botSql}");
        $stmt->execute([':start' => $startUtc, ':end' => $endUtc]);
        $total = (int)($stmt->fetch()['c'] ?? 0);

        $stmt = $pdo->prepare("SELECT COUNT(DISTINCT {$pageExpr}) AS c
                               FROM clicks c
                               WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                                 AND {$botSql}
                                 AND TRIM({$pageExpr}) <> ''");
        $stmt->execute([':start' => $startUtc, ':end' => $endUtc]);
        $uniquePages = (int)($stmt->fetch()['c'] ?? 0);

        return [
            'total_clicks' => $total,
            'unique_pages' => $uniquePages,
        ];
    }

    public static function topPages(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        if (!$cap['timestamp_col'] || !$cap['page_col']) {
            return ['rows' => [], 'error' => 'Clicks table does not have required columns for page reporting.'];
        }

        $start = (string)($opts['start_utc'] ?? '');
        $end = (string)($opts['end_utc'] ?? '');
        $q = trim((string)($opts['q'] ?? ''));
        $limit = self::safeLimit((int)($opts['limit'] ?? 50));
        $includeBots = self::includeBotsFromOpts($opts);

        $tsExpr = self::tsExpr($cap['timestamp_col']);
        $pageExpr = self::colExpr($cap['page_col']);
        $botSql = self::botWhere($cap, $includeBots);

        $where = [];
        $params = [':start' => $start, ':end' => $end];

        $where[] = "{$tsExpr} >= :start AND {$tsExpr} < :end";
        $where[] = $botSql;
        $where[] = "TRIM({$pageExpr}) <> ''";

        if ($q !== '') {
            $where[] = "{$pageExpr} LIKE :q";
            $params[':q'] = '%' . $q . '%';
        }

        $sql = "SELECT {$pageExpr} AS page_url, COUNT(*) AS clicks
                FROM clicks c
                WHERE " . implode(' AND ', $where) . "
                GROUP BY page_url
                ORDER BY clicks DESC
                LIMIT {$limit}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return ['rows' => $stmt->fetchAll(), 'error' => ''];
    }

    public static function topPagePositions(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        if (!$cap['timestamp_col'] || !$cap['page_col']) {
            return ['rows' => [], 'error' => 'Clicks table does not have required columns for page reporting.'];
        }

        $start = (string)($opts['start_utc'] ?? '');
        $end = (string)($opts['end_utc'] ?? '');
        $q = trim((string)($opts['q'] ?? ''));
        $limit = self::safeLimit((int)($opts['limit'] ?? 100));
        $includeBots = self::includeBotsFromOpts($opts);

        $tsExpr = self::tsExpr($cap['timestamp_col']);
        $botSql = self::botWhere($cap, $includeBots);

        $pageExprRaw = self::colExpr($cap['page_col']);
        $pageExpr = "IFNULL(NULLIF(TRIM({$pageExprRaw}), ''), '(unknown page)')";

        $posExpr = "'(unknown)'";
        if ($cap['pos_col']) {
            $posExprRaw = self::colExpr($cap['pos_col']);
            $posExpr = "IFNULL(NULLIF(TRIM({$posExprRaw}), ''), '(unknown)')";
        }

        $where = [];
        $params = [':start' => $start, ':end' => $end];

        $where[] = "{$tsExpr} >= :start AND {$tsExpr} < :end";
        $where[] = $botSql;
        $where[] = "TRIM({$pageExprRaw}) <> ''";

        if ($q !== '') {
            $where[] = "{$pageExprRaw} LIKE :q";
            $params[':q'] = '%' . $q . '%';
        }

        $sql = "SELECT {$pageExpr} AS page_url, {$posExpr} AS position, COUNT(*) AS clicks
                FROM clicks c
                WHERE " . implode(' AND ', $where) . "
                GROUP BY page_url, position
                ORDER BY clicks DESC
                LIMIT {$limit}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return ['rows' => $stmt->fetchAll(), 'error' => ''];
    }

    public static function topLinks(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        if (!$cap['timestamp_col'] || !$cap['has_link_id']) {
            return ['rows' => [], 'error' => 'Clicks table does not have link_id and timestamp columns required for link reporting.'];
        }

        $start = (string)($opts['start_utc'] ?? '');
        $end = (string)($opts['end_utc'] ?? '');
        $q = trim((string)($opts['q'] ?? ''));
        $onlyActive = (string)($opts['only_active'] ?? '') === '1';
        $limit = self::safeLimit((int)($opts['limit'] ?? 50));
        $includeBots = self::includeBotsFromOpts($opts);

        $tsExpr = self::tsExpr($cap['timestamp_col']);
        $botSql = self::botWhere($cap, $includeBots);

        $where = [];
        $params = [':start' => $start, ':end' => $end];

        $where[] = "{$tsExpr} >= :start AND {$tsExpr} < :end";
        $where[] = $botSql;

        if ($onlyActive) {
            $where[] = "l.active = 1";
        }

        if ($q !== '') {
            $where[] = "(l.name LIKE :q1 OR l.slug LIKE :q2 OR ap.company LIKE :q3)";
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
        }

        $sql = "SELECT
                    l.id,
                    l.name,
                    l.slug,
                    l.active,
                    ap.company AS program_company,
                    COUNT(*) AS clicks
                FROM clicks c
                INNER JOIN links l ON l.id = c.link_id
                LEFT JOIN affiliate_programs ap ON ap.id = l.affiliate_program_id
                WHERE " . implode(' AND ', $where) . "
                GROUP BY l.id, l.name, l.slug, l.active, ap.company
                ORDER BY clicks DESC
                LIMIT {$limit}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return ['rows' => $stmt->fetchAll(), 'error' => ''];
    }

    public static function pageSummary(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        if (!$cap['timestamp_col'] || !$cap['page_col']) {
            return ['total_clicks' => 0, 'unique_positions' => 0, 'unique_links' => 0, 'error' => 'Missing page or timestamp column in clicks.'];
        }

        $start = (string)($opts['start_utc'] ?? '');
        $end = (string)($opts['end_utc'] ?? '');
        $pageUrl = (string)($opts['page_url'] ?? '');
        $includeBots = self::includeBotsFromOpts($opts);

        $tsExpr = self::tsExpr($cap['timestamp_col']);
        $pageExpr = self::colExpr($cap['page_col']);
        $botSql = self::botWhere($cap, $includeBots);

        $params = [':start' => $start, ':end' => $end, ':page' => $pageUrl];

        $stmt = $pdo->prepare("SELECT COUNT(*) AS c
                               FROM clicks c
                               WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                                 AND {$botSql}
                                 AND {$pageExpr} = :page");
        $stmt->execute($params);
        $total = (int)($stmt->fetch()['c'] ?? 0);

        $uniquePositions = 0;
        if ($cap['pos_col']) {
            $posExpr = self::colExpr($cap['pos_col']);
            $stmt = $pdo->prepare("SELECT COUNT(DISTINCT {$posExpr}) AS c
                                   FROM clicks c
                                   WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                                     AND {$botSql}
                                     AND {$pageExpr} = :page
                                     AND TRIM({$posExpr}) <> ''");
            $stmt->execute($params);
            $uniquePositions = (int)($stmt->fetch()['c'] ?? 0);
        }

        $uniqueLinks = 0;
        if ($cap['has_link_id']) {
            $stmt = $pdo->prepare("SELECT COUNT(DISTINCT c.link_id) AS c
                                   FROM clicks c
                                   WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                                     AND {$botSql}
                                     AND {$pageExpr} = :page");
            $stmt->execute($params);
            $uniqueLinks = (int)($stmt->fetch()['c'] ?? 0);
        }

        return [
            'total_clicks' => $total,
            'unique_positions' => $uniquePositions,
            'unique_links' => $uniqueLinks,
            'error' => '',
        ];
    }

    public static function pageTopPositions(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        if (!$cap['timestamp_col'] || !$cap['page_col']) {
            return ['rows' => [], 'error' => 'Missing page or timestamp column in clicks.'];
        }
        if (!$cap['pos_col']) {
            return ['rows' => [], 'error' => 'Clicks table does not have a position column.'];
        }

        $start = (string)($opts['start_utc'] ?? '');
        $end = (string)($opts['end_utc'] ?? '');
        $pageUrl = (string)($opts['page_url'] ?? '');
        $limit = self::safeLimit((int)($opts['limit'] ?? 200));
        $includeBots = self::includeBotsFromOpts($opts);

        $tsExpr = self::tsExpr($cap['timestamp_col']);
        $pageExpr = self::colExpr($cap['page_col']);
        $posExprRaw = self::colExpr($cap['pos_col']);
        $posExpr = "IFNULL(NULLIF(TRIM({$posExprRaw}), ''), '(unknown)')";
        $botSql = self::botWhere($cap, $includeBots);

        $sql = "SELECT {$posExpr} AS position, COUNT(*) AS clicks
                FROM clicks c
                WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                  AND {$botSql}
                  AND {$pageExpr} = :page
                GROUP BY position
                ORDER BY clicks DESC
                LIMIT {$limit}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':start' => $start, ':end' => $end, ':page' => $pageUrl]);

        return ['rows' => $stmt->fetchAll(), 'error' => ''];
    }

    public static function pageTopLinks(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        if (!$cap['timestamp_col'] || !$cap['page_col'] || !$cap['has_link_id']) {
            return ['rows' => [], 'error' => 'Clicks table does not have required columns for page to link drilldown.'];
        }

        $start = (string)($opts['start_utc'] ?? '');
        $end = (string)($opts['end_utc'] ?? '');
        $pageUrl = (string)($opts['page_url'] ?? '');
        $limit = self::safeLimit((int)($opts['limit'] ?? 200));
        $includeBots = self::includeBotsFromOpts($opts);

        $tsExpr = self::tsExpr($cap['timestamp_col']);
        $pageExpr = self::colExpr($cap['page_col']);
        $botSql = self::botWhere($cap, $includeBots);

        $sql = "SELECT
                    l.id,
                    l.name,
                    l.slug,
                    l.active,
                    ap.company AS program_company,
                    COUNT(*) AS clicks
                FROM clicks c
                INNER JOIN links l ON l.id = c.link_id
                LEFT JOIN affiliate_programs ap ON ap.id = l.affiliate_program_id
                WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                  AND {$botSql}
                  AND {$pageExpr} = :page
                GROUP BY l.id, l.name, l.slug, l.active, ap.company
                ORDER BY clicks DESC
                LIMIT {$limit}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':start' => $start, ':end' => $end, ':page' => $pageUrl]);

        return ['rows' => $stmt->fetchAll(), 'error' => ''];
    }

    public static function linkSummary(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        if (!$cap['timestamp_col'] || !$cap['has_link_id']) {
            return ['total_clicks' => 0, 'unique_pages' => 0, 'unique_positions' => 0, 'error' => 'Missing link_id or timestamp column in clicks.'];
        }

        $start = (string)($opts['start_utc'] ?? '');
        $end = (string)($opts['end_utc'] ?? '');
        $linkId = (int)($opts['link_id'] ?? 0);
        $includeBots = self::includeBotsFromOpts($opts);

        $tsExpr = self::tsExpr($cap['timestamp_col']);
        $botSql = self::botWhere($cap, $includeBots);

        $params = [':start' => $start, ':end' => $end, ':id' => $linkId];

        $stmt = $pdo->prepare("SELECT COUNT(*) AS c
                               FROM clicks c
                               WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                                 AND {$botSql}
                                 AND c.link_id = :id");
        $stmt->execute($params);
        $total = (int)($stmt->fetch()['c'] ?? 0);

        $uniquePages = 0;
        if ($cap['page_col']) {
            $pageExpr = self::colExpr($cap['page_col']);
            $stmt = $pdo->prepare("SELECT COUNT(DISTINCT {$pageExpr}) AS c
                                   FROM clicks c
                                   WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                                     AND {$botSql}
                                     AND c.link_id = :id
                                     AND TRIM({$pageExpr}) <> ''");
            $stmt->execute($params);
            $uniquePages = (int)($stmt->fetch()['c'] ?? 0);
        }

        $uniquePositions = 0;
        if ($cap['pos_col']) {
            $posExpr = self::colExpr($cap['pos_col']);
            $stmt = $pdo->prepare("SELECT COUNT(DISTINCT {$posExpr}) AS c
                                   FROM clicks c
                                   WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                                     AND {$botSql}
                                     AND c.link_id = :id
                                     AND TRIM({$posExpr}) <> ''");
            $stmt->execute($params);
            $uniquePositions = (int)($stmt->fetch()['c'] ?? 0);
        }

        return [
            'total_clicks' => $total,
            'unique_pages' => $uniquePages,
            'unique_positions' => $uniquePositions,
            'error' => '',
        ];
    }

    public static function linkTopPages(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        if (!$cap['timestamp_col'] || !$cap['has_link_id'] || !$cap['page_col']) {
            return ['rows' => [], 'error' => 'Clicks table does not have required columns for link to pages drilldown.'];
        }

        $start = (string)($opts['start_utc'] ?? '');
        $end = (string)($opts['end_utc'] ?? '');
        $linkId = (int)($opts['link_id'] ?? 0);
        $limit = self::safeLimit((int)($opts['limit'] ?? 200));
        $includeBots = self::includeBotsFromOpts($opts);

        $tsExpr = self::tsExpr($cap['timestamp_col']);
        $pageExpr = self::colExpr($cap['page_col']);
        $botSql = self::botWhere($cap, $includeBots);

        $sql = "SELECT {$pageExpr} AS page_url, COUNT(*) AS clicks
                FROM clicks c
                WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                  AND {$botSql}
                  AND c.link_id = :id
                  AND TRIM({$pageExpr}) <> ''
                GROUP BY page_url
                ORDER BY clicks DESC
                LIMIT {$limit}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':start' => $start, ':end' => $end, ':id' => $linkId]);

        return ['rows' => $stmt->fetchAll(), 'error' => ''];
    }

    public static function linkTopPositions(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        if (!$cap['timestamp_col'] || !$cap['has_link_id']) {
            return ['rows' => [], 'error' => 'Clicks table does not have required columns for link drilldown.'];
        }
        if (!$cap['pos_col']) {
            return ['rows' => [], 'error' => 'Clicks table does not have a position column.'];
        }

        $start = (string)($opts['start_utc'] ?? '');
        $end = (string)($opts['end_utc'] ?? '');
        $linkId = (int)($opts['link_id'] ?? 0);
        $limit = self::safeLimit((int)($opts['limit'] ?? 200));
        $includeBots = self::includeBotsFromOpts($opts);

        $tsExpr = self::tsExpr($cap['timestamp_col']);
        $posExprRaw = self::colExpr($cap['pos_col']);
        $posExpr = "IFNULL(NULLIF(TRIM({$posExprRaw}), ''), '(unknown)')";
        $botSql = self::botWhere($cap, $includeBots);

        $sql = "SELECT {$posExpr} AS position, COUNT(*) AS clicks
                FROM clicks c
                WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                  AND {$botSql}
                  AND c.link_id = :id
                GROUP BY position
                ORDER BY clicks DESC
                LIMIT {$limit}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':start' => $start, ':end' => $end, ':id' => $linkId]);

        return ['rows' => $stmt->fetchAll(), 'error' => ''];
    }

    /*
      Raw clicks export (streaming friendly)
      Returns:
        [
          'stmt' => PDOStatement|null,
          'headers' => string[],
          'error' => string,
          'sql' => string,
          'params' => array
        ]
    */
    public static function linkRawClicksStatement(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        $includeBots = self::includeBotsFromOpts($opts);
        $botSql = self::botWhere($cap, $includeBots);

        $tsCol = $cap['timestamp_col'] ?? null;
        $tsExpr = $tsCol ? self::tsExpr($tsCol) : 'UTC_TIMESTAMP()';

        $pageCol = $cap['page_col'] ?? null;
        $pageExpr = $pageCol ? self::colExpr($pageCol) : "''";

        $posCol = $cap['pos_col'] ?? null;
        $posExpr = $posCol ? self::colExpr($posCol) : "''";

        $hasLinkId = (bool)($cap['has_link_id'] ?? false);
        if (!$hasLinkId) {
            return [
                'stmt' => null,
                'headers' => [],
                'error' => 'clicks.link_id column not found.',
                'sql' => '',
                'params' => [],
            ];
        }

        $linkId = (int)($opts['link_id'] ?? 0);
        $startUtc = (string)($opts['start_utc'] ?? '');
        $endUtc = (string)($opts['end_utc'] ?? '');

        $headers = [
            'when_utc',
            'source_url',
            'position',
            'referrer',
            'ip_hash',
            'user_agent',
            'is_bot',
            'device_type',
            'os_family',
            'os_major',
            'browser_family',
            'browser_major',
            'is_webview',
            'ua_hash',
            'ua_is_bot',
        ];

        $selectExtra = '';
        $joinExtra = '';

        if (($cap['has_click_meta'] ?? false) && !empty($cap['click_pk_col'])) {
            $meta = (array)($cap['click_meta'] ?? []);
            $clickPk = (string)$cap['click_pk_col'];

            $cmOk = (bool)($meta['ok'] ?? false);
            if ($cmOk) {
                $cmClickIdCol = (string)($meta['click_id_col'] ?? 'click_id');
                $cmKeyCol = (string)($meta['key_col'] ?? 'meta_key');
                $cmValCol = (string)($meta['value_col'] ?? 'meta_value');

                // Support both your current keys and older legacy keys
                $selectExtra = ",
                    IFNULL(cm.device_type,'') AS device_type,
                    IFNULL(NULLIF(cm.os_family,''), IFNULL(cm.os_legacy,'')) AS os_family,
                    IFNULL(NULLIF(cm.os_major,''), IFNULL(cm.os_version_legacy,'')) AS os_major,
                    IFNULL(NULLIF(cm.browser_family,''), IFNULL(cm.browser_legacy,'')) AS browser_family,
                    IFNULL(NULLIF(cm.browser_major,''), IFNULL(cm.browser_version_legacy,'')) AS browser_major,
                    IFNULL(cm.is_webview,'') AS is_webview,
                    IFNULL(cm.ua_hash,'') AS ua_hash,
                    IFNULL(cm.ua_is_bot,'') AS ua_is_bot
                ";

                $joinExtra = "
                    LEFT JOIN (
                        SELECT
                            {$cmClickIdCol} AS click_id,
                            MAX(CASE WHEN {$cmKeyCol}='device_type' THEN {$cmValCol} END) AS device_type,

                            MAX(CASE WHEN {$cmKeyCol}='os_family' THEN {$cmValCol} END) AS os_family,
                            MAX(CASE WHEN {$cmKeyCol}='os' THEN {$cmValCol} END) AS os_legacy,
                            MAX(CASE WHEN {$cmKeyCol}='os_major' THEN {$cmValCol} END) AS os_major,
                            MAX(CASE WHEN {$cmKeyCol}='os_version' THEN {$cmValCol} END) AS os_version_legacy,

                            MAX(CASE WHEN {$cmKeyCol}='browser_family' THEN {$cmValCol} END) AS browser_family,
                            MAX(CASE WHEN {$cmKeyCol}='browser' THEN {$cmValCol} END) AS browser_legacy,
                            MAX(CASE WHEN {$cmKeyCol}='browser_major' THEN {$cmValCol} END) AS browser_major,
                            MAX(CASE WHEN {$cmKeyCol}='browser_version' THEN {$cmValCol} END) AS browser_version_legacy,

                            MAX(CASE WHEN {$cmKeyCol}='is_webview' THEN {$cmValCol} END) AS is_webview,
                            MAX(CASE WHEN {$cmKeyCol}='ua_hash' THEN {$cmValCol} END) AS ua_hash,
                            MAX(CASE WHEN {$cmKeyCol}='ua_is_bot' THEN {$cmValCol} END) AS ua_is_bot
                        FROM click_meta
                        WHERE {$cmKeyCol} IN (
                            'device_type',
                            'os_family','os','os_major','os_version',
                            'browser_family','browser','browser_major','browser_version',
                            'is_webview','ua_hash','ua_is_bot'
                        )
                        GROUP BY {$cmClickIdCol}
                    ) cm ON cm.click_id = c.{$clickPk}
                ";
            }
        }

        $sql = "SELECT
                    {$tsExpr} AS when_utc,
                    {$pageExpr} AS source_url,
                    {$posExpr} AS position,
                    COALESCE(c.referrer,'') AS referrer,
                    COALESCE(c.ip_hash,'') AS ip_hash,
                    COALESCE(c.user_agent,'') AS user_agent,
                    COALESCE(c.is_bot,0) AS is_bot
                    {$selectExtra}
                FROM clicks c
                {$joinExtra}
                WHERE c.link_id = :link_id
                  AND {$tsExpr} >= :start AND {$tsExpr} < :end
                  AND {$botSql}
                ORDER BY {$tsExpr} DESC";

        $params = [
            ':link_id' => $linkId,
            ':start' => $startUtc,
            ':end' => $endUtc,
        ];

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        } catch (Throwable $e) {
            return [
                'stmt' => null,
                'headers' => [],
                'error' => 'Failed to build raw clicks export query.',
                'sql' => $sql,
                'params' => $params,
            ];
        }

        return [
            'stmt' => $stmt,
            'headers' => $headers,
            'error' => '',
            'sql' => $sql,
            'params' => $params,
        ];
    }

    private static function safeLimit(int $limit): int
    {
        if ($limit < 10) return 10;
        if ($limit > 5000) return 5000;
        return $limit;
    }

    public static function linkDeviceBreakdown(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        $includeBots = self::includeBotsFromOpts($opts);
        $botSql = self::botWhere($cap, $includeBots);

        if (!($cap['has_click_meta'] ?? false)) {
            return [
                'enabled' => false,
                'reason' => 'click_meta not available.',
                'devices' => [],
                'os' => [],
                'browsers' => [],
            ];
        }

        if (!($cap['has_link_id'] ?? false) || empty($cap['timestamp_col']) || empty($cap['click_pk_col'])) {
            return [
                'enabled' => false,
                'reason' => 'Required click columns not available.',
                'devices' => [],
                'os' => [],
                'browsers' => [],
            ];
        }

        $meta = (array)($cap['click_meta'] ?? []);
        if (!(bool)($meta['ok'] ?? false)) {
            return [
                'enabled' => false,
                'reason' => 'click_meta schema not compatible.',
                'devices' => [],
                'os' => [],
                'browsers' => [],
            ];
        }

        $clickPk = (string)$cap['click_pk_col'];
        $tsExpr = self::tsExpr((string)$cap['timestamp_col']);

        $cmClickIdCol = (string)($meta['click_id_col'] ?? 'click_id');
        $cmKeyCol = (string)($meta['key_col'] ?? 'meta_key');
        $cmValCol = (string)($meta['value_col'] ?? 'meta_value');

        $linkId = (int)($opts['link_id'] ?? 0);
        $startUtc = (string)($opts['start_utc'] ?? '');
        $endUtc = (string)($opts['end_utc'] ?? '');

        $baseParams = [
            ':start' => $startUtc,
            ':end' => $endUtc,
            ':link_id' => $linkId,
        ];

        $devices = self::metaBreakdown(
            $pdo,
            $clickPk,
            $tsExpr,
            $botSql,
            $cmClickIdCol,
            $cmKeyCol,
            $cmValCol,
            ['device_type'],
            $baseParams,
            "c.link_id = :link_id"
        );

        // Your keys: os_family (fallback: os)
        $os = self::metaBreakdown(
            $pdo,
            $clickPk,
            $tsExpr,
            $botSql,
            $cmClickIdCol,
            $cmKeyCol,
            $cmValCol,
            ['os_family', 'os'],
            $baseParams,
            "c.link_id = :link_id"
        );

        // Your keys: browser_family (fallback: browser)
        $browsers = self::metaBreakdown(
            $pdo,
            $clickPk,
            $tsExpr,
            $botSql,
            $cmClickIdCol,
            $cmKeyCol,
            $cmValCol,
            ['browser_family', 'browser'],
            $baseParams,
            "c.link_id = :link_id"
        );

        return [
            'enabled' => true,
            'reason' => '',
            'devices' => $devices,
            'os' => $os,
            'browsers' => $browsers,
        ];
    }

    public static function pageDeviceBreakdown(PDO $pdo, array $opts): array
    {
        $cap = self::capabilities($pdo);
        $includeBots = self::includeBotsFromOpts($opts);
        $botSql = self::botWhere($cap, $includeBots);

        if (!($cap['has_click_meta'] ?? false)) {
            return [
                'enabled' => false,
                'reason' => 'click_meta not available.',
                'devices' => [],
                'os' => [],
                'browsers' => [],
            ];
        }

        if (empty($cap['timestamp_col']) || empty($cap['page_col']) || empty($cap['click_pk_col'])) {
            return [
                'enabled' => false,
                'reason' => 'Required click columns not available.',
                'devices' => [],
                'os' => [],
                'browsers' => [],
            ];
        }

        $meta = (array)($cap['click_meta'] ?? []);
        if (!(bool)($meta['ok'] ?? false)) {
            return [
                'enabled' => false,
                'reason' => 'click_meta schema not compatible.',
                'devices' => [],
                'os' => [],
                'browsers' => [],
            ];
        }

        $clickPk = (string)$cap['click_pk_col'];
        $tsExpr = self::tsExpr((string)$cap['timestamp_col']);
        $pageExpr = self::colExpr((string)$cap['page_col']);

        $cmClickIdCol = (string)($meta['click_id_col'] ?? 'click_id');
        $cmKeyCol = (string)($meta['key_col'] ?? 'meta_key');
        $cmValCol = (string)($meta['value_col'] ?? 'meta_value');

        $pageUrl = (string)($opts['page_url'] ?? '');
        $startUtc = (string)($opts['start_utc'] ?? '');
        $endUtc = (string)($opts['end_utc'] ?? '');

        $wherePage = "{$pageExpr} = :page_url";

        $baseParams = [
            ':start' => $startUtc,
            ':end' => $endUtc,
            ':page_url' => $pageUrl,
        ];

        $devices = self::metaBreakdown(
            $pdo,
            $clickPk,
            $tsExpr,
            $botSql,
            $cmClickIdCol,
            $cmKeyCol,
            $cmValCol,
            ['device_type'],
            $baseParams,
            $wherePage
        );

        $os = self::metaBreakdown(
            $pdo,
            $clickPk,
            $tsExpr,
            $botSql,
            $cmClickIdCol,
            $cmKeyCol,
            $cmValCol,
            ['os_family', 'os'],
            $baseParams,
            $wherePage
        );

        $browsers = self::metaBreakdown(
            $pdo,
            $clickPk,
            $tsExpr,
            $botSql,
            $cmClickIdCol,
            $cmKeyCol,
            $cmValCol,
            ['browser_family', 'browser'],
            $baseParams,
            $wherePage
        );

        return [
            'enabled' => true,
            'reason' => '',
            'devices' => $devices,
            'os' => $os,
            'browsers' => $browsers,
        ];
    }

    private static function metaBreakdown(
        PDO $pdo,
        string $clickPkCol,
        string $tsExpr,
        string $botSql,
        string $cmClickIdCol,
        string $cmKeyCol,
        string $cmValCol,
        array $wantedKeys,
        array $baseParams,
        string $extraWhere,
        int $limit = 12
    ): array {
        $limit = max(1, min(100, $limit));

        $wantedKeys = array_values(array_filter(array_map('strval', $wantedKeys), static function (string $s): bool {
            return $s !== '';
        }));
        if (empty($wantedKeys)) return [];

        $inParts = [];
        $params = $baseParams;

        foreach ($wantedKeys as $i => $k) {
            $ph = ':mk' . $i;
            $inParts[] = $ph;
            $params[$ph] = $k;
        }

        $inSql = implode(',', $inParts);

        $sql = "SELECT
                    COALESCE(m.{$cmValCol}, '') AS val,
                    COUNT(*) AS clicks
                FROM clicks c
                INNER JOIN click_meta m
                    ON m.{$cmClickIdCol} = c.{$clickPkCol}
                   AND m.{$cmKeyCol} IN ({$inSql})
                WHERE {$tsExpr} >= :start AND {$tsExpr} < :end
                  AND {$botSql}
                  AND {$extraWhere}
                  AND TRIM(COALESCE(m.{$cmValCol},'')) <> ''
                GROUP BY COALESCE(m.{$cmValCol}, '')
                ORDER BY clicks DESC
                LIMIT {$limit}";

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $rows = [];
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $val = (string)($r['val'] ?? '');
                $clicks = (int)($r['clicks'] ?? 0);
                if ($val === '' || $clicks <= 0) continue;
                $rows[] = ['value' => $val, 'clicks' => $clicks];
            }
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }

    private static function clickColumns(PDO $pdo): array
    {
        if (self::$clickColsCache !== null) {
            return self::$clickColsCache;
        }

        $stmt = $pdo->query("SELECT COLUMN_NAME
                             FROM INFORMATION_SCHEMA.COLUMNS
                             WHERE TABLE_SCHEMA = DATABASE()
                               AND TABLE_NAME = 'clicks'");

        $cols = [];
        while ($r = $stmt->fetch()) {
            $c = (string)($r['COLUMN_NAME'] ?? '');
            if ($c !== '') {
                $cols[$c] = true;
            }
        }

        self::$clickColsCache = $cols;
        return $cols;
    }

    private static function clickMetaCapabilities(PDO $pdo): array
    {
        if (self::$clickMetaOkCache !== null && self::$clickMetaColsCache !== null) {
            return [
                'ok' => self::$clickMetaOkCache,
                'cols' => self::$clickMetaColsCache,
                'click_id_col' => self::bestColumn(self::$clickMetaColsCache, ['click_id', 'clicks_id', 'clickid']) ?? 'click_id',
                'key_col' => self::bestColumn(self::$clickMetaColsCache, ['meta_key', 'k', 'key']) ?? 'meta_key',
                'value_col' => self::bestColumn(self::$clickMetaColsCache, ['meta_value', 'v', 'value']) ?? 'meta_value',
            ];
        }

        $tableOk = false;
        $cols = [];

        try {
            $stmt = $pdo->prepare("SELECT 1
                                   FROM INFORMATION_SCHEMA.TABLES
                                   WHERE TABLE_SCHEMA = DATABASE()
                                     AND TABLE_NAME = 'click_meta'
                                   LIMIT 1");
            $stmt->execute();
            $exists = (bool)$stmt->fetchColumn();
            if (!$exists) {
                self::$clickMetaOkCache = false;
                self::$clickMetaColsCache = [];
                return ['ok' => false, 'cols' => []];
            }

            $stmt = $pdo->query("SELECT COLUMN_NAME
                                 FROM INFORMATION_SCHEMA.COLUMNS
                                 WHERE TABLE_SCHEMA = DATABASE()
                                   AND TABLE_NAME = 'click_meta'");
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $c = (string)($r['COLUMN_NAME'] ?? '');
                if ($c !== '') $cols[$c] = true;
            }

            $clickIdCol = self::bestColumn($cols, ['click_id', 'clicks_id', 'clickid']);
            $keyCol = self::bestColumn($cols, ['meta_key', 'k', 'key']);
            $valCol = self::bestColumn($cols, ['meta_value', 'v', 'value']);

            $tableOk = ($clickIdCol !== null && $keyCol !== null && $valCol !== null);

            self::$clickMetaOkCache = $tableOk;
            self::$clickMetaColsCache = $cols;

            return [
                'ok' => $tableOk,
                'cols' => $cols,
                'click_id_col' => $clickIdCol ?? 'click_id',
                'key_col' => $keyCol ?? 'meta_key',
                'value_col' => $valCol ?? 'meta_value',
            ];
        } catch (Throwable $e) {
            self::$clickMetaOkCache = false;
            self::$clickMetaColsCache = [];
            return ['ok' => false, 'cols' => []];
        }
    }

    private static function bestColumn(array $cols, array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if (isset($cols[$c])) {
                return (string)$c;
            }
        }
        return null;
    }

    private static function colExpr(string $col): string
    {
        return 'c.' . $col;
    }

    private static function tsExpr(string $tsCol): string
    {
        return self::colExpr($tsCol);
    }
}