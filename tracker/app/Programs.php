<?php
declare(strict_types=1);

/*
*/

final class Programs
{
    public static function statuses(): array
    {
        return ['active', 'paused', 'pending', 'rejected', 'unknown'];
    }

    public static function commissionTypes(): array
    {
        return ['percent', 'flat', 'tiered', 'unknown'];
    }

    public static function getById(PDO $pdo, int $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM affiliate_programs WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? $row : null;
    }

    public static function distinct(PDO $pdo, string $column): array
    {
        $allowed = ['type', 'network', 'website'];
        if (!in_array($column, $allowed, true)) {
            return [];
        }

        $sql = "SELECT DISTINCT {$column} AS v
                FROM affiliate_programs
                WHERE {$column} IS NOT NULL AND TRIM({$column}) <> ''
                ORDER BY v ASC";
        $stmt = $pdo->query($sql);

        $out = [];
        while ($r = $stmt->fetch()) {
            $v = (string)($r['v'] ?? '');
            if ($v !== '') {
                $out[] = $v;
            }
        }
        return $out;
    }

    public static function list(PDO $pdo, array $filters, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(5, min(200, $perPage));
        $offset = ($page - 1) * $perPage;

        [$whereSql, $params] = self::buildWhere($filters);

        $countSql = "SELECT COUNT(*) AS c FROM affiliate_programs {$whereSql}";
        $stmt = $pdo->prepare($countSql);
        $stmt->execute($params);
        $total = (int)($stmt->fetch()['c'] ?? 0);

        $dataSql = "SELECT *
                    FROM affiliate_programs
                    {$whereSql}
                    ORDER BY company ASC, id DESC
                    LIMIT {$perPage} OFFSET {$offset}";
        $stmt = $pdo->prepare($dataSql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => (int)ceil($total / $perPage),
        ];
    }

