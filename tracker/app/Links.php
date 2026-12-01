<?php
declare(strict_types=1);

/*
  FIX:
  - Prevent SQLSTATE[HY093] Invalid parameter number by NOT reusing :q multiple times
    in buildWhere(). Uses :q1 :q2 :q3 :q4 instead.
*/

final class Links
{
    public static function getById(PDO $pdo, int $id): ?array
    {
        $sql = "SELECT l.*, ap.company AS program_company
                FROM links l
                LEFT JOIN affiliate_programs ap ON ap.id = l.affiliate_program_id
                WHERE l.id = :id
                LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? $row : null;
    }

    public static function getBySlug(PDO $pdo, string $slug, bool $onlyActive = true): ?array
    {
        $slug = self::normalizeSlug($slug);
        if ($slug === '') {
            return null;
        }

        $sql = "SELECT l.*, ap.company AS program_company
                FROM links l
                LEFT JOIN affiliate_programs ap ON ap.id = l.affiliate_program_id
                WHERE l.slug = :slug";
        if ($onlyActive) {
            $sql .= " AND l.active = 1";
        }
        $sql .= " LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':slug' => $slug]);
        $row = $stmt->fetch();
        return $row ? $row : null;
    }

    public static function programsForSelect(PDO $pdo): array
    {
        $stmt = $pdo->query("SELECT id, company FROM affiliate_programs ORDER BY company ASC, id DESC");
        $rows = $stmt->fetchAll();

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id' => (int)$r['id'],
                'company' => (string)$r['company'],
            ];
        }
        return $out;
    }

    public static function list(PDO $pdo, array $filters, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(5, min(200, $perPage));
        $offset = ($page - 1) * $perPage;

        [$whereSql, $params] = self::buildWhere($filters);

        $countSql = "SELECT COUNT(*) AS c
                     FROM links l
                     LEFT JOIN affiliate_programs ap ON ap.id = l.affiliate_program_id
                     {$whereSql}";
        $stmt = $pdo->prepare($countSql);
        $stmt->execute($params);
        $total = (int)($stmt->fetch()['c'] ?? 0);

        $dataSql = "SELECT l.*, ap.company AS program_company
                    FROM links l
                    LEFT JOIN affiliate_programs ap ON ap.id = l.affiliate_program_id
                    {$whereSql}
                    ORDER BY l.active DESC, l.name ASC, l.id DESC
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

        if ($clean['name'] === '') {
            throw new RuntimeException('Name is required.');
        }
        if ($clean['slug'] === '') {
            throw new RuntimeException('Slug is required.');
        }
        if ($clean['destination_url'] === '') {
            throw new RuntimeException('Destination URL is required.');
        }
        if (filter_var($clean['destination_url'], FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Destination URL must be a valid URL.');
        }

        if (self::slugExists($pdo, $clean['slug'])) {
            throw new RuntimeException('Slug already exists. Choose a different slug.');
        }

        $sql = "INSERT INTO links (affiliate_program_id, slug, name, destination_url, active)
                VALUES (:pid, :slug, :name, :url, :active)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':pid' => $clean['affiliate_program_id'],
            ':slug' => $clean['slug'],
            ':name' => $clean['name'],
            ':url' => $clean['destination_url'],
            ':active' => $clean['active'],
        ]);

        return (int)$pdo->lastInsertId();
    }

    public static function update(PDO $pdo, int $id, array $data): void
    {
        $clean = self::sanitize($data);

        if ($clean['name'] === '') {
            throw new RuntimeException('Name is required.');
        }
        if ($clean['slug'] === '') {
            throw new RuntimeException('Slug is required.');
        }
        if ($clean['destination_url'] === '') {
            throw new RuntimeException('Destination URL is required.');
        }
        if (filter_var($clean['destination_url'], FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Destination URL must be a valid URL.');
        }

        if (self::slugExists($pdo, $clean['slug'], $id)) {
            throw new RuntimeException('Slug already exists. Choose a different slug.');
        }

        $sql = "UPDATE links SET
                    affiliate_program_id = :pid,
                    slug = :slug,
                    name = :name,
                    destination_url = :url,
                    active = :active
                WHERE id = :id
                LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':pid' => $clean['affiliate_program_id'],
            ':slug' => $clean['slug'],
            ':name' => $clean['name'],
            ':url' => $clean['destination_url'],
            ':active' => $clean['active'],
            ':id' => $id,
        ]);
    }

    public static function clickCount(PDO $pdo, int $linkId): int
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) AS c FROM clicks WHERE link_id = :id');
        $stmt->execute([':id' => $linkId]);
        $row = $stmt->fetch();
        return (int)($row['c'] ?? 0);
    }

    public static function delete(PDO $pdo, int $linkId): void
    {
        $cnt = self::clickCount($pdo, $linkId);
        if ($cnt > 0) {
            throw new RuntimeException('Cannot delete a link that already has clicks. Set it inactive instead.');
        }

        $stmt = $pdo->prepare('DELETE FROM links WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $linkId]);
    }

    public static function normalizeSlug(string $slug): string
    {
        return self::normalizeSlugInternal($slug);
    }

    private static function buildWhere(array $filters): array
    {
        $where = [];
        $params = [];

        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            // FIX: unique placeholders, do not reuse :q four times
            $where[] = "(l.name LIKE :q1 OR l.slug LIKE :q2 OR l.destination_url LIKE :q3 OR ap.company LIKE :q4)";
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
        }

        $pidRaw = trim((string)($filters['program_id'] ?? ''));
        if ($pidRaw !== '' && ctype_digit($pidRaw)) {
            $pid = (int)$pidRaw;
            if ($pid > 0) {
                $where[] = "l.affiliate_program_id = :pid";
                $params[':pid'] = $pid;
            }
        }

        $active = trim((string)($filters['active'] ?? ''));
        if ($active === '1') {
            $where[] = "l.active = 1";
        } elseif ($active === '0') {
            $where[] = "l.active = 0";
        }

        $whereSql = '';
        if (!empty($where)) {
            $whereSql = 'WHERE ' . implode(' AND ', $where);
        }

        return [$whereSql, $params];
    }

    private static function sanitize(array $data): array
    {
        $name = trim((string)($data['name'] ?? ''));
        $slug = trim((string)($data['slug'] ?? ''));
        $destinationUrl = trim((string)($data['destination_url'] ?? ''));
        $active = (string)($data['active'] ?? '1');

        $pidRaw = trim((string)($data['affiliate_program_id'] ?? ''));
        $pid = null;
        if ($pidRaw !== '' && ctype_digit($pidRaw)) {
            $tmp = (int)$pidRaw;
            if ($tmp > 0) {
                $pid = $tmp;
            }
        }

        $slug = self::normalizeSlugInternal($slug);

        return [
            'affiliate_program_id' => $pid,
            'slug' => $slug,
            'name' => $name,
            'destination_url' => $destinationUrl,
            'active' => ($active === '1' || $active === 'on') ? 1 : 0,
        ];
    }

    private static function normalizeSlugInternal(string $slug): string
    {
        $slug = mb_strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9]+/u', '-', $slug) ?? $slug;
        $slug = trim($slug, '-');
        $slug = preg_replace('/-+/', '-', $slug) ?? $slug;

        if (strlen($slug) > 140) {
            $slug = substr($slug, 0, 140);
            $slug = rtrim($slug, '-');
        }

        return $slug;
    }

    private static function slugExists(PDO $pdo, string $slug, int $excludeId = 0): bool
    {
        if ($excludeId > 0) {
            $stmt = $pdo->prepare('SELECT id FROM links WHERE slug = :slug AND id <> :id LIMIT 1');
            $stmt->execute([':slug' => $slug, ':id' => $excludeId]);
        } else {
            $stmt = $pdo->prepare('SELECT id FROM links WHERE slug = :slug LIMIT 1');
            $stmt->execute([':slug' => $slug]);
        }

        return (bool)$stmt->fetch();
    }
}