    public static function create(PDO $pdo, array $data): int
    {
        $clean = self::sanitize($data);

        if ($clean['company'] === '') {
            throw new RuntimeException('Company is required.');
        }

        $sql = "INSERT INTO affiliate_programs
                (website, type, company, products, commission_value, commission_type, affiliate_page_url, network,
                 program_status, cookie_days, payout_terms, currency, payout_threshold, notes)
                VALUES
                (:website, :type, :company, :products, :commission_value, :commission_type, :affiliate_page_url, :network,
                 :program_status, :cookie_days, :payout_terms, :currency, :payout_threshold, :notes)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':website' => $clean['website'],
            ':type' => $clean['type'],
            ':company' => $clean['company'],
            ':products' => $clean['products'],
            ':commission_value' => $clean['commission_value'],
            ':commission_type' => $clean['commission_type'],
            ':affiliate_page_url' => $clean['affiliate_page_url'],
            ':network' => $clean['network'],
            ':program_status' => $clean['program_status'],
            ':cookie_days' => $clean['cookie_days'],
            ':payout_terms' => $clean['payout_terms'],
            ':currency' => $clean['currency'],
            ':payout_threshold' => $clean['payout_threshold'],
            ':notes' => $clean['notes'],
        ]);

        return (int)$pdo->lastInsertId();
    }

    public static function update(PDO $pdo, int $id, array $data): void
    {
        $clean = self::sanitize($data);

        if ($clean['company'] === '') {
            throw new RuntimeException('Company is required.');
        }

        $sql = "UPDATE affiliate_programs SET
                    website = :website,
                    type = :type,
                    company = :company,
                    products = :products,
                    commission_value = :commission_value,
                    commission_type = :commission_type,
                    affiliate_page_url = :affiliate_page_url,
                    network = :network,
                    program_status = :program_status,
                    cookie_days = :cookie_days,
                    payout_terms = :payout_terms,
                    currency = :currency,
                    payout_threshold = :payout_threshold,
                    notes = :notes
                WHERE id = :id
                LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':website' => $clean['website'],
            ':type' => $clean['type'],
            ':company' => $clean['company'],
            ':products' => $clean['products'],
            ':commission_value' => $clean['commission_value'],
            ':commission_type' => $clean['commission_type'],
            ':affiliate_page_url' => $clean['affiliate_page_url'],
            ':network' => $clean['network'],
            ':program_status' => $clean['program_status'],
            ':cookie_days' => $clean['cookie_days'],
            ':payout_terms' => $clean['payout_terms'],
            ':currency' => $clean['currency'],
            ':payout_threshold' => $clean['payout_threshold'],
            ':notes' => $clean['notes'],
            ':id' => $id,
        ]);
    }

    private static function buildWhere(array $filters): array
    {
        $where = [];
        $params = [];

        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            // IMPORTANT: Do not reuse the same named placeholder multiple times when emulate prepares is false.
            $where[] = "(company LIKE :q_company
                        OR products LIKE :q_products
                        OR network LIKE :q_network
                        OR type LIKE :q_type
                        OR website LIKE :q_website
                        OR affiliate_page_url LIKE :q_affiliate_page_url)";

            $needle = '%' . $q . '%';
            $params[':q_company'] = $needle;
            $params[':q_products'] = $needle;
            $params[':q_network'] = $needle;
            $params[':q_type'] = $needle;
            $params[':q_website'] = $needle;
            $params[':q_affiliate_page_url'] = $needle;
        }

        $status = trim((string)($filters['status'] ?? ''));
        if ($status !== '' && in_array($status, self::statuses(), true)) {
            $where[] = "program_status = :status";
            $params[':status'] = $status;
        }

        $type = trim((string)($filters['type'] ?? ''));
        if ($type !== '') {
            $where[] = "type = :type";
            $params[':type'] = $type;
        }

        $network = trim((string)($filters['network'] ?? ''));
        if ($network !== '') {
            $where[] = "network = :network";
            $params[':network'] = $network;
        }

        $whereSql = '';
        if (!empty($where)) {
            $whereSql = 'WHERE ' . implode(' AND ', $where);
        }

        return [$whereSql, $params];
    }

    private static function sanitize(array $data): array
    {
        $website = trim((string)($data['website'] ?? ''));
        $type = trim((string)($data['type'] ?? ''));
        $company = trim((string)($data['company'] ?? ''));
        $products = trim((string)($data['products'] ?? ''));
        $affiliatePageUrl = trim((string)($data['affiliate_page_url'] ?? ''));
        $network = trim((string)($data['network'] ?? ''));
        $programStatus = trim((string)($data['program_status'] ?? 'unknown'));
        $commissionType = trim((string)($data['commission_type'] ?? 'unknown'));
        $payoutTerms = trim((string)($data['payout_terms'] ?? ''));
        $currency = strtoupper(trim((string)($data['currency'] ?? '')));
        $notes = trim((string)($data['notes'] ?? ''));

        $commissionValueRaw = trim((string)($data['commission_value'] ?? ''));
        $commissionValue = null;
        if ($commissionValueRaw !== '' && is_numeric($commissionValueRaw)) {
            $commissionValue = (float)$commissionValueRaw;
        }

        $cookieDaysRaw = trim((string)($data['cookie_days'] ?? ''));
        $cookieDays = null;
        if ($cookieDaysRaw !== '' && ctype_digit($cookieDaysRaw)) {
            $cookieDays = (int)$cookieDaysRaw;
        }

        $payoutThresholdRaw = trim((string)($data['payout_threshold'] ?? ''));
        $payoutThreshold = null;
        if ($payoutThresholdRaw !== '' && is_numeric($payoutThresholdRaw)) {
            $payoutThreshold = (float)$payoutThresholdRaw;
        }

        if (!in_array($programStatus, self::statuses(), true)) {
            $programStatus = 'unknown';
        }
        if (!in_array($commissionType, self::commissionTypes(), true)) {
            $commissionType = 'unknown';
        }

        if ($currency !== '' && !preg_match('/^[A-Z]{3}$/', $currency)) {
            $currency = '';
        }

        // Soft URL check: allow empty, otherwise require valid URL format
        foreach (['website' => $website, 'affiliate_page_url' => $affiliatePageUrl] as $k => $v) {
            if ($v !== '' && filter_var($v, FILTER_VALIDATE_URL) === false) {
                if ($k === 'website') $website = $v; // allow plain domain notes
                if ($k === 'affiliate_page_url') $affiliatePageUrl = $v;
            }
        }

        return [
            'website' => $website === '' ? null : $website,
            'type' => $type === '' ? null : $type,
            'company' => $company,
            'products' => $products === '' ? null : $products,
            'commission_value' => $commissionValue,
            'commission_type' => $commissionType,
            'affiliate_page_url' => $affiliatePageUrl === '' ? null : $affiliatePageUrl,
            'network' => $network === '' ? null : $network,
            'program_status' => $programStatus,
            'cookie_days' => $cookieDays,
            'payout_terms' => $payoutTerms === '' ? null : $payoutTerms,
            'currency' => $currency === '' ? null : $currency,
            'payout_threshold' => $payoutThreshold,
            'notes' => $notes === '' ? null : $notes,
        ];
    }
